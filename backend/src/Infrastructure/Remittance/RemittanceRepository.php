<?php

declare(strict_types=1);

namespace app\Infrastructure\Remittance;

use yii\db\Connection;
use yii\db\JsonExpression;
use yii\db\Transaction;

final class RemittanceRepository
{
    public function __construct(private readonly Connection $db)
    {
    }

    public function findIdempotency(string $scope, string $key): ?array
    {
        $row = $this->db->createCommand(
            'SELECT * FROM {{%idempotency_keys}} WHERE scope = :scope AND idempotency_key = :key AND (expires_at IS NULL OR expires_at > CURRENT_TIMESTAMP) LIMIT 1',
            [':scope' => $scope, ':key' => $key]
        )->queryOne();

        return $row === false ? null : $row;
    }

    public function findUserId(string $publicId): ?int
    {
        $id = $this->db->createCommand(
            'SELECT id FROM {{%users}} WHERE public_id = :public_id AND deleted_at IS NULL LIMIT 1',
            [':public_id' => $publicId]
        )->queryScalar();

        return $id === false ? null : (int) $id;
    }

    public function findQuoteForUser(string $publicId, int $userId): ?array
    {
        $row = $this->db->createCommand(
            'SELECT id, source_country_id, destination_country_id, send_amount, send_currency,
                    receive_amount, receive_currency, exchange_rate, fee_amount, fee_currency,
                    total_debit_amount, payout_method_code, fee_mode, status, expires_at
             FROM {{%remittance_quotes}}
             WHERE public_id = :public_id AND user_id = :user_id
             LIMIT 1',
            [':public_id' => $publicId, ':user_id' => $userId]
        )->queryOne();

        return $row === false ? null : $row;
    }

    public function findBeneficiaryForUser(string $publicId, int $userId): ?array
    {
        $row = $this->db->createCommand(
            'SELECT id, country_id, payout_method_code, payout_provider,
                    payout_account_last4, payout_card_last4
             FROM {{%beneficiaries}}
             WHERE public_id = :public_id AND sender_user_id = :user_id AND status = :status
             LIMIT 1',
            [':public_id' => $publicId, ':user_id' => $userId, ':status' => 'active']
        )->queryOne();

        return $row === false ? null : $row;
    }

    /**
     * Resuelve la direcciÃ³n del corredor a partir de los cÃ³digos ISO de los paÃ­ses,
     * en lugar de depender del orden numÃ©rico de las claves primarias.
     */
    public function findDirection(int $sourceCountryId, int $destinationCountryId): string
    {
        $rows = $this->db->createCommand(
            'SELECT id, iso2 FROM {{%countries}} WHERE id IN (:source, :destination)',
            [':source' => $sourceCountryId, ':destination' => $destinationCountryId]
        )->queryAll();

        $isoByCountry = [];
        foreach ($rows as $row) {
            $isoByCountry[(int) $row['id']] = strtolower((string) $row['iso2']);
        }
        $source = $isoByCountry[$sourceCountryId] ?? null;
        $destination = $isoByCountry[$destinationCountryId] ?? null;
        if ($source === null || $destination === null) {
            throw new \DomainException('Country not found for remittance direction');
        }

        return $source . '_to_' . $destination;
    }

    /**
     * Bloquea la cotizaciÃ³n y la marca como consumida, evitando que la misma
     * cotizaciÃ³n se use para crear varias remesas (incluso en peticiones concurrentes).
     */
    public function consumeQuote(int $quoteId, Transaction $transaction): void
    {
        $quote = $this->db->createCommand(
            'SELECT status, expires_at FROM {{%remittance_quotes}} WHERE id = :id FOR UPDATE',
            [':id' => $quoteId]
        )->queryOne();
        if ($quote === false) {
            throw new \DomainException('Quote not found');
        }
        if ($quote['status'] !== 'valid' || new \DateTimeImmutable($quote['expires_at']) <= new \DateTimeImmutable()) {
            throw new \DomainException('Quote is expired or unavailable');
        }
        $this->db->createCommand()->update(
            '{{%remittance_quotes}}',
            ['status' => 'used'],
            ['id' => $quoteId]
        )->execute();
    }

