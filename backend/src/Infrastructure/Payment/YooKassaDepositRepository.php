<?php

declare(strict_types=1);

namespace app\Infrastructure\Payment;

use app\Domain\Ledger\DoubleEntryValidator;
use app\Domain\Remittance\RemittanceStateMachine;
use DomainException;
use yii\db\Connection;
use yii\db\IntegrityException;
use yii\db\JsonExpression;

/**
 * Persistencia del flujo de fondeo YooKassa.
 *
 * Mantiene el mismo esquema que el simulador: deposit_requests →
 * bank_transactions → ledger_transactions/ledger_entries, y usa
 * bank_webhook_events como bandeja de entrada idempotente.
 */
final class YooKassaDepositRepository
{
    private const ACCOUNT_FUNDS = 'ledger-yookassa-funds-rub';
    private const ACCOUNT_DEPOSITS = 'ledger-yookassa-deposits-rub';

    public function __construct(
        private readonly Connection $db,
        private readonly int $bankConnectionId
    ) {
    }

    public function beginEvent(
        string $eventType,
        string $providerEventId,
        array $payload,
        ?string $providerCreatedAt
    ): ?int {
        $id = $this->db->createCommand(
            'INSERT INTO {{%bank_webhook_events}}
                (bank_connection_id, provider_event_id, event_type, signature_valid, payload, processing_status, provider_created_at)
             VALUES (:connection_id, :event_id, :event_type, FALSE, CAST(:payload AS json), :status, :provider_created_at)
             ON CONFLICT (bank_connection_id, provider_event_id) DO NOTHING
             RETURNING id',
            [
                ':connection_id' => $this->bankConnectionId,
                ':event_id' => $providerEventId,
                ':event_type' => $eventType,
                ':payload' => json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                ':status' => 'received',
                ':provider_created_at' => $providerCreatedAt,
            ]
        )->queryScalar();

        return $id === false ? null : (int) $id;
    }

    public function markEvent(
        int $eventId,
        string $processingStatus,
        string $verificationMethod,
        string $verificationResult,
        ?string $error = null
    ): void {
        $this->db->createCommand()->update('{{%bank_webhook_events}}', [
            'processing_status' => $processingStatus,
            'verification_method' => $verificationMethod,
            'verification_result' => $verificationResult,
            'last_error' => $error,
            'processing_attempts' => new \yii\db\Expression('processing_attempts + 1'),
            'processed_at' => $processingStatus === 'processed' ? date('Y-m-d H:i:s') : null,
        ], ['id' => $eventId])->execute();
    }

    public function findDepositByReference(string $paymentReference): ?array
    {
        $row = $this->db->createCommand(
            'SELECT d.id, d.public_id, d.remittance_id, d.expected_amount, d.currency_code,
                    d.status, r.status AS remittance_status
             FROM {{%deposit_requests}} d
             JOIN {{%remittances}} r ON r.id = d.remittance_id
             WHERE d.payment_reference = :reference
             LIMIT 1',
            [':reference' => $paymentReference]
        )->queryOne();

        return $row === false ? null : $row;
    }

    public function findDepositByPublicId(string $publicId): ?array
    {
        $row = $this->db->createCommand(
            'SELECT d.id, d.public_id, d.remittance_id, d.expected_amount, d.currency_code,
                    d.status, r.status AS remittance_status
             FROM {{%deposit_requests}} d
             JOIN {{%remittances}} r ON r.id = d.remittance_id
             WHERE d.public_id = :public_id
             LIMIT 1',
            [':public_id' => $publicId]
        )->queryOne();

        return $row === false ? null : $row;
    }

    public function lockDeposit(int $depositId): ?array
    {
        $row = $this->db->createCommand(
            'SELECT id, public_id, remittance_id, expected_amount, currency_code, status, expires_at
             FROM {{%deposit_requests}} WHERE id = :id FOR UPDATE',
            [':id' => $depositId]
        )->queryOne();

        return $row === false ? null : $row;
    }

    public function lockRemittanceStatus(int $remittanceId): ?string
    {
        $status = $this->db->createCommand(
            'SELECT status FROM {{%remittances}} WHERE id = :id FOR UPDATE',
            [':id' => $remittanceId]
        )->queryScalar();

        return $status === false ? null : (string) $status;
    }

    public function findTransactionByProviderId(string $providerTransactionId): ?array
    {
        $row = $this->db->createCommand(
            'SELECT id, provider_transaction_id, amount, currency_code
             FROM {{%bank_transactions}}
             WHERE bank_connection_id = :connection_id AND provider_transaction_id = :provider_id
             LIMIT 1',
            [':connection_id' => $this->bankConnectionId, ':provider_id' => $providerTransactionId]
        )->queryOne();

        return $row === false ? null : $row;
    }

