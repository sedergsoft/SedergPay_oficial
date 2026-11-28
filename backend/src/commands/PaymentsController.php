<?php

declare(strict_types=1);

namespace app\commands;

use app\Infrastructure\Payment\YooKassa\YooKassaClient;
use app\Infrastructure\Payment\YooKassa\YooKassaConfig;
use app\Infrastructure\Payment\YooKassa\YooKassaTransientException;
use app\Infrastructure\Payment\YooKassaWebhookProcessor;
use DomainException;
use Yii;
use yii\console\Controller;
use yii\console\ExitCode;

/**
 * Conciliación activa de YooKassa.
 *
 * Los webhooks se pierden: este job consulta los pagos pendientes y aplica el
 * mismo procesador idempotente que el webhook.
 */
final class PaymentsController extends Controller
{
    /**
     * Sincroniza los depósitos YooKassa pendientes de las últimas 48 horas.
     *
     * Uso: yii payments/sync-yookassa [--limit=50]
     */
    public function actionSyncYookassa(int $limit = 50): int
    {
        $limit = max(1, min($limit, 500));

        try {
            $config = YooKassaConfig::fromEnv();
        } catch (DomainException $exception) {
            $this->stderr('YooKassa is not configured: ' . $exception->getMessage() . "\n");

            return ExitCode::CONFIG;
        }

        $db = Yii::$app->db;
        $connectionId = $db->createCommand(
            "SELECT id FROM {{%bank_connections}}
             WHERE bank_code = 'yookassa' AND environment = :environment AND status = 'active'
             ORDER BY id DESC LIMIT 1",
            [':environment' => $config->environment]
        )->queryScalar();
        if ($connectionId === false) {
            $this->stderr('No active YooKassa bank connection for environment ' . $config->environment . "\n");

            return ExitCode::CONFIG;
        }

        $rows = $db->createCommand(sprintf(
            "SELECT public_id, provider_payment_id
             FROM {{%%deposit_requests}}
             WHERE bank_connection_id = :connection_id
               AND status = 'pending'
               AND provider_payment_id IS NOT NULL
               AND created_at > CURRENT_TIMESTAMP - INTERVAL '48 hours'
             ORDER BY created_at ASC
             LIMIT %d",
            $limit
        ), [':connection_id' => (int) $connectionId])->queryAll();

        $gateway = new YooKassaClient($config);
        $processor = new YooKassaWebhookProcessor($db, $gateway, (int) $connectionId);

        $counts = [];
        $errors = 0;
        foreach ($rows as $row) {
            $paymentId = (string) $row['provider_payment_id'];
            try {
                $payment = $gateway->getPayment($paymentId);
                $status = (string) ($payment['status'] ?? '');
                if (!in_array($status, ['succeeded', 'canceled'], true)) {
                    $counts['still_pending'] = ($counts['still_pending'] ?? 0) + 1;
                    continue;
                }

                $result = $processor->handle([
                    'event' => 'payment.' . $status,
                    'object' => $payment,
                ], true);
                $outcome = $result['outcome'];
                $counts[$outcome] = ($counts[$outcome] ?? 0) + 1;
            } catch (YooKassaTransientException $exception) {
                $errors++;
                Yii::warning('YooKassa sync transient error for ' . $paymentId . ': ' . $exception->getMessage(), __METHOD__);
            } catch (\Throwable $exception) {
                $errors++;
                Yii::warning('YooKassa sync error for ' . $paymentId . ': ' . $exception->getMessage(), __METHOD__);
            }
        }

        $summary = [];
        foreach ($counts as $outcome => $count) {
            $summary[] = $outcome . '=' . $count;
        }
        $this->stdout(sprintf(
            "YooKassa sync: revisados=%d, errores=%d%s\n",
            count($rows),
            $errors,
            $summary === [] ? '' : ', ' . implode(', ', $summary)
        ));

        return $errors > 0 ? ExitCode::SOFTWARE : ExitCode::OK;
    }
}
