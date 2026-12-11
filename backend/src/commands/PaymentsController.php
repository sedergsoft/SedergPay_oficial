<?php

declare(strict_types=1);

namespace app\commands;

use app\Infrastructure\Payment\PaymentIntentService;
use app\Infrastructure\Payment\YooKassa\YooKassaClient;
use app\Infrastructure\Payment\YooKassa\YooKassaConfig;
use app\Infrastructure\Payment\YooKassa\YooKassaProductionGate;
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
    /** Máximo de depósitos revisados por `payments/sync-yookassa`. */
    public int $limit = 50;

    /** Valida las credenciales contra la API en `payments/check-yookassa`. */
    public bool $probe = false;

    /**
     * Opciones con nombre aceptadas por cada acción.
     *
     * Yii2 las enlaza a propiedades públicas y las elimina de los argumentos
     * posicionales. Sin declararlas, `--limit=50` (usado por el cron) falla
     * con "Unknown option: --limit" y el job no se ejecuta.
     *
     * @param string $actionID
     * @return list<string>
     */
    public function options($actionID)
    {
        return match ($actionID) {
            'sync-yookassa' => ['limit'],
            'check-yookassa' => ['probe'],
            default => [],
        };
    }

    /**
     * Retira los intentos de pago cuya fecha límite ya pasó.
     *
     * Uso: yii payments/expire
     */
    public function actionExpire(): int
    {
        $expired = (new PaymentIntentService(Yii::$app->db))->expireStale();
        $this->stdout("Expired {$expired} payment intent(s)." . PHP_EOL);

        return ExitCode::OK;
    }

    /**
     * Resumen del estado de los intentos de pago.
     *
     * Uso: yii payments/status
     */
    public function actionStatus(): int
    {
        $db = Yii::$app->db;
        $rows = $db->createCommand(
            'SELECT status, COUNT(*) AS total FROM {{%deposit_requests}} GROUP BY status ORDER BY status'
        )->queryAll();
        $pending = (int) $db->createCommand(
            "SELECT COUNT(*) FROM {{%deposit_requests}}
             WHERE status='pending' AND expires_at IS NOT NULL AND expires_at<=CURRENT_TIMESTAMP"
        )->queryScalar();

        $this->stdout('Payment intents' . PHP_EOL);
        if ($rows === []) {
            $this->stdout('  (none)' . PHP_EOL);
        }
        foreach ($rows as $row) {
            $this->stdout('  ' . str_pad((string) $row['status'], 12) . $row['total'] . PHP_EOL);
        }
        $this->stdout('  pending past deadline: ' . $pending . PHP_EOL);

        return ExitCode::OK;
    }

    /**
     * Sincroniza los depósitos YooKassa pendientes de las últimas 48 horas.
     *
     * Uso: yii payments/sync-yookassa [--limit=50]
     */
    public function actionSyncYookassa(): int
    {
        $limit = max(1, min($this->limit, 500));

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

    /**
     * Diagnóstico de solo lectura de la integración YooKassa.
     *
     * Uso: yii payments/check-yookassa [--probe=1]
     *
     * No imprime secretos. Con --probe=1 valida además las credenciales
     * contra la API (una consulta de pago inexistente: 401/403 = credenciales
     * rechazadas, cualquier otro código = autenticación aceptada).
     */
    public function actionCheckYookassa(): int
    {
        $probe = $this->probe;
        $problems = [];
        $warnings = [];

        $environment = null;
        try {
            $environment = YooKassaConfig::environmentFromEnv();
        } catch (DomainException $exception) {
            $problems[] = $exception->getMessage();
        }

        $shopId = trim((string) getenv(YooKassaConfig::ENV_SHOP_ID));
        $secretKey = trim((string) getenv(YooKassaConfig::ENV_SECRET_KEY));
        $returnUrl = trim((string) getenv(YooKassaConfig::ENV_RETURN_URL));
        $apiBase = trim((string) (getenv(YooKassaConfig::ENV_API_BASE) ?: 'https://api.yookassa.ru/v3'));

        $this->stdout("Diagnóstico YooKassa (solo lectura)\n");
        $this->stdout('  entorno      : ' . ($environment ?? 'INVÁLIDO') . "\n");
        $this->stdout('  shop id      : ' . ($shopId !== '' ? 'presente' : 'AUSENTE') . "\n");
        $secretLabel = $secretKey === '' ? 'AUSENTE' : 'presente';
        if ($secretKey !== '' && YooKassaConfig::usesTestSecretKey()) {
            $secretLabel .= ' (clave test_)';
        }
        $this->stdout('  secret key   : ' . $secretLabel . "\n");
        $this->stdout('  api base     : ' . $apiBase . "\n");
        $this->stdout('  return url   : ' . ($returnUrl !== '' ? $returnUrl : 'AUSENTE') . "\n");

        if ($shopId === '' || $secretKey === '') {
            $problems[] = 'Faltan YOOKASSA_SHOP_ID/YOOKASSA_SECRET_KEY en el entorno del backend.';
        }
        // Una clave test_ en producción no mueve dinero real: el catálogo no
        // debe presentarla como cobro productivo salvo escape explícito.
        if (
            $environment === 'production'
            && $secretKey !== ''
            && YooKassaConfig::usesTestSecretKey()
        ) {
            if (YooKassaConfig::allowsTestKeysInProduction()) {
                $warnings[] = 'Producción usa una clave test_ (YOOKASSA_ALLOW_TEST_KEYS=1): los pagos no mueven dinero real.';
            } else {
                $problems[] = 'YOOKASSA_SECRET_KEY es una clave test_ con YOOKASSA_ENVIRONMENT=production; '
                    . 'usa la clave real o define YOOKASSA_ALLOW_TEST_KEYS=1 para una fase de prueba controlada.';
            }
        }
        if ($returnUrl === '') {
            $problems[] = 'YOOKASSA_RETURN_URL está vacío: los pagos con redirección no pueden crearse.';
        } elseif (!YooKassaConfig::isAllowedReturnUrl($returnUrl)) {
            $problems[] = 'YOOKASSA_RETURN_URL no es una URL HTTPS absoluta válida.';
        }
        if (!str_starts_with($apiBase, 'https://')) {
            $problems[] = 'YOOKASSA_API_BASE debe usar HTTPS.';
        }

        if ($environment !== null) {
            $db = Yii::$app->db;

            $connection = $db->createCommand(
                "SELECT id,status,configuration FROM {{%bank_connections}}
                 WHERE bank_code = 'yookassa' AND environment = :environment
                 ORDER BY id DESC LIMIT 1",
                [':environment' => $environment]
            )->queryOne();
            if ($connection === false) {
                $problems[] = 'No existe una conexión YooKassa para el entorno "' . $environment . '".';
                $connectionId = null;
            } else {
                $connectionId = (int) $connection['id'];
                $active = (string) $connection['status'] === 'active';
                $enabled = YooKassaProductionGate::flag($connection['configuration'] ?? null);
                $this->stdout(sprintf(
                    "  conexión     : id=%d status=%s production_enabled=%s\n",
                    (int) $connection['id'],
                    (string) $connection['status'],
                    $enabled ? 'true' : 'false'
                ));
                if (!$active) {
                    $problems[] = 'La conexión YooKassa "' . $environment . '" no está activa.';
                }
                if ($environment === 'production' && !$enabled) {
                    $problems[] = 'La conexión de producción no tiene configuration.production_enabled=true.';
                }
            }

            // El webhook confirma el depósito y, en la misma transacción, asienta
            // la recepción de fondos. Si falta una cuenta contable, el asiento
            // falla, se revierte la confirmación y el pago queda pendiente.
            $requiredAccounts = [
                'accounting-cash-rub',
                'accounting-commission-rub',
                'accounting-clearing-rub',
            ];
            $existingAccounts = $db->createCommand(
                'SELECT code FROM {{%ledger_accounts}} WHERE status = :status AND code LIKE :prefix',
                [':status' => 'active', ':prefix' => 'accounting-%']
            )->queryColumn();
            $missingAccounts = array_values(array_diff($requiredAccounts, array_map('strval', $existingAccounts)));
            if ($missingAccounts !== []) {
                $problems[] = 'Faltan cuentas contables que el webhook necesita: ' . implode(', ', $missingAccounts)
                    . '. La confirmación del pago se revertirá hasta que existan.';
            }

            if ($connectionId !== null) {
                $pending = $db->createCommand(
                    "SELECT COUNT(*) FROM {{%deposit_requests}}
                     WHERE bank_connection_id = :id AND status = 'pending'
                       AND created_at < CURRENT_TIMESTAMP - INTERVAL '30 minutes'",
                    [':id' => $connectionId]
                )->queryScalar();
                $this->stdout('  pendientes   : ' . (int) $pending . " (más de 30 min)\n");
                if ((int) $pending > 0) {
                    $warnings[] = 'Hay ' . (int) $pending . ' depósito(s) pendientes de más de 30 min; revisa los eventos fallidos y el cron payments/sync-yookassa.';
                }

                $events = $db->createCommand(
                    "SELECT event_type, processing_status, verification_result, last_error, received_at
                     FROM {{%bank_webhook_events}}
                     WHERE bank_connection_id = :id AND processing_status <> 'processed'
                     ORDER BY received_at DESC LIMIT 5",
                    [':id' => $connectionId]
                )->queryAll();
                if ($events !== []) {
                    $this->stdout("  últimos eventos no procesados:\n");
                }
                foreach ($events as $event) {
                    $this->stdout(sprintf(
                        "    %s %s/%s%s\n",
                        (string) $event['received_at'],
                        (string) $event['event_type'],
                        (string) $event['processing_status'],
                        $event['last_error'] ? ' — ' . substr((string) $event['last_error'], 0, 200) : ''
                    ));
                }
            }

            $methods = $db->createCommand(
                "SELECT code,is_active,configuration FROM {{%funding_payment_methods}}
                 WHERE provider_code = 'yookassa' ORDER BY code"
            )->queryAll();
            if ($methods === []) {
                $problems[] = 'No hay métodos de fondeo YooKassa en la base de datos (¿migración pendiente?).';
            }
            foreach ($methods as $method) {
                $code = (string) $method['code'];
                $isActive = filter_var($method['is_active'], FILTER_VALIDATE_BOOLEAN);
                $methodEnabled = YooKassaProductionGate::flag($method['configuration'] ?? null);
                $accounts = (int) $db->createCommand(
                    'SELECT COUNT(*) FROM {{%funding_account_methods}} fam
                     INNER JOIN {{%platform_funding_accounts}} a ON a.id = fam.funding_account_id
                     INNER JOIN {{%funding_payment_methods}} m ON m.code = fam.payment_method_code
                     WHERE fam.payment_method_code = :code AND a.status = :status
                       AND a.environment = :environment AND a.account_holder_name = :holder
                       AND a.currency_code = m.currency_code AND a.country_id = m.country_id
                       AND (a.valid_from IS NULL OR a.valid_from <= CURRENT_TIMESTAMP)
                       AND (a.valid_until IS NULL OR a.valid_until > CURRENT_TIMESTAMP)',
                    [':code' => $code, ':status' => 'active', ':environment' => $environment, ':holder' => 'SEDERG_PAY']
                )->queryScalar();
                $this->stdout(sprintf(
                    "  método %-18s active=%s production_enabled=%s cuentas_activas=%d\n",
                    $code,
                    $isActive ? 'true' : 'false',
                    $methodEnabled ? 'true' : 'false',
                    $accounts
                ));
                if ($isActive && $accounts < 1) {
                    $problems[] = 'El método ' . $code . ' está activo pero no tiene cuenta receptora activa en "' . $environment . '"; no se mostrará a los usuarios.';
                }
                if ($isActive && $environment === 'production' && !$methodEnabled) {
                    $problems[] = 'El método ' . $code . ' está activo en producción sin configuration.production_enabled=true.';
                }
            }
        }

        $trustedProxies = trim((string) getenv('SEDERG_TRUSTED_PROXIES'));
        $ipCheck = trim((string) (getenv(YooKassaConfig::ENV_WEBHOOK_IP_CHECK) ?: 'enforce'));
        $this->stdout('  proxies      : ' . ($trustedProxies !== '' ? $trustedProxies : 'AUSENTE') . "\n");
        $this->stdout('  webhook IP   : ' . $ipCheck . "\n");
        if ($trustedProxies === '') {
            $warnings[] = 'SEDERG_TRUSTED_PROXIES está vacío: detrás de Caddy el webhook verá la IP del proxy y será rechazado (403).';
        }

        if ($probe && $environment !== null && $shopId !== '' && $secretKey !== '') {
            try {
                $client = new YooKassaClient(YooKassaConfig::fromEnv());
                try {
                    $client->getPayment('00000000-0000-0000-0000-000000000000');
                    $this->stdout("  credenciales : aceptadas (respuesta inesperada)\n");
                } catch (\app\Infrastructure\Payment\YooKassa\YooKassaApiException $exception) {
                    if (in_array($exception->httpStatus, [401, 403], true)) {
                        $problems[] = 'YooKassa rechazó las credenciales (HTTP ' . $exception->httpStatus . ').';
                    } else {
                        $this->stdout('  credenciales : aceptadas (HTTP ' . $exception->httpStatus . " al consultar un pago inexistente)\n");
                    }
                }
            } catch (YooKassaTransientException $exception) {
                $warnings[] = 'No se pudo contactar con YooKassa: ' . $exception->getMessage();
            } catch (DomainException $exception) {
                $problems[] = $exception->getMessage();
            }
        }

        foreach ($warnings as $warning) {
            $this->stdout('[aviso] ' . $warning . "\n");
        }
        foreach ($problems as $problem) {
            $this->stderr('[problema] ' . $problem . "\n");
        }

        if ($problems !== []) {
            $this->stderr('Resultado: FALLO (' . count($problems) . " problema(s))\n");

            return ExitCode::UNSPECIFIED_ERROR;
        }

        $this->stdout("Resultado: OK\n");

        return ExitCode::OK;
    }
}
