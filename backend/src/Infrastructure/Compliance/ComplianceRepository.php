<?php

declare(strict_types=1);

namespace app\Infrastructure\Compliance;

use app\Domain\Remittance\RemittanceStateMachine;
use app\Infrastructure\Accounting\AccountingRepository;
use yii\db\Connection;
use yii\db\JsonExpression;
use yii\db\Transaction;

final class ComplianceRepository
{
    public function __construct(private readonly Connection $db)
    {
    }

    public function findUserId(string $publicId): ?int
    {
        $id = $this->db->createCommand(
            'SELECT id FROM {{%users}} WHERE public_id = :public_id AND deleted_at IS NULL LIMIT 1',
            [':public_id' => $publicId]
        )->queryScalar();

        return $id === false ? null : (int) $id;
    }

    public function findRemittance(string $publicId, int $userId): ?array
    {
        $row = $this->db->createCommand(
            'SELECT id, status, compliance_status, sender_user_id
             FROM {{%remittances}}
             WHERE public_id = :public_id AND sender_user_id = :user_id
             LIMIT 1',
            [':public_id' => $publicId, ':user_id' => $userId]
        )->queryOne();

        return $row === false ? null : $row;
    }

    public function findRemittanceByPublicId(string $publicId): ?array
    {
        $row = $this->db->createCommand(
            'SELECT r.id, r.public_id, r.status, r.compliance_status, r.reference, r.direction,
                    r.send_amount, r.send_currency, r.receive_amount, r.receive_currency,
                    r.total_debit_amount, r.fee_amount, r.fee_currency, r.created_at,
                    r.sender_user_id,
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
     * @return array<int, array<string, mixed>>
     */
    public function listComplianceQueue(int $limit = 100): array
    {
        return $this->db->createCommand(
            'SELECT r.public_id, r.reference, r.direction, r.send_amount, r.send_currency,
                    r.receive_amount, r.receive_currency, r.total_debit_amount,
                    r.fee_amount, r.fee_currency, r.status, r.compliance_status, r.created_at,
                    u.email AS sender_email,
                    b.first_name AS beneficiary_first_name, b.last_name AS beneficiary_last_name,
                    b.payout_method_code
             FROM {{%remittances}} r
             INNER JOIN {{%users}} u ON u.id = r.sender_user_id
             INNER JOIN {{%beneficiaries}} b ON b.id = r.beneficiary_id
             WHERE r.status = :status
             ORDER BY r.created_at ASC
             LIMIT :limit',
            [':status' => 'compliance_review', ':limit' => $limit]
        )->queryAll();
    }

    public function listPendingDeliveries(int $limit = 100): array
    {
        return $this->db->createCommand(
            'SELECT r.public_id, r.reference, r.direction, r.send_amount, r.send_currency,
                    r.receive_amount, r.receive_currency, r.total_debit_amount,
                    r.fee_amount, r.fee_currency, r.status, r.compliance_status, r.created_at,
                    u.email AS sender_email,
                    b.first_name AS beneficiary_first_name, b.last_name AS beneficiary_last_name,
                    b.payout_method_code,
                    po.public_id AS payout_public_id,
                    po.status AS payout_status,
                    po.delivery_confirmed_at AS payout_delivery_confirmed_at
             FROM {{%remittances}} r
             INNER JOIN {{%users}} u ON u.id = r.sender_user_id
             INNER JOIN {{%beneficiaries}} b ON b.id = r.beneficiary_id
             LEFT JOIN LATERAL (
                 SELECT public_id, status, delivery_confirmed_at
                 FROM {{%payout_orders}}
                 WHERE remittance_id = r.id
                 ORDER BY created_at DESC
                 LIMIT 1
             ) po ON TRUE
             WHERE r.status = :status
             ORDER BY r.created_at ASC
             LIMIT :limit',
            [':status' => 'approved', ':limit' => $limit]
        )->queryAll();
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
    ): void {
        $currentStatus = $this->db->createCommand(
            'SELECT status FROM {{%remittances}} WHERE id = :id FOR UPDATE',
            [':id' => $remittance['id']]
        )->queryScalar();
        if (!is_string($currentStatus)) {
            throw new \DomainException('Remittance not found');
        }

        $newStatus = $decision === 'approved' ? 'approved' : 'rejected';
        (new RemittanceStateMachine())->assertCanTransition($currentStatus, $newStatus);

        $this->db->createCommand()->insert('{{%compliance_checks}}', [
            'remittance_id' => $remittance['id'],
            'check_type' => 'manual_sandbox_review',
            'provider' => 'simulator',
            'status' => $decision,
            'risk_level' => $decision === 'approved' ? 'low' : 'high',
            'external_reference' => 'sim-review-' . bin2hex(random_bytes(6)),
            'result_summary' => $reason,
            'checked_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
        ])->execute();

        $this->db->createCommand()->update('{{%remittances}}', [
            'status' => $newStatus,
            'compliance_status' => $decision,
        ], ['id' => $remittance['id']])->execute();

        $this->db->createCommand()->insert('{{%remittance_state_events}}', [
            'remittance_id' => $remittance['id'],
            'from_status' => $currentStatus,
            'to_status' => $newStatus,
            'actor_user_id' => $actorUserId,
            'reason' => $reason,
        ])->execute();

        if ($decision === 'rejected') {
            (new AccountingRepository($this->db))->reverseAll(
                (int) $remittance['id'],
                $transaction,
                'Rechazo en revisión de cumplimiento: ' . $reason
            );
        }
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
            'resource_type' => 'compliance_review',
            'resource_id' => $responseBody['remittance_public_id'],
            'expires_at' => (new \DateTimeImmutable('+24 hours'))->format('Y-m-d H:i:s'),
        ])->execute();
    }

    public function beginTransaction(): Transaction
    {
        return $this->db->beginTransaction();
    }
}
