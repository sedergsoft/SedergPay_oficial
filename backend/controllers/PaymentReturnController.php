<?php

declare(strict_types=1);

namespace app\controllers;

use app\Infrastructure\Auth\UserAuthenticator;
use app\Infrastructure\Payment\YooKassa\YooKassaApiException;
use app\Infrastructure\Payment\YooKassa\YooKassaClient;
use app\Infrastructure\Payment\YooKassa\YooKassaConfig;
use app\Infrastructure\Payment\YooKassa\YooKassaTransientException;
use app\Infrastructure\Payment\YooKassaWebhookProcessor;
use app\Infrastructure\Security\RateLimiter;
use DomainException;
use Yii;
use yii\filters\ContentNegotiator;
use yii\web\Controller;
use yii\web\HttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * Retorno del pagador desde la pasarela alojada.
 *
 * El navegador nunca es fuente de verdad: solo aporta el public_id opaco del
 * depósito. El estado se re-consulta a YooKassa por API y se registra con el
 * mismo processor idempotente del webhook. La respuesta es mínima; el objeto
 * completo de la pasarela no se expone al usuario.
 */
final class PaymentReturnController extends Controller
{
    public $enableCsrfValidation = false;

    public function behaviors(): array
    {
        return ['contentNegotiator' => [
            'class' => ContentNegotiator::class,
            'formats' => ['application/json' => Response::FORMAT_JSON],
        ]];
    }

    public function actionYookassa(string $publicId): array
    {
        RateLimiter::enforce('yookassa-return', 30, 60);
        $userId = (new UserAuthenticator(Yii::$app->db))->userId();

        if (!preg_match('/^[0-9a-fA-F-]{36}$/', $publicId)) {
            throw new NotFoundHttpException('Pago no encontrado');
        }

        $db = Yii::$app->db;
        $deposit = $db->createCommand(
            'SELECT d.id, d.public_id, d.remittance_id, d.status AS deposit_status,
                    d.provider_payment_id, d.bank_connection_id,
                    bc.environment AS connection_environment, bc.status AS connection_status,
                    r.public_id AS remittance_public_id, r.sender_user_id
             FROM {{%deposit_requests}} d
             JOIN {{%bank_connections}} bc ON bc.id = d.bank_connection_id
             JOIN {{%remittances}} r ON r.id = d.remittance_id
             WHERE d.public_id = :public_id LIMIT 1',
            [':public_id' => $publicId]
        )->queryOne();
        if ($deposit === false || (int) $deposit['sender_user_id'] !== $userId) {
            throw new NotFoundHttpException('Pago no encontrado');
        }

        try {
            $config = YooKassaConfig::fromEnv();
        } catch (DomainException $exception) {
            Yii::error('YooKassa return received but credentials are missing: ' . $exception->getMessage(), __METHOD__);

            throw new HttpException(503, 'La pasarela de pago no está disponible', 0, $exception);
        }

        if (
            strtolower((string) $deposit['connection_environment']) !== $config->environment
            || strtolower((string) $deposit['connection_status']) !== 'active'
        ) {
            throw new NotFoundHttpException('Pago no encontrado');
        }

        $paymentId = trim((string) ($deposit['provider_payment_id'] ?? ''));
        if ($paymentId === '') {
            return $this->result($deposit, 'pending');
        }

        $client = new YooKassaClient($config);
        try {
            $payment = $client->getPayment($paymentId);
        } catch (YooKassaTransientException $exception) {
            if ($deposit['deposit_status'] === 'confirmed') {
                return $this->result($deposit, 'confirmed');
            }
            Yii::warning('YooKassa return transient failure: ' . $exception->getMessage(), __METHOD__);

            throw new HttpException(503, 'No se pudo verificar el pago con la pasarela', 0, $exception);
        } catch (YooKassaApiException $exception) {
            if ($exception->httpStatus === 404 && $deposit['deposit_status'] !== 'confirmed') {
                return $this->result($deposit, 'failed');
            }
            if ($deposit['deposit_status'] === 'confirmed') {
                return $this->result($deposit, 'confirmed');
            }
            Yii::warning('YooKassa return API failure: ' . $exception->getMessage(), __METHOD__);

            throw new HttpException(503, 'No se pudo verificar el pago con la pasarela', 0, $exception);
        }

        $status = (string) ($payment['status'] ?? '');
        if (in_array($status, ['pending', 'waiting_for_capture'], true)) {
            return $this->result($deposit, 'pending');
        }
        if ($status === 'canceled') {
            $event = 'payment.canceled';
        } elseif ($status === 'succeeded' && ($payment['paid'] ?? false) === true) {
            $event = 'payment.succeeded';
        } else {
            return $this->result($deposit, 'failed');
        }

        $processor = new YooKassaWebhookProcessor(
            $db,
            $client,
            (int) $deposit['bank_connection_id']
        );

        try {
            $processor->handle(
                ['event' => $event, 'object' => $payment],
                true,
                'api_refetch+browser_return'
            );
        } catch (\Throwable $exception) {
            if ($deposit['deposit_status'] === 'confirmed') {
                return $this->result($deposit, 'confirmed');
            }
            Yii::error('YooKassa return processing failure: ' . $exception->getMessage(), __METHOD__);

            throw new HttpException(503, 'El pago está confirmado pero aún se está registrando', 0, $exception);
        }

        $freshStatus = $db->createCommand(
            'SELECT status FROM {{%deposit_requests}} WHERE id = :id',
            [':id' => $deposit['id']]
        )->queryScalar();

        if ($freshStatus === 'confirmed') {
            return $this->result($deposit, 'confirmed');
        }
        if ($event === 'payment.canceled' && $freshStatus === 'failed') {
            return $this->result($deposit, 'canceled');
        }

        return $this->result($deposit, 'pending');
    }

    /** @param array<string,mixed> $deposit */
    private function result(array $deposit, string $status): array
    {
        return [
            'status' => $status,
            'deposit_public_id' => (string) $deposit['public_id'],
            'remittance_public_id' => (string) $deposit['remittance_public_id'],
        ];
    }
}
