<?php

declare(strict_types=1);

namespace app\controllers;

use app\Infrastructure\Payout\PayoutRepository;
use app\Infrastructure\Auth\UserAuthenticator;
use Yii;
use yii\filters\ContentNegotiator;
use yii\web\BadRequestHttpException;
use yii\web\ConflictHttpException;
use yii\web\Controller;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;
use yii\web\UnprocessableEntityHttpException;

final class PayoutController extends Controller
{
    public $enableCsrfValidation = false;

    public function behaviors(): array
    {
        return ['contentNegotiator' => [
            'class' => ContentNegotiator::class,
            'formats' => ['application/json' => Response::FORMAT_JSON],
        ]];
    }

    public function actionCreate(string $publicId): array
    {
        $this->requireSimulationAllowed();
        $this->requireBackOfficeAccess();
        $userId = $this->authenticatedUserId();
        $request = Yii::$app->request;
        $key = trim((string) $request->headers->get('Idempotency-Key', ''));
        if (!preg_match('/^[A-Za-z0-9._:-]{16,100}$/', $key)) {
            throw new BadRequestHttpException('A valid Idempotency-Key is required');
        }
        $repository = new PayoutRepository(Yii::$app->db);
        $isAdmin = $this->isAdmin($userId);
        $isBackOffice = $isAdmin || $this->isBackOffice($userId);
        $remittance = $isBackOffice
            ? $repository->findRemittanceByPublicId($publicId)
            : $repository->findRemittance($publicId, $userId);
        if ($remittance === null) {
            throw new NotFoundHttpException('Remittance not found');
        }
        if (($remittance['payout_method_code'] ?? null) === 'cash_pickup' && !$isAdmin) {
            throw new ForbiddenHttpException('Solo un administrador puede ejecutar la entrega en efectivo.');
        }
        $scope = "payout:create:user:{$userId}";
        $hash = hash('sha256', $publicId);
        $existing = $repository->findIdempotency($scope, $key);
        if ($existing !== null) {
            if (!hash_equals($existing['request_hash'], $hash)) {
                throw new ConflictHttpException('Idempotency-Key was already used with another request');
            }
            return json_decode($existing['response_body'], true, 512, JSON_THROW_ON_ERROR);
        }
        if ($remittance['status'] !== 'approved') {
            throw new UnprocessableEntityHttpException('Remittance is not approved for payout');
        }
        $payoutId = $this->uuid();
        $response = [
            'public_id' => $payoutId,
            'provider' => 'simulator',
            'status' => 'pending',
            'amount' => $remittance['receive_amount'],
            'currency_code' => $remittance['receive_currency'],
        ];
        $pickupCode = null;
        $transaction = $repository->beginTransaction();
        try {
            $created = $repository->create($remittance, $payoutId, $transaction);
            if (!empty($created['existing'])) {
                $response['public_id'] = (string) $created['public_id'];
                $response['existing'] = true;
                if (($remittance['payout_method_code'] ?? null) === 'cash_pickup') {
                    $response['delivery_confirmation_required'] = true;
                }
            } elseif (!empty($created['pickup_code'])) {
                $pickupCode = (string) $created['pickup_code'];
                $response['delivery_confirmation_required'] = true;
            }
            // El código de retiro no se guarda en idempotencia ni se devuelve al admin.
            $repository->saveIdempotency($scope, $key, $hash, $response, $transaction);
            $transaction->commit();
        } catch (\Throwable $exception) {
            if ($transaction->getIsActive()) $transaction->rollBack();
            throw $exception;
        }
        $senderUserId = (int) ($remittance['sender_user_id'] ?? $userId);
        if ($pickupCode !== null) {
            try {
                $sender = Yii::$app->db->createCommand(
                    'SELECT u.email, COALESCE(up.first_name, :fallback) AS first_name, up.last_name, r.reference
                     FROM {{%users}} u
                     LEFT JOIN {{%user_profiles}} up ON up.user_id = u.id
                     LEFT JOIN {{%remittances}} r ON r.id = :remittance_id
                     WHERE u.id = :user_id LIMIT 1',
                    [':user_id' => $senderUserId, ':remittance_id' => $remittance['id'], ':fallback' => 'cliente']
                )->queryOne();
                $beneficiary = Yii::$app->db->createCommand(
                    'SELECT first_name, last_name FROM {{%beneficiaries}} WHERE id = :id LIMIT 1',
                    [':id' => $remittance['beneficiary_id']]
                )->queryOne();
                $beneficiaryName = trim((string) (($beneficiary['first_name'] ?? '') . ' ' . ($beneficiary['last_name'] ?? '')));
                if ($sender !== false && !empty($sender['email'])) {
                    (new \app\Infrastructure\Identity\VerificationMailer())->sendCashPickupCode(
                        (string) $sender['email'],
                        (string) ($sender['first_name'] ?: 'cliente'),
                        [
                            'reference' => (string) ($sender['reference'] ?? ''),
                            'payout_public_id' => (string) $response['public_id'],
                            'beneficiary_name' => $beneficiaryName,
                            'receive_amount' => (string) ($remittance['receive_amount'] ?? ''),
                            'receive_currency' => (string) ($remittance['receive_currency'] ?? ''),
                            'pickup_code' => $pickupCode,
                            'pickup_code_expires_at' => (new \DateTimeImmutable('+72 hours'))->format('Y-m-d H:i:s'),
                        ]
                    );
                }
            } catch (\Throwable $exception) {
                Yii::error(['message' => 'Cash pickup code email failed', 'payout_public_id' => $response['public_id'], 'error' => $exception->getMessage()], __METHOD__);
            }
        }
        try {
            $isCash = ($remittance['payout_method_code'] ?? null) === 'cash_pickup';
            $notificationBody = $isCash && $pickupCode !== null
                ? 'Se creó la orden de entrega en efectivo. Tu código de entrega es: ' . $pickupCode . '. También se envió a tu correo.'
                : 'Se inició la entrega de tu remesa.';
            (new \app\Infrastructure\Notification\NotificationService(Yii::$app->db))->notifyUser(
                $senderUserId,
                'payout.created',
                'Entrega iniciada',
                $notificationBody,
                ['remittance_public_id' => $publicId, 'payout_public_id' => $response['public_id'], 'status' => 'pending'],
                !($isCash && $pickupCode !== null)
            );
        } catch (\Throwable $exception) {
            Yii::warning('Payout created notification failed: ' . $exception->getMessage(), __METHOD__);
        }
        Yii::$app->response->statusCode = 201;
        return $response;
    }