    /** @param array<string,mixed> $payment */
    public function recordPaymentTransaction(array $payment, string $transactionType = 'credit'): int
    {
        $paymentId = (string) ($payment['id'] ?? '');
        if ($paymentId === '') {
            throw new DomainException('YooKassa object without id');
        }

        $existing = $this->findTransactionByProviderId($paymentId);
        if ($existing !== null) {
            return (int) $existing['id'];
        }

        $metadata = is_array($payment['metadata'] ?? null) ? $payment['metadata'] : [];
        $method = is_array($payment['payment_method'] ?? null) ? $payment['payment_method'] : [];

        // Savepoint: si el INSERT choca con un duplicado (webhook concurrente),
        // la transacción externa sigue viva y se devuelve la fila existente.
        $savepoint = $this->db->beginTransaction();
        try {
            $this->db->createCommand()->insert('{{%bank_transactions}}', [
                'bank_connection_id' => $this->bankConnectionId,
                'provider_transaction_id' => $paymentId,
                'transaction_type' => $transactionType,
                'amount' => (string) ($payment['amount']['value'] ?? '0.00'),
                'currency_code' => (string) ($payment['amount']['currency'] ?? 'RUB'),
                'counterparty_name' => isset($method['title']) ? (string) $method['title'] : null,
                'payment_reference' => isset($metadata['payment_reference']) ? (string) $metadata['payment_reference'] : null,
                'description' => isset($payment['description']) ? substr((string) $payment['description'], 0, 500) : 'YooKassa payment',
                'booked_at' => $this->toDbDate((string) ($payment['captured_at'] ?? $payment['created_at'] ?? '')),
                'value_at' => null,
                'provider_status' => isset($payment['status']) ? (string) $payment['status'] : null,
                'raw_payload' => new JsonExpression($payment),
                'source' => 'api',
            ])->execute();
            $savepoint->commit();
        } catch (IntegrityException $exception) {
            $savepoint->rollBack();
            $existing = $this->findTransactionByProviderId($paymentId);
            if ($existing === null) {
                throw $exception;
            }

            return (int) $existing['id'];
        }

        return (int) $this->db->createCommand(
            "SELECT currval(pg_get_serial_sequence('bank_transactions', 'id'))"
        )->queryScalar();
    }

    public function confirmDeposit(int $depositId, int $bankTransactionId): void
    {
        $this->db->createCommand()->update('{{%deposit_requests}}', [
            'status' => 'confirmed',
            'matched_transaction_id' => $bankTransactionId,
            'confirmed_at' => date('Y-m-d H:i:s'),
        ], ['id' => $depositId])->execute();
    }

    public function failDeposit(int $depositId): void
    {
        $this->db->createCommand()->update(
            '{{%deposit_requests}}',
            ['status' => 'failed'],
            ['id' => $depositId, 'status' => 'pending']
        )->execute();
    }

    public function markDepositRefunded(int $depositId): void
    {
        $this->db->createCommand()->update(
            '{{%deposit_requests}}',
            ['status' => 'refunded'],
            ['id' => $depositId, 'status' => 'confirmed']
        )->execute();
    }

    public function transitionRemittance(int $remittanceId, string $from, string $to, string $reason): void
    {
        (new RemittanceStateMachine())->assertCanTransition($from, $to);
        $this->db->createCommand()->update('{{%remittances}}', ['status' => $to], ['id' => $remittanceId])->execute();
        $this->db->createCommand()->insert('{{%remittance_state_events}}', [
            'remittance_id' => $remittanceId,
            'from_status' => $from,
            'to_status' => $to,
            'actor_user_id' => null,
            'reason' => $reason,
        ])->execute();
    }

    public function postDepositLedger(
        int $remittanceId,
        string $currency,
        string $amount,
        string $providerPaymentId,
        int $bankTransactionId
    ): void {
        $this->postLedger(
            'DEPOSIT-' . $bankTransactionId,
            'deposit-yookassa:' . $providerPaymentId,
            $remittanceId,
            $currency,
            $amount,
            'YooKassa deposit'
        );
    }

    public function postRefundLedger(
        int $remittanceId,
        string $currency,
        string $amount,
        string $providerRefundId,
        int $bankTransactionId
    ): void {
        // Un reembolso revierte el asiento: baja el pasivo (depósitos) y el activo (fondos).
        $this->postLedger(
            'REFUND-' . $bankTransactionId,
            'refund-yookassa:' . $providerRefundId,
            $remittanceId,
            $currency,
            $amount,
            'YooKassa refund',
            self::ACCOUNT_DEPOSITS,
            self::ACCOUNT_FUNDS
        );
    }

