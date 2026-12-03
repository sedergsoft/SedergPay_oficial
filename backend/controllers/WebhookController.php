<?php

declare(strict_types=1);

namespace app\controllers;

use app\Infrastructure\Payment\YooKassa\YooKassaClient;
use app\Infrastructure\Payment\YooKassa\YooKassaConfig;
use app\Infrastructure\Payment\YooKassa\YooKassaIpAllowlist;
use app\Infrastructure\Payment\YooKassa\YooKassaTransientException;
use app\Infrastructure\Payment\YooKassaWebhookProcessor;
use app\Infrastructure\Security\AuditLog;
use app\Infrastructure\Security\RateLimiter;
use DomainException;
use Yii;
use yii\filters\ContentNegotiator;
use yii\web\BadRequestHttpException;
use yii\web\Controller;
use yii\web\HttpException;
use yii\web\Response;

/**
 * Notificaciones entrantes de proveedores de pago.
 *
 * YooKassa no firma criptográficamente sus webhooks: se valida el origen por
 * allowlist de IP y, sobre todo, se re-consulta el recurso por API antes de
 * mover dinero.
 */
final class WebhookController extends Controller
{
    public $enableCsrfValidation = false;

    public function behaviors(): array
    {
        return ['contentNegotiator' => [
            'class' => ContentNegotiator::class,
            'formats' => ['application/json' => Response::FORMAT_JSON],
        ]];
    }

    public function actionYookassa(): array
    {
        RateLimiter::enforce('webhook-yookassa', 600, 60);

        if ($this->ipCheckEnabled()) {
            $ip = (string) Yii::$app->request->userIP;
            if ($ip === '' || !YooKassaIpAllowlist::contains($ip)) {
                Yii::warning('Rejected YooKassa webhook from disallowed IP: ' . $ip, __METHOD__);

                throw new \yii\web\ForbiddenHttpException('Webhook source is not allowed');
            }
        }

        $body = (string) Yii::$app->request->rawBody;
        try {
            $event = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new BadRequestHttpException('Invalid JSON payload', 0, $exception);
        }
        if (!is_array($event) || !is_array($event['object'] ?? null)) {
            throw new BadRequestHttpException('Malformed YooKassa notification');
        }

        try {
            $config = YooKassaConfig::fromEnv();
        } catch (DomainException $exception) {
            Yii::error('YooKassa webhook received but credentials are missing: ' . $exception->getMessage(), __METHOD__);

            throw new HttpException(503, 'Payment provider is not configured', 0, $exception);
        }

        $connectionId = Yii::$app->db->createCommand(
            "SELECT id FROM {{%bank_connections}}
             WHERE bank_code = 'yookassa' AND environment = :environment AND status = 'active'
             ORDER BY id DESC LIMIT 1",
            [':environment' => $config->environment]
        )->queryScalar();
        if ($connectionId === false) {
            Yii::error('YooKassa bank connection is not configured for environment ' . $config->environment, __METHOD__);

            throw new HttpException(503, 'Payment provider connection is not configured');
        }

        $processor = new YooKassaWebhookProcessor(
            Yii::$app->db,
            new YooKassaClient($config),
            (int) $connectionId
        );

        try {
            $result = $processor->handle($event);
        } catch (YooKassaTransientException $exception) {
            Yii::warning('YooKassa webhook transient failure: ' . $exception->getMessage(), __METHOD__);

            throw new HttpException(503, 'Temporary provider failure; retry later', 0, $exception);
        } catch (\Throwable $exception) {
            Yii::error('YooKassa webhook processing failure: ' . $exception->getMessage(), __METHOD__);

            throw new HttpException(503, 'Webhook processing failure; retry later', 0, $exception);
        }

        if (in_array($result['outcome'], ['rejected'], true)) {
            Yii::warning('YooKassa webhook rejected: ' . $result['outcome'], __METHOD__);
        }

        $eventType = is_string($event['event'] ?? null) ? $event['event'] : 'unknown';
        $objectId = is_array($event['object'] ?? null) && is_string($event['object']['id'] ?? null) ? $event['object']['id'] : null;
        (new AuditLog(Yii::$app->db))->insert(
            action: 'payment.webhook.yookassa',
            entityType: 'payment_webhook',
            actorUserId: null,
            entityId: $objectId,
            ipAddress: Yii::$app->request->userIP,
            userAgent: substr((string) Yii::$app->request->userAgent, 0, 500),
            afterData: ['outcome' => $result['outcome'], 'event' => $eventType],
        );

        return [
            'status' => 'ok',
            'outcome' => $result['outcome'],
        ];
    }

    /**
     * En producción siempre se exige allowlist. El bypass solo es válido en
     * desarrollo local, donde YooKassa no puede alcanzar el equipo.
     */
    private function ipCheckEnabled(): bool
    {
        return !(
            getenv('SEDERG_AUTH_MODE') === 'development'
            && getenv(YooKassaConfig::ENV_WEBHOOK_IP_CHECK) === 'disabled'
        );
    }
}