    public function actionSimulateComplete(string $publicId): array
    {
        $this->requireSimulationAllowed();
        $this->requireBackOfficeAccess();
        $userId = $this->authenticatedUserId();
        $repository = new PayoutRepository(Yii::$app->db);
        $isBackOffice = $this->isBackOffice($userId);
        $remittance = $isBackOffice
            ? $repository->findRemittanceByPayoutPublicId($publicId)
            : $repository->findRemittanceByPayout($publicId, $userId);
        if ($remittance === null) throw new NotFoundHttpException('Remittance not found');
        $transaction = $repository->beginTransaction();
        try {
            $repository->complete($remittance, $publicId, $transaction);
            $transaction->commit();
        } catch (\Throwable $exception) {
            if ($transaction->getIsActive()) $transaction->rollBack();
            throw new UnprocessableEntityHttpException($exception->getMessage(), $exception);
        }
        try {
            $senderUserId = (int) ($remittance['sender_user_id'] ?? $userId);
            (new \app\Infrastructure\Notification\NotificationService(Yii::$app->db))->notifyUser(
                $senderUserId,
                'payout.completed',
                'Entrega completada (pendiente de conciliación)',
                'La entrega de tu remesa se completó y quedó pendiente de conciliación.',
                ['payout_public_id' => $publicId, 'remittance_public_id' => $remittance['public_id'] ?? null, 'status' => 'reconciliation_pending']
            );
        } catch (\Throwable $exception) {
            Yii::warning('Payout completed notification failed: ' . $exception->getMessage(), __METHOD__);
        }
        return ['public_id' => $publicId, 'status' => 'reconciliation_pending'];
    }

