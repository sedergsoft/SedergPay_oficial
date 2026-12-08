<?php

declare(strict_types=1);

namespace app\controllers;

use app\Infrastructure\Remittance\RemittanceRepository;
use app\Infrastructure\Remittance\RemittanceExpiryService;
use app\Infrastructure\Accounting\AccountingRepository;
use app\Domain\Accounting\LiquidityPolicy;
use app\Infrastructure\Auth\UserAuthenticator;
use app\Infrastructure\Configuration\PlatformSettings;
use app\Infrastructure\Compliance\KycDailyLimit;
use app\Infrastructure\Identity\VerificationMailer;
use app\Infrastructure\Notification\NotificationService;
use Yii;
use yii\filters\ContentNegotiator;
use yii\web\BadRequestHttpException;
use yii\web\ConflictHttpException;
use yii\web\Controller;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;
use yii\web\TooManyRequestsHttpException;
use yii\web\UnprocessableEntityHttpException;

final class RemittanceController extends Controller
{
    public $enableCsrfValidation = false;

    public function behaviors(): array
    {
        return [
            'contentNegotiator' => [
                'class' => ContentNegotiator::class,
                'formats' => ['application/json' => Response::FORMAT_JSON],
            ],
        ];
    }

    private function throttle(string $action, int $limit, int $windowSeconds, ?int $userId = null): void
    {
        \app\Infrastructure\Security\RateLimiter::enforce($action, $limit, $windowSeconds, $userId);
    }