    private function postLedger(
        string $reference,
        string $idempotencyPrefix,
        int $remittanceId,
        string $currency,
        string $amount,
        string $description,
        string $debitAccount = self::ACCOUNT_FUNDS,
        string $creditAccount = self::ACCOUNT_DEPOSITS
    ): void {
        if (strtoupper($currency) !== 'RUB') {
            throw new DomainException('YooKassa ledger accepts RUB only');
        }

        $existing = $this->db->createCommand(
            'SELECT id FROM {{%ledger_transactions}} WHERE reference = :reference LIMIT 1',
            [':reference' => $reference]
        )->queryScalar();
        if ($existing !== false) {
            return;
        }

        $accounts = $this->db->createCommand(
            'SELECT id, code FROM {{%ledger_accounts}} WHERE code IN (:debit, :credit)',
            [':debit' => $debitAccount, ':credit' => $creditAccount]
        )->queryAll();
        $byCode = [];
        foreach ($accounts as $account) {
            $byCode[(string) $account['code']] = (int) $account['id'];
        }
        if (!isset($byCode[$debitAccount], $byCode[$creditAccount])) {
            throw new \RuntimeException('YooKassa ledger accounts are not configured');
        }

        (new DoubleEntryValidator())->assertBalanced([
            ['direction' => 'debit', 'amount' => $amount, 'currency' => $currency],
            ['direction' => 'credit', 'amount' => $amount, 'currency' => $currency],
        ]);

        $this->db->createCommand()->insert('{{%ledger_transactions}}', [
            'public_id' => $this->uuid(),
            'reference' => $reference,
            'remittance_id' => $remittanceId,
            'status' => 'posted',
            'description' => $description,
            'posted_at' => date('Y-m-d H:i:s'),
        ])->execute();
        $transactionId = (int) $this->db->createCommand(
            "SELECT currval(pg_get_serial_sequence('ledger_transactions', 'id'))"
        )->queryScalar();

        $entries = [
            [$debitAccount, 'debit'],
            [$creditAccount, 'credit'],
        ];
        foreach ($entries as [$code, $direction]) {
            $this->db->createCommand()->insert('{{%ledger_entries}}', [
                'ledger_transaction_id' => $transactionId,
                'ledger_account_id' => $byCode[$code],
                'direction' => $direction,
                'amount' => $amount,
                'currency_code' => $currency,
                'idempotency_key' => $idempotencyPrefix . ':' . $direction,
            ])->execute();
        }
    }

    public function openReconciliationCase(
        string $caseType,
        int $bankTransactionId,
        ?int $depositId,
        ?int $remittanceId,
        array $notes
    ): void {
        $this->db->createCommand()->insert('{{%reconciliation_cases}}', [
            'bank_transaction_id' => $bankTransactionId,
            'deposit_request_id' => $depositId,
            'remittance_id' => $remittanceId,
            'case_type' => $caseType,
            'status' => 'open',
            'match_score' => null,
            'resolution_notes' => json_encode($notes, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
        ])->execute();
    }

    public function findDepositByPaymentTransaction(string $providerPaymentId): ?array
    {
        $row = $this->db->createCommand(
            'SELECT d.id, d.public_id, d.remittance_id, d.status, d.currency_code, d.expected_amount
             FROM {{%bank_transactions}} t
             JOIN {{%deposit_requests}} d ON d.matched_transaction_id = t.id
             WHERE t.bank_connection_id = :connection_id AND t.provider_transaction_id = :provider_id
             LIMIT 1',
            [':connection_id' => $this->bankConnectionId, ':provider_id' => $providerPaymentId]
        )->queryOne();

        return $row === false ? null : $row;
    }

    /** @return array{user_id:int,remittance_public_id:string,reference:string}|null */
    public function findNotificationTarget(int $remittanceId): ?array
    {
        $row = $this->db->createCommand(
            'SELECT sender_user_id AS user_id, public_id AS remittance_public_id, reference
             FROM {{%remittances}} WHERE id = :id LIMIT 1',
            [':id' => $remittanceId]
        )->queryOne();

        if ($row === false) {
            return null;
        }
        $row['user_id'] = (int) $row['user_id'];

        return $row;
    }

    private function toDbDate(string $value): string
    {
        if ($value === '') {
            return date('Y-m-d H:i:s');
        }

        try {
            return (new \DateTimeImmutable($value))->format('Y-m-d H:i:s');
        } catch (\Exception) {
            return date('Y-m-d H:i:s');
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