    public function save(
        int $userId,
        array $quote,
        array $beneficiary,
        string $publicId,
        string $reference,
        string $direction,
        array $metadata,
        Transaction $transaction,
        string $status = 'awaiting_payment'
    ): int {
        // Snapshot the payout method and masked destination details selected for this
        // operation. The beneficiary's preferred method may change later.
        $metadata['payout_method_code'] = $quote['payout_method_code'];
        $metadata['fee_mode'] = $quote['fee_mode'] ?? 'add_to_send';
        $metadata['fee_amount_snapshot'] = $quote['fee_amount'];
        $metadata['fee_currency_snapshot'] = $quote['fee_currency'];
        $metadata['payout_provider_snapshot'] = $beneficiary['payout_provider'] ?? null;
        $metadata['payout_account_last4_snapshot'] = $quote['payout_method_code'] === 'bank_account' ? ($beneficiary['payout_account_last4'] ?? null) : null;
        $metadata['payout_card_last4_snapshot'] = $quote['payout_method_code'] === 'card_transfer' ? ($beneficiary['payout_card_last4'] ?? null) : null;
        $this->db->createCommand()->insert('{{%remittances}}', [
            'public_id' => $publicId,
            'reference' => $reference,
            'sender_user_id' => $userId,
            'beneficiary_id' => $beneficiary['id'],
            'quote_id' => $quote['id'],
            'direction' => $direction,
            'source_country_id' => $quote['source_country_id'],
            'destination_country_id' => $quote['destination_country_id'],
            'send_amount' => $quote['send_amount'],
            'send_currency' => $quote['send_currency'],
            'receive_amount' => $quote['receive_amount'],
            'receive_currency' => $quote['receive_currency'],
            'exchange_rate' => $quote['exchange_rate'],
            'fee_amount' => $quote['fee_amount'],
            'fee_currency' => $quote['fee_currency'],
            'total_debit_amount' => $quote['total_debit_amount'],
            'status' => $status,
            'compliance_status' => 'pending',
            'metadata' => new JsonExpression($metadata),
        ])->execute();
        $remittanceId = (int) $this->db->createCommand("SELECT currval(pg_get_serial_sequence('remittances', 'id'))")->queryScalar();

        $this->db->createCommand()->insert('{{%remittance_state_events}}', [
            'remittance_id' => $remittanceId,
            'from_status' => null,
            'to_status' => $status,
            'actor_user_id' => $userId,
            'reason' => $status === 'liquidity_review'
                ? 'Remittance created; destination company balance does not cover the payout'
                : 'Remittance created from valid quote',
        ])->execute();

        return $remittanceId;
    }

    public function saveIdempotency(
        string $scope,
        string $key,
        string $requestHash,
        array $responseBody,
        int $remittanceId,
        Transaction $transaction
    ): void {
        $this->db->createCommand()->insert('{{%idempotency_keys}}', [
            'scope' => $scope,
            'idempotency_key' => $key,
            'request_hash' => $requestHash,
            'response_status' => 201,
            'response_body' => new JsonExpression($responseBody),
            'resource_type' => 'remittance',
            'resource_id' => (string) $remittanceId,
            'expires_at' => (new \DateTimeImmutable('+24 hours'))->format('Y-m-d H:i:s'),
        ])->execute();
    }

