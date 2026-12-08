<?php

declare(strict_types=1);

namespace app\Infrastructure\Remittance;

use app\Domain\Remittance\RemittanceStateMachine;
use yii\db\Connection;
use yii\db\JsonExpression;
use yii\db\Transaction;

/**
 * Persistencia de la revisión de liquidez de una remesa.
 *
 * Cuando al crear una remesa el saldo de la empresa en el país de destino no
 * cubre el importe a pagar, la remesa queda en `liquidity_review` y los
 * administradores deciden si se aprueba (vuelve a `awaiting_payment`) o se
 * rechaza.
 */
final class LiquidityRepository
{
    public function __construct(private readonly Connection $db)
    {
    }

    public function findRemittanceByPublicId(string $publicId): ?array
    {
        $row = $this->db->createCommand(
            'SELECT r.id, r.public_id, r.status, r.reference, r.direction,
                    r.send_amount, r.send_currency, r.receive_amount, r.receive_currency,
                    r.total_debit_amount, r.fee_amount, r.fee_currency, r.created_at,
                    r.metadata, r.sender_user_id,
                    u.email AS sender_email,
                    b.first_name AS beneficiary_first_name, b.last_name AS beneficiary_last_name
             FROM {{%remittances}} r
             INNER JOIN {{%users}} u ON u.id = r.sender_user_id
             INNER JOIN {{%beneficiaries}} b ON b.id = r.beneficiary_id
             WHERE r.public_id = :public_id
             LIMIT 1',
            [':public_id' => $publicId]
        )->queryOne();

        return $row === false ? null : $row;
    }

    /**
     * Remesas bloqueadas por falta de liquidez en el país de destino.
     *
     * @return list<array<string,mixed>>
     */
    public function listQueue(int $limit = 100): array
    {
        $rows = $this->db->createCommand(
            'SELECT r.public_id, r.reference, r.direction, r.send_amount, r.send_currency,
                    r.receive_amount, r.receive_currency, r.total_debit_amount,
                    r.fee_amount, r.fee_currency, r.status, r.created_at,
                    u.email AS sender_email,
                    b.first_name AS beneficiary_first_name, b.last_name AS beneficiary_last_name,
                    b.payout_method_code,
                    COALESCE((
                        SELECT SUM(CASE WHEN le.direction = \'debit\' THEN le.amount ELSE -le.amount END)
                        FROM {{%ledger_accounts}} la
                        INNER JOIN {{%ledger_entries}} le ON le.ledger_account_id = la.id
                        WHERE la.code = \'accounting-cash-\' || lower(r.receive_currency)
                          AND la.status = \'active\'
                    ), 0::numeric) AS available_balance
             FROM {{%remittances}} r
             INNER JOIN {{%users}} u ON u.id = r.sender_user_id
             INNER JOIN {{%beneficiaries}} b ON b.id = r.beneficiary_id
             WHERE r.status = :status
             ORDER BY r.created_at ASC
             LIMIT :limit',
            [':status' => 'liquidity_review', ':limit' => $limit]
        )->queryAll();

        foreach ($rows as &$row) {
            $available = bcadd((string) ($row['available_balance'] ?? '0'), '0.00', 2);
            $required = bcadd((string) $row['receive_amount'], '0.00', 2);
            $shortfall = bcsub($required, $available, 2);
            $row['available_balance'] = $available;
            $row['required_balance'] = $required;
            $row['shortfall'] = bccomp($shortfall, '0', 2) > 0 ? $shortfall : '0.00';
        }
        unset($row);

        return $rows;
    }

    public function findIdempotency(string $scope, string $key): ?array
    {
        $row = $this->db->createCommand(
            'SELECT * FROM {{%idempotency_keys}} WHERE scope = :scope AND idempotency_key = :key AND (expires_at IS NULL OR expires_at > CURRENT_TIMESTAMP) LIMIT 1',
            [':scope' => $scope, ':key' => $key]
        )->queryOne();

        return $row === false ? null : $row;
    }

    public function saveDecision(
        array $remittance,
        int $actorUserId,
        string $decision,
        string $reason,
        Transaction $transaction
    ): string {
        $current = $this->db->createCommand(
            'SELECT status, metadata FROM {{%remittances}} WHERE id = :id FOR UPDATE',
            [':id' => $remittance['id']]
        )->queryOne();
        if ($current === false) {
            throw new \DomainException('Remittance not found');
        }
        $currentStatus = (string) $current['status'];
        if ($currentStatus !== 'liquidity_review') {
            throw new \DomainException('La remesa no está pendiente de revisión de liquidez');
        }

        $newStatus = $decision === 'approved' ? 'awaiting_payment' : 'rejected';
        (new RemittanceStateMachine())->assertCanTransition($currentStatus, $newStatus);

        $metadata = $this->decodeMetadata($current['metadata'] ?? null);
        $metadata['liquidity_status'] = $decision;
        $metadata['liquidity_decision_reason'] = $reason;
        $metadata['liquidity_decided_at'] = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
        $metadata['liquidity_decided_by_user_id'] = $actorUserId;

        $values = [
            'status' => $newStatus,
            'metadata' => new JsonExpression($metadata),
            'updated_at' => new \yii\db\Expression('CURRENT_TIMESTAMP'),
        ];
        if ($decision === 'rejected') {
            $values['failure_reason_code'] = 'insufficient_liquidity';
        }
        $this->db->createCommand()->update('{{%remittances}}', $values, ['id' => $remittance['id']])->execute();

        $this->db->createCommand()->insert('{{%remittance_state_events}}', [
            'remittance_id' => $remittance['id'],
            'from_status' => $currentStatus,
            'to_status' => $newStatus,
            'actor_user_id' => $actorUserId,
            'reason' => $reason,
        ])->execute();

        return $newStatus;
    }

    public function saveIdempotency(
        string $scope,
        string $key,
        string $requestHash,
        array $responseBody,
        Transaction $transaction
    ): void {
        $this->db->createCommand()->insert('{{%idempotency_keys}}', [
            'scope' => $scope,
            'idempotency_key' => $key,
            'request_hash' => $requestHash,
            'response_status' => 200,
            'response_body' => new JsonExpression($responseBody),
            'resource_type' => 'liquidity_review',
            'resource_id' => $responseBody['remittance_public_id'],
            'expires_at' => (new \DateTimeImmutable('+24 hours'))->format('Y-m-d H:i:s'),
        ])->execute();
    }

    /** @return array<string,mixed> */
    private function decodeMetadata(mixed $value): array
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
}
