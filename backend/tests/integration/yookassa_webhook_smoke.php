<?php

declare(strict_types=1);

/**
 * Smoke test de integración del flujo YooKassa contra PostgreSQL.
 *
 * Cubre los casos que los tests unitarios no pueden probar:
 *   - pago confirmado → depósito confirmed + transición + asiento;
 *   - webhook duplicado (idempotencia);
 *   - importe distinto → reconciliation_cases sin mover dinero;
 *   - pago tardío después de cancelar el depósito;
 *   - reembolso → depósito refunded + asiento inverso.
 *
 * Todo se ejecuta dentro de una transacción que se revierte al final, por lo
 * que no deja datos en la BD. Requiere las migraciones aplicadas (incluida
 * m261123_000020_create_yookassa_integration).
 *
 * Ejecutar en el contenedor del backend:
 *   php tests/integration/yookassa_webhook_smoke.php
 */

require __DIR__ . '/../../vendor/autoload.php';
// yii\db\Connection necesita la clase global Yii y sus alias, que Composer no carga.
require_once __DIR__ . '/../../vendor/yiisoft/yii2/Yii.php';

use app\Infrastructure\Payment\YooKassa\YooKassaApiException;
use app\Infrastructure\Payment\YooKassa\YooKassaGateway;
use app\Infrastructure\Payment\YooKassa\YooKassaProductionGate;
use app\Infrastructure\Payment\YooKassaWebhookProcessor;
use yii\db\Connection;

function assertTrue(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
    echo "PASS: {$message}\n";
}

function uuid(): string
{
    $bytes = random_bytes(16);
    $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
    $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
}

/** Doble de API: devuelve los objetos que el procesador re-consulta. */
final class SmokeYooKassaGateway implements YooKassaGateway
{
    /** @var array<string,array<string,mixed>> */
    public array $payments = [];
    /** @var array<string,array<string,mixed>> */
    public array $refunds = [];

    public function createPayment(array $payload, string $idempotenceKey): array
    {
        throw new LogicException('Not used by this smoke test');
    }

    public function getPayment(string $paymentId): array
    {
        if (!isset($this->payments[$paymentId])) {
            throw new YooKassaApiException('Not found', 404, 'not_found');
        }

        return $this->payments[$paymentId];
    }

    public function createRefund(array $payload, string $idempotenceKey): array
    {
        throw new LogicException('Not used by this smoke test');
    }

    public function getRefund(string $refundId): array
    {
        if (!isset($this->refunds[$refundId])) {
            throw new YooKassaApiException('Not found', 404, 'not_found');
        }

        return $this->refunds[$refundId];
    }

    public function createPayout(array $payload, string $idempotenceKey): array
    {
        throw new LogicException('Payouts are out of scope');
    }
}

$dsn = getenv('SEDERG_DB_DSN') ?: 'pgsql:host=127.0.0.1;port=5432;dbname=sederg_pay';
$db = new Connection([
    'dsn' => $dsn,
    'username' => getenv('SEDERG_DB_USER') ?: 'sederg_app',
    'password' => getenv('SEDERG_DB_PASSWORD') ?: '',
]);
$db->open();

// Con SEDERG_SMOKE_ENVIRONMENT=production se valida el mismo flujo usando la
// conexión de producción (con credenciales de prueba). Por defecto usa sandbox.
$environment = strtolower(trim((string) (getenv('SEDERG_SMOKE_ENVIRONMENT') ?: 'sandbox')));
if (!in_array($environment, ['sandbox', 'production'], true)) {
    fwrite(STDERR, "FAIL: SEDERG_SMOKE_ENVIRONMENT debe ser sandbox o production\n");
    exit(1);
}