    public function findForUser(string $publicId, int $userId): ?array
    {
        $row = $this->db->createCommand(
            'SELECT r.public_id, r.reference, r.direction, r.send_amount, r.send_currency,
                    r.receive_amount, r.receive_currency, r.exchange_rate, r.fee_amount,
                    r.fee_currency, r.total_debit_amount, r.status, r.compliance_status,
                    r.created_at, r.updated_at, r.paid_at, r.completed_at, r.cancelled_at,
                    r.failure_reason_code, r.metadata,
                    b.first_name AS beneficiary_first_name, b.last_name AS beneficiary_last_name,
                    b.phone_e164 AS beneficiary_phone, b.email AS beneficiary_email,
                    b.payout_method_code, b.payout_provider,
                    b.payout_account_last4, b.payout_card_last4,
                    su.email AS sender_email, sp.first_name AS sender_first_name,
                    sp.last_name AS sender_last_name,
                    d.public_id AS deposit_public_id, d.payment_reference,
                    d.expected_amount AS deposit_expected_amount, d.currency_code AS deposit_currency,
                    d.status AS deposit_status, d.expires_at AS deposit_expires_at,
                    d.confirmed_at AS deposit_confirmed_at, d.qr_payload AS deposit_qr_payload,
                    d.qr_kind AS deposit_qr_kind, d.pay_token AS deposit_pay_token, d.paid_at AS deposit_paid_at,
                    d.account_snapshot AS deposit_account_snapshot, d.payment_reference AS deposit_reference_snapshot,
                    d.funding_method_code AS deposit_funding_method_code,
                    d.sender_transfer_reference AS deposit_sender_transfer_reference,
                    d.sender_reported_amount AS deposit_sender_reported_amount,
                    d.sender_reported_transfer_date AS deposit_sender_reported_transfer_date,
                    d.sender_reported_at AS deposit_sender_reported_at,
                    d.transfer_reference AS deposit_transfer_reference,
                    d.reported_amount AS deposit_reported_amount,
                    d.reported_transfer_date AS deposit_reported_transfer_date,
                    d.reported_at AS deposit_reported_at,
                    po.public_id AS payout_public_id, po.status AS payout_status,
                    po.provider_reference AS payout_provider_reference, po.paid_at AS payout_paid_at,
                    po.pickup_code_hash AS payout_pickup_code_hash,
                    po.pickup_code_expires_at AS payout_pickup_code_expires_at,
                    po.delivery_confirmed_at AS payout_delivery_confirmed_at,
                    po.delivery_recipient_name AS payout_delivery_recipient_name,
                    po.delivery_recipient_document_type AS payout_delivery_recipient_document_type,
                    po.delivery_recipient_document_masked AS payout_delivery_recipient_document_masked,
                    po.delivery_receipt_reference AS payout_delivery_receipt_reference,
                    po.delivery_notes AS payout_delivery_notes
             FROM {{%remittances}} r
             INNER JOIN {{%beneficiaries}} b ON b.id = r.beneficiary_id
             INNER JOIN {{%users}} su ON su.id = r.sender_user_id
             LEFT JOIN {{%user_profiles}} sp ON sp.user_id = su.id
             LEFT JOIN {{%deposit_requests}} d ON d.id = (SELECT d2.id FROM {{%deposit_requests}} d2 WHERE d2.remittance_id = r.id ORDER BY d2.id DESC LIMIT 1)
             LEFT JOIN {{%payout_orders}} po ON po.id = (SELECT p2.id FROM {{%payout_orders}} p2 WHERE p2.remittance_id = r.id ORDER BY p2.id DESC LIMIT 1)
             WHERE r.public_id = :public_id AND r.sender_user_id = :user_id
             LIMIT 1',
            [':public_id' => $publicId, ':user_id' => $userId]
        )->queryOne();

        if ($row === false) {
            return null;
        }
        $row['metadata'] = $this->decodeJson($row['metadata'] ?? null);
        $row['payout_method_code'] = $row['metadata']['payout_method_code'] ?? $row['payout_method_code'];
        $row['payout_provider'] = $row['metadata']['payout_provider_snapshot'] ?? $row['payout_provider'];
        $row['payout_account_last4'] = $row['metadata']['payout_account_last4_snapshot'] ?? null;
        $row['payout_card_last4'] = $row['metadata']['payout_card_last4_snapshot'] ?? null;
        $snapshot = $this->decodeJson($row['deposit_account_snapshot'] ?? null);
        $row['payment_qr_payload'] = $row['deposit_qr_payload'] ?? ($row['metadata']['payment_qr_payload'] ?? null);
        $row['payment_instructions'] = array_merge($row['metadata'], $snapshot);
        $row['payment_method_code'] = $snapshot['method_code'] ?? null;
        $row['payment_qr_type'] = $snapshot['qr_type'] ?? null;
        $row['payment_qr_kind'] = $row['deposit_qr_kind'] ?? ($snapshot['qr_kind'] ?? null);
        $row['payment_pay_url'] = $snapshot['pay_url'] ?? null;
        $row['deposit_paid_at'] = $row['deposit_paid_at'] ?? null;
        if (!empty($row['deposit_reference_snapshot'])) {
            $row['payment_instructions']['reference'] = $row['deposit_reference_snapshot'];
        }
        $row['payout_delivery_confirmation_required'] = !empty($row['payout_pickup_code_hash']);
        $row['payout_pickup_code_required'] = $row['payout_delivery_confirmation_required'];
        unset($row['payout_pickup_code_hash']);
        unset($row['deposit_account_snapshot'], $row['deposit_qr_payload'], $row['deposit_reference_snapshot']);
        $row['state_events'] = $this->db->createCommand(
            'SELECT from_status, to_status, reason, created_at
             FROM {{%remittance_state_events}} WHERE remittance_id = (
                 SELECT id FROM {{%remittances}} WHERE public_id = :public_id AND sender_user_id = :user_id LIMIT 1
             ) ORDER BY created_at ASC, id ASC',
            [':public_id' => $publicId, ':user_id' => $userId]
        )->queryAll();
        return $row;
    }

    private function decodeJson(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }
        if (!is_string($value) || $value === '') {
            return [];
        }
        $decoded = json_decode($value, true);
        return is_array($decoded) ? $decoded : [];
    }

    public function listForUser(int $userId): array
    {
        return $this->db->createCommand(
            'SELECT r.public_id, r.reference, r.direction, r.send_amount, r.send_currency,
                    r.receive_amount, r.receive_currency, r.total_debit_amount, r.status, r.compliance_status,
                    r.created_at, r.updated_at,
                    b.payout_method_code,
                    d.public_id AS deposit_public_id,
                    d.status AS deposit_status,
                    d.payment_reference
             FROM {{%remittances}} r
             INNER JOIN {{%beneficiaries}} b ON b.id = r.beneficiary_id
             LEFT JOIN LATERAL (
                 SELECT public_id, status, payment_reference
                 FROM {{%deposit_requests}}
                 WHERE remittance_id = r.id
                 ORDER BY created_at DESC
                 LIMIT 1
             ) d ON TRUE
             WHERE r.sender_user_id = :user_id
             ORDER BY r.created_at DESC',
            [':user_id' => $userId]
        )->queryAll();
    }

    public function beginTransaction(): Transaction
    {
        return $this->db->beginTransaction();
    }
}
