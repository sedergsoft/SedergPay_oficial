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
        $remittance = $repository->findRemittance($publicId, $userId);
        if ($remittance === null) {
            throw new NotFoundHttpException('Remittance not found');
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
        $transaction = $repository->beginTransaction();
        try {
            $repository->create($remittance, $payoutId, $transaction);
            $repository->saveIdempotency($scope, $key, $hash, $response, $transaction);
            $transaction->commit();
        } catch (\Throwable $exception) {
            if ($transaction->getIsActive()) $transaction->rollBack();
            throw $exception;
        }
        try {
            (new \app\Infrastructure\Notification\NotificationService(Yii::$app->db))->notifyUser(
                $userId,
                'payout.created',
                'Entrega iniciada',
                'Se inició la entrega de tu remesa.',
                ['remittance_public_id' => $publicId, 'payout_public_id' => $payoutId, 'status' => 'pending']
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
        $remittance = $repository->findRemittanceByPayout($publicId, $userId);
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
            (new \app\Infrastructure\Notification\NotificationService(Yii::$app->db))->notifyUser(
                $userId,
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

    private function authenticatedUserId(): int
    {
        return (new UserAuthenticator(Yii::$app->db))->userId();
    }

    private function requireBackOfficeAccess(): void
    {
        if (getenv('SEDERG_AUTH_MODE') !== 'development') {
            (new UserAuthenticator(Yii::$app->db))->requireRole('admin');
        }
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