$transaction = $db->beginTransaction();
try {
    $connectionId = $db->createCommand(
        "SELECT id FROM {{%bank_connections}}
         WHERE bank_code='yookassa' AND environment=:environment AND status='active'
         ORDER BY id DESC LIMIT 1",
        [':environment' => $environment]
    )->queryScalar();
    assertTrue($connectionId !== false, "la conexión {$environment} de YooKassa está activa (ejecuta la migración 000020)");

    $productionConfig = $db->createCommand(
        "SELECT configuration FROM {{%bank_connections}}
         WHERE bank_code='yookassa' AND environment='production' LIMIT 1"
    )->queryScalar();
    if ($environment === 'production') {
        assertTrue(
            YooKassaProductionGate::flag($productionConfig) === true,
            'la conexión de producción tiene production_enabled=true'
        );
        $cardConfig = $db->createCommand(
            "SELECT configuration FROM {{%funding_payment_methods}} WHERE code='ru_yookassa_card'"
        )->queryScalar();
        assertTrue(
            YooKassaProductionGate::flag($cardConfig) === true,
            'ru_yookassa_card tiene production_enabled=true'
        );
    } else {
        assertTrue(
            YooKassaProductionGate::flag($productionConfig) === false,
            'la conexión de producción se siembra con production_enabled=false'
        );
        $activeProductionMethods = (int) $db->createCommand(
            "SELECT COUNT(*) FROM {{%funding_payment_methods}} WHERE code LIKE 'ru_yookassa_%' AND is_active=TRUE
             AND country_id IN (SELECT id FROM {{%countries}} WHERE iso2='RU')"
        )->queryScalar();
        assertTrue($activeProductionMethods === 0, 'los métodos YooKassa siguen inactivos hasta activación explícita');
    }

    $ruCountryId = $db->createCommand("SELECT id FROM {{%countries}} WHERE iso2='RU' LIMIT 1")->queryScalar();
    $ledgerAccounts = $db->createCommand(
        "SELECT code FROM {{%ledger_accounts}}
         WHERE code IN ('ledger-yookassa-funds-rub','ledger-yookassa-deposits-rub')"
    )->queryColumn();
    assertTrue(count($ledgerAccounts) === 2, 'las cuentas contables de YooKassa están sembradas');

    $suffix = strtolower(substr(uuid(), 0, 8));
    $userPublicId = uuid();
    $db->createCommand()->insert('{{%users}}', [
        'public_id' => $userPublicId,
        'email' => 'yk-smoke-' . $suffix . '@sederg.invalid',
        'password_hash' => password_hash('smoke-only', PASSWORD_DEFAULT),
        'status' => 'active',
        'preferred_language' => 'es',
        'email_verified_at' => gmdate('Y-m-d H:i:s'),
    ])->execute();
    $userId = (int) $db->createCommand("SELECT currval(pg_get_serial_sequence('users','id'))")->queryScalar();

    $db->createCommand()->insert('{{%beneficiaries}}', [
        'public_id' => uuid(),
        'sender_user_id' => $userId,
        'country_id' => $ruCountryId,
        'first_name' => 'YK',
        'last_name' => 'Smoke',
        'payout_method_code' => 'bank_account',
        'status' => 'active',
    ])->execute();
    $beneficiaryId = (int) $db->createCommand("SELECT currval(pg_get_serial_sequence('beneficiaries','id'))")->queryScalar();

    $createRemittance = static function (string $label) use ($db, $connectionId, $userId, $beneficiaryId, $ruCountryId, $environment): array {
        $publicId = uuid();
        $reference = 'YK-' . strtoupper(substr(uuid(), 0, 12));
        $db->createCommand()->insert('{{%remittances}}', [
            'public_id' => $publicId,
            'reference' => $reference,
            'sender_user_id' => $userId,
            'beneficiary_id' => $beneficiaryId,
            'direction' => 'ru_to_cu',
            'source_country_id' => $ruCountryId,
            'destination_country_id' => $db->createCommand("SELECT id FROM {{%countries}} WHERE iso2='CU' LIMIT 1")->queryScalar(),
            'send_amount' => '15000.00',
            'send_currency' => 'RUB',
            'receive_amount' => '150000.00',
            'receive_currency' => 'CUP',
            'exchange_rate' => '10.0000000000',
            'fee_amount' => '0.00',
            'fee_currency' => 'RUB',
            'total_debit_amount' => '15000.00',
            'status' => 'awaiting_payment',
            'metadata' => new yii\db\JsonExpression(['scenario' => $label]),
        ])->execute();
        $remittanceId = (int) $db->createCommand("SELECT currval(pg_get_serial_sequence('remittances','id'))")->queryScalar();

        $depositPublicId = uuid();
        $paymentReference = 'PAY-' . strtoupper(bin2hex(random_bytes(6)));
        $db->createCommand()->insert('{{%deposit_requests}}', [
            'public_id' => $depositPublicId,
            'remittance_id' => $remittanceId,
            'bank_connection_id' => $connectionId,
            'expected_amount' => '15000.00',
            'currency_code' => 'RUB',
            'payment_reference' => $paymentReference,
            'status' => 'pending',
            'expires_at' => gmdate('Y-m-d H:i:s', time() + 86400),
            'account_snapshot' => new yii\db\JsonExpression([
                'provider' => 'yookassa',
                'environment' => $environment,
                'qr_type' => 'yookassa_sbp',
            ]),
        ])->execute();

        return [
            'remittance_id' => $remittanceId,
            'remittance_public_id' => $publicId,
            'deposit_id' => (int) $db->createCommand("SELECT currval(pg_get_serial_sequence('deposit_requests','id'))")->queryScalar(),
            'deposit_public_id' => $depositPublicId,
            'payment_reference' => $paymentReference,
        ];
    };

    $gateway = new SmokeYooKassaGateway();
    $processor = new YooKassaWebhookProcessor($db, $gateway, (int) $connectionId);

    $makePayment = static function (string $id, array $fixture, string $amount = '15000.00'): array {
        return [
            'id' => $id,
            'status' => 'succeeded',
            'paid' => true,
            'amount' => ['value' => $amount, 'currency' => 'RUB'],
            'metadata' => [
                'payment_reference' => $fixture['payment_reference'],
                'deposit_public_id' => $fixture['deposit_public_id'],
            ],
            'payment_method' => ['type' => 'sbp', 'title' => 'СБП'],
            'created_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'captured_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'description' => 'SEDERG_PAY smoke',
        ];
    };

    // 1) Pago correcto.
    $ok = $createRemittance('succeeded');
    $okPaymentId = 'pay-ok-' . $suffix;
    $gateway->payments[$okPaymentId] = $makePayment($okPaymentId, $ok);
    $okEvent = ['event' => 'payment.succeeded', 'object' => $gateway->payments[$okPaymentId]];
    $result = $processor->handle($okEvent);
    assertTrue($result['outcome'] === 'confirmed', 'pago succeeded confirma el depósito');

    $deposit = $db->createCommand('SELECT status, matched_transaction_id FROM {{%deposit_requests}} WHERE id=:id', [':id' => $ok['deposit_id']])->queryOne();
    $remittanceStatus = $db->createCommand('SELECT status FROM {{%remittances}} WHERE id=:id', [':id' => $ok['remittance_id']])->queryScalar();
    assertTrue($deposit['status'] === 'confirmed' && $deposit['matched_transaction_id'] !== null, 'el depósito queda confirmed con transación vinculada');
    assertTrue($remittanceStatus === 'compliance_review', 'la remesa pasa a compliance_review');
    assertTrue((int) $db->createCommand("SELECT COUNT(*) FROM {{%ledger_transactions}} WHERE reference='DEPOSIT-" . (int) $deposit['matched_transaction_id'] . "'")->queryScalar() === 1, 'se asienta el cargo en ledger');
    assertTrue((int) $db->createCommand("SELECT COUNT(*) FROM {{%remittance_state_events}} WHERE remittance_id=:id", [':id' => $ok['remittance_id']])->queryScalar() === 1, 'se registra el evento de transición');

    // 2) Reentrega del mismo webhook: no debe duplicar nada.
    $result = $processor->handle($okEvent);
    assertTrue($result['outcome'] === 'duplicate', 'un webhook repetido se marca como duplicate');
    assertTrue((int) $db->createCommand('SELECT COUNT(*) FROM {{%bank_webhook_events}} WHERE event_type=:type', [':type' => 'payment.succeeded'])->queryScalar() === 1, 'no se inserta un segundo evento');
    assertTrue((int) $db->createCommand('SELECT COUNT(*) FROM {{%ledger_transactions}}')->queryScalar() === 1, 'no se asienta dos veces el mismo pago');

    // 3) Importe distinto: no se confirma, se abre caso de conciliación.
    $mismatch = $createRemittance('amount_mismatch');
    $mismatchPaymentId = 'pay-mismatch-' . $suffix;
    $gateway->payments[$mismatchPaymentId] = $makePayment($mismatchPaymentId, $mismatch, '14000.00');
    $result = $processor->handle(['event' => 'payment.succeeded', 'object' => $gateway->payments[$mismatchPaymentId]]);
    assertTrue($result['outcome'] === 'amount_mismatch', 'un importe menor se detecta como amount_mismatch');
    assertTrue((int) $db->createCommand('SELECT COUNT(*) FROM {{%reconciliation_cases}} WHERE case_type=:type', [':type' => 'amount_mismatch'])->queryScalar() === 1, 'se abre caso amount_mismatch');
    assertTrue($db->createCommand('SELECT status FROM {{%deposit_requests}} WHERE id=:id', [':id' => $mismatch['deposit_id']])->queryScalar() === 'pending', 'el depósito sigue pendiente');
    assertTrue((int) $db->createCommand('SELECT COUNT(*) FROM {{%ledger_transactions}}')->queryScalar() === 1, 'un pago con importe erróneo no genera asiento');

    // 4) Pago tardío: el depósito ya fue cancelado.
    $db->createCommand()->update('{{%deposit_requests}}', ['status' => 'failed'], ['id' => $mismatch['deposit_id']])->execute();
    $latePaymentId = 'pay-late-' . $suffix;
    $gateway->payments[$latePaymentId] = $makePayment($latePaymentId, $mismatch);
    $result = $processor->handle(['event' => 'payment.succeeded', 'object' => $gateway->payments[$latePaymentId]]);
    assertTrue($result['outcome'] === 'late_payment', 'un pago tras cancelar el depósito se marca late_payment');
    assertTrue((int) $db->createCommand('SELECT COUNT(*) FROM {{%reconciliation_cases}} WHERE case_type=:type', [':type' => 'late_payment'])->queryScalar() === 1, 'se abre caso late_payment');

    // 5) Reembolso del pago correcto: revierte el asiento.
    $refundId = 'reund-ok-' . $suffix;
    $gateway->refunds[$refundId] = [
        'id' => $refundId,
        'status' => 'succeeded',
        'payment_id' => $okPaymentId,
        'amount' => ['value' => '15000.00', 'currency' => 'RUB'],
        'created_at' => gmdate('Y-m-d\TH:i:s\Z'),
    ];
    $result = $processor->handle(['event' => 'refund.succeeded', 'object' => $gateway->refunds[$refundId]]);
    assertTrue($result['outcome'] === 'refunded', 'el reembolso se procesa');
    assertTrue($db->createCommand('SELECT status FROM {{%deposit_requests}} WHERE id=:id', [':id' => $ok['deposit_id']])->queryScalar() === 'refunded', 'el depósito pasa a refunded');
    assertTrue((int) $db->createCommand('SELECT COUNT(*) FROM {{%ledger_transactions}}')->queryScalar() === 2, 'el reembolso genera un asiento inverso');
    assertTrue((int) $db->createCommand('SELECT COUNT(*) FROM {{%ledger_entries}}')->queryScalar() === 4, 'cada asiento tiene dos partidas');

    echo "All YooKassa webhook integration checks passed.\n";
} finally {
    if ($transaction->getIsActive()) {
        $transaction->rollBack();
    }
    $db->close();
}