    public function actionConfirmDelivery(string $publicId): array
    {
        $this->requireBackOfficeAccess();
        $actorUserId = $this->authenticatedUserId();
        $request = Yii::$app->request;
        $key = trim((string) $request->headers->get('Idempotency-Key', ''));
        if (!preg_match('/^[A-Za-z0-9._:-]{16,100}$/', $key)) {
            throw new BadRequestHttpException('A valid Idempotency-Key is required');
        }

        $payload = $request->bodyParams;
        if (!is_array($payload)) {
            throw new UnprocessableEntityHttpException('Invalid payload');
        }

        $repository = new PayoutRepository(Yii::$app->db);
        $isBackOffice = $this->isBackOffice($actorUserId);
        $remittance = $isBackOffice
            ? $repository->findRemittanceByPayoutPublicId($publicId)
            : $repository->findRemittanceByPayout($publicId, $actorUserId);
        if ($remittance === null) {
            throw new NotFoundHttpException('Remittance not found');
        }

        $scope = "payout:confirm-delivery:user:{$actorUserId}";
        $hash = hash('sha256', json_encode([
            'payout' => $publicId,
            'pickup_code' => trim((string) ($payload['pickup_code'] ?? '')),
            'recipient_name' => trim((string) ($payload['recipient_name'] ?? '')),
            'recipient_document_type' => trim((string) ($payload['recipient_document_type'] ?? '')),
            'recipient_document_masked' => trim((string) ($payload['recipient_document_masked'] ?? '')),
            'receipt_reference' => trim((string) ($payload['receipt_reference'] ?? '')),
            'notes' => trim((string) ($payload['notes'] ?? '')),
        ], JSON_THROW_ON_ERROR));

        $existing = $repository->findIdempotency($scope, $key);
        if ($existing !== null) {
            if (!hash_equals($existing['request_hash'], $hash)) {
                throw new ConflictHttpException('Idempotency-Key was already used with another request');
            }
            return json_decode($existing['response_body'], true, 512, JSON_THROW_ON_ERROR);
        }

        $transaction = $repository->beginTransaction();
        try {
            $result = $repository->confirmDelivery($remittance, $publicId, $actorUserId, $payload, $transaction);
            $repository->saveIdempotency($scope, $key, $hash, $result, $transaction);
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

        if (empty($result['already_confirmed'])) {
            try {
                (new \app\Infrastructure\Notification\NotificationService(Yii::$app->db))->notifyUser(
                    (int) ($remittance['sender_user_id'] ?? $actorUserId),
                    'payout.cash_delivered',
                    'Efectivo entregado al beneficiario',
                    'Se confirmó la entrega en efectivo de tu remesa con verificación del beneficiario.',
                    [
                        'payout_public_id' => $publicId,
                        'remittance_public_id' => $remittance['public_id'] ?? null,
                        'status' => 'reconciliation_pending',
                        'delivery_confirmed_at' => $result['delivery_confirmed_at'] ?? null,
                    ]
                );
            } catch (\Throwable $exception) {
                Yii::warning('Cash delivery confirmation notification failed: ' . $exception->getMessage(), __METHOD__);
            }
        }

        return $result;
    }

    private function authenticatedUserId(): int
    {
        return (new UserAuthenticator(Yii::$app->db))->userId();
    }

    private function requireBackOfficeAccess(): void
    {
        if (getenv('SEDERG_AUTH_MODE') !== 'development') {
            $userId = $this->authenticatedUserId();
            $role = Yii::$app->db->createCommand(
                'SELECT role FROM {{%users}} WHERE id=:id AND deleted_at IS NULL LIMIT 1',
                [':id' => $userId]
            )->queryScalar();
            if (!in_array($role, ['admin', 'remittance_manager'], true)) {
                throw new ForbiddenHttpException('Back office access is required');
            }
        }
    }

    private function isAdmin(int $userId): bool
    {
        $role = Yii::$app->db->createCommand(
            'SELECT role FROM {{%users}} WHERE id=:id AND deleted_at IS NULL LIMIT 1',
            [':id' => $userId]
        )->queryScalar();
        return $role === 'admin';
    }

    private function isBackOffice(int $userId): bool
    {
        $role = Yii::$app->db->createCommand(
            'SELECT role FROM {{%users}} WHERE id=:id AND deleted_at IS NULL LIMIT 1',
            [':id' => $userId]
        )->queryScalar();
        return in_array($role, ['admin', 'remittance_manager'], true);
    }

    private function requireSimulationAllowed(): void
    {
        if (getenv('SEDERG_AUTH_MODE') !== 'development') {
            throw new ForbiddenHttpException('Simulated payouts are available only in development/sandbox.');
        }
    }

    private function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