    public function actionCreate(): array
    {
        if (!PlatformSettings::getBool(Yii::$app->db, 'operations.transfers_enabled')) {
            throw new ForbiddenHttpException('Transfers are temporarily disabled by the administrator');
        }
        $request = Yii::$app->request;
        $userId = $this->authenticatedUserId();
        $this->throttle('remittance-create', 30, 600, $userId);
        if (getenv('SEDERG_KYC_REQUIRED') === '1' || getenv('SEDERG_AUTH_MODE') !== 'development') {
            $kycStatus = Yii::$app->db->createCommand('SELECT status FROM {{%kyc_cases}} WHERE user_id = :user_id LIMIT 1', [':user_id' => $userId])->queryScalar();
            if ($kycStatus !== 'approved') {
                throw new ForbiddenHttpException('Complete and obtain approval for KYC verification before creating a remittance');
            }
        }
        $idempotencyKey = trim((string) $request->headers->get('Idempotency-Key', ''));
        if (!preg_match('/^[A-Za-z0-9._:-]{16,100}$/', $idempotencyKey)) {
            throw new BadRequestHttpException('A valid Idempotency-Key is required');
        }
        $payload = $request->bodyParams;
        if (!is_array($payload)
            || !isset($payload['quote_public_id'], $payload['beneficiary_public_id'])
            || !is_string($payload['quote_public_id'])
            || !is_string($payload['beneficiary_public_id'])) {
            throw new UnprocessableEntityHttpException('Quote and beneficiary are required');
        }
        if (!$this->isUuid($payload['quote_public_id']) || !$this->isUuid($payload['beneficiary_public_id'])) {
            throw new UnprocessableEntityHttpException('Invalid quote or beneficiary identifier');
        }

        $repository = new RemittanceRepository(Yii::$app->db);
        $scope = "remittance:create:user:{$userId}";
        $requestHash = hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
        $existing = $repository->findIdempotency($scope, $idempotencyKey);
        if ($existing !== null) {
            if (!hash_equals($existing['request_hash'], $requestHash)) {
                throw new ConflictHttpException('Idempotency-Key was already used with another request');
            }
            $response = json_decode($existing['response_body'], true, 512, JSON_THROW_ON_ERROR);
            return is_string($response)
                ? json_decode($response, true, 512, JSON_THROW_ON_ERROR)
                : $response;
        }

        $quote = $repository->findQuoteForUser($payload['quote_public_id'], $userId);
        if ($quote === null) {
            throw new NotFoundHttpException('Quote not found');
        }
        if ($quote['status'] !== 'valid' || new \DateTimeImmutable($quote['expires_at']) <= new \DateTimeImmutable()) {
            throw new UnprocessableEntityHttpException('Quote is expired or unavailable');
        }
        $beneficiary = $repository->findBeneficiaryForUser($payload['beneficiary_public_id'], $userId);
        if ($beneficiary === null) {
            throw new NotFoundHttpException('Beneficiary not found');
        }
        if ($beneficiary['country_id'] !== $quote['destination_country_id']) {
            throw new UnprocessableEntityHttpException('Beneficiary does not match quote destination');
        }
        // The beneficiary's preferred method is a default, not a restriction.
        // Validate that the selected method has its required destination details.
        if ($quote['payout_method_code'] === 'bank_account'
            && (empty($beneficiary['payout_provider']) || empty($beneficiary['payout_account_last4']))) {
            throw new UnprocessableEntityHttpException('Complete the beneficiary bank account details before creating this remittance');
        }
        if ($quote['payout_method_code'] === 'card_transfer' && empty($beneficiary['payout_card_last4'])) {
            throw new UnprocessableEntityHttpException('Complete the beneficiary card details before creating this remittance');
        }
        if (!in_array($quote['payout_method_code'], ['cash_pickup', 'bank_account', 'card_transfer'], true)) {
            throw new UnprocessableEntityHttpException('Unsupported payout method');
        }

        // Limite diario para usuarios con el KYC sin verificar: se comprueba
        // sobre la cotizacion (importe y moneda de envio).
        try {
            (new KycDailyLimit(Yii::$app->db))->assertWithinLimit(
                $userId,
                (string) $quote['send_amount'],
                (string) $quote['send_currency']
            );
        } catch (\DomainException $exception) {
            throw new UnprocessableEntityHttpException($exception->getMessage(), 0, $exception);
        }

        $direction = $repository->findDirection((int) $quote['source_country_id'], (int) $quote['destination_country_id']);

        // Antes de aceptar la remesa se comprueba que la cuenta de la empresa
        // en el país de destino tenga saldo suficiente para pagar al beneficiario.
        // Si no lo tiene, la remesa queda bloqueada y los administradores deciden.
        $availableBalance = (new AccountingRepository(Yii::$app->db))
            ->cashBalance((string) $quote['receive_currency']);
        $payoutAmount = bcadd((string) $quote['receive_amount'], '0.00', 2);
        $liquidityPolicy = new LiquidityPolicy();
        $requiresLiquidityReview = $liquidityPolicy->requiresReview($availableBalance, $payoutAmount);
        $initialStatus = $requiresLiquidityReview ? 'liquidity_review' : 'awaiting_payment';

        $publicId = $this->generateUuid();
        $reference = 'REM-' . gmdate('YmdHis') . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));
        // Payment method and receiving account are selected after remittance creation.
        // Never attach a generic QR: QR payloads must be generated by the selected payment rail.
        $metadata = [
            'payment_reference' => $reference,
            'amount' => $quote['total_debit_amount'],
            'currency' => $quote['send_currency'],
            'payment_status' => 'method_selection_required',
            'liquidity_status' => $requiresLiquidityReview ? 'review_required' : 'sufficient',
            'liquidity_available_snapshot' => $availableBalance,
            'liquidity_required_snapshot' => $payoutAmount,
            'liquidity_currency' => $quote['receive_currency'],
        ];
        $liquidityCheck = [
            'currency' => $quote['receive_currency'],
            'available_balance' => $availableBalance,
            'required_balance' => $payoutAmount,
            'shortfall' => $liquidityPolicy->shortfall($availableBalance, $payoutAmount),
            'requires_review' => $requiresLiquidityReview,
        ];
        $response = [
            'public_id' => $publicId,
            'reference' => $reference,
            'direction' => $direction,
            'send_amount' => $quote['send_amount'],
            'send_currency' => $quote['send_currency'],
            'receive_amount' => $quote['receive_amount'],
            'receive_currency' => $quote['receive_currency'],
            'status' => $initialStatus,
            'compliance_status' => 'pending',
            'liquidity_check' => $liquidityCheck,
            'payment_qr_payload' => null,
            'payment_instructions' => $metadata,
            'receipt_email_sent' => false,
        ];
        $transaction = $repository->beginTransaction();
        try {
            $repository->consumeQuote((int) $quote['id'], $transaction);
            $remittanceId = $repository->save(
                $userId,
                $quote,
                $beneficiary,
                $publicId,
                $reference,
                $direction,
                $metadata,
                $transaction,
                $initialStatus
            );
            $repository->saveIdempotency($scope, $idempotencyKey, $requestHash, $response, $remittanceId, $transaction);
            $transaction->commit();
        } catch (\DomainException $exception) {
            if ($transaction->getIsActive()) {
                $transaction->rollBack();
            }
            throw new UnprocessableEntityHttpException($exception->getMessage(), 0, $exception);
        } catch (\Throwable $exception) {
            if ($transaction->getIsActive()) {
                $transaction->rollBack();
            }
            throw $exception;
        }

        try {
            $notifications = new NotificationService(Yii::$app->db);
            $notifications->notifyUser(
                $userId,
                'remittance.created',
                'Remesa creada',
                $requiresLiquidityReview
                    ? 'Tu remesa ' . $reference . ' fue creada y está en revisión de liquidez. Te avisaremos cuando un administrador tome una decisión.'
                    : 'Tu remesa ' . $reference . ' fue creada y está pendiente de pago.',
                [
                    'remittance_public_id' => $publicId,
                    'reference' => $reference,
                    'status' => $initialStatus,
                    'liquidity_check' => $liquidityCheck,
                ]
            );

            if ($requiresLiquidityReview) {
                $notifications->notifyRole(
                    'admin',
                    'remittance.liquidity_review_required',
                    'Remesa pendiente de decisión por liquidez',
                    sprintf(
                        'La remesa %s requiere %s %s en el país de destino y el saldo disponible es %s %s (faltan %s %s). Revisa y decide si se aprueba o se rechaza.',
                        $reference,
                        $liquidityCheck['required_balance'],
                        $liquidityCheck['currency'],
                        $liquidityCheck['available_balance'],
                        $liquidityCheck['currency'],
                        $liquidityCheck['shortfall'],
                        $liquidityCheck['currency']
                    ),
                    [
                        'remittance_public_id' => $publicId,
                        'reference' => $reference,
                        'status' => $initialStatus,
                        'liquidity_check' => $liquidityCheck,
                    ]
                );
            }
        } catch (\Throwable $exception) {
            Yii::warning('Remittance created notification failed: ' . $exception->getMessage(), __METHOD__);
        }

        Yii::$app->response->statusCode = 201;
        $detail = $repository->findForUser($publicId, $userId);
        if ($detail !== null) {
            try {
                (new VerificationMailer())->sendRemittanceReceipt(
                    (string) $detail['sender_email'],
                    (string) ($detail['sender_first_name'] ?: 'cliente'),
                    $detail
                );
                $response['receipt_email_sent'] = true;
            } catch (\Throwable $exception) {
                Yii::error(['message' => 'Remittance receipt email failed', 'reference' => $reference, 'error' => $exception->getMessage()], __METHOD__);
                $response['receipt_email_error'] = 'No se pudo enviar el comprobante por correo. Puedes consultar todos los datos en el detalle de la remesa.';
            }
        }
        return $response;
    }

    public function actionIndex(): array
    {
        $userId = $this->authenticatedUserId();
        (new RemittanceExpiryService(Yii::$app->db))->expireOverdue($userId);

        return (new RemittanceRepository(Yii::$app->db))->listForUser($userId);
    }

    public function actionView(string $publicId): array
    {
        if (!$this->isUuid($publicId)) {
            throw new NotFoundHttpException('Remittance not found');
        }
        $userId = $this->authenticatedUserId();
        (new RemittanceExpiryService(Yii::$app->db))->expireOverdue($userId);
        $remittance = (new RemittanceRepository(Yii::$app->db))
            ->findForUser($publicId, $userId);
        if ($remittance === null) {
            throw new NotFoundHttpException('Remittance not found');
        }
        return $remittance;
    }

    private function authenticatedUserId(): int
    {
        return (new UserAuthenticator(Yii::$app->db))->userId();
    }

    private function isUuid(string $value): bool
    {
        return (bool) preg_match('/^[0-9a-f-]{36}$/i', $value);
    }

    private function generateUuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
