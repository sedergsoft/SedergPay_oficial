<?php

declare(strict_types=1);

namespace app\Infrastructure\Payout;

use app\Domain\Ledger\DoubleEntryValidator;
use app\Domain\Remittance\RemittanceStateMachine;
use app\Infrastructure\Accounting\AccountingRepository;
use yii\db\Connection;
use yii\db\JsonExpression;
use yii\db\Transaction;

final class PayoutRepository
{
    public function __construct(private readonly Connection $db) {}

    public function findUserId(string $publicId): ?int
    {
        $id = $this->db->createCommand(
            'SELECT id FROM {{%users}} WHERE public_id=:public_id AND deleted_at IS NULL LIMIT 1',
            [':public_id' => $publicId]
        )->queryScalar();
        return $id === false ? null : (int) $id;
    }

    public function findRemittance(string $publicId, int $userId): ?array
    {
        $row = $this->db->createCommand(
            'SELECT r.id,r.public_id,r.status,r.beneficiary_id,r.receive_amount,r.receive_currency,
                    b.payout_method_code
             FROM {{%remittances}} r
             JOIN {{%beneficiaries}} b ON b.id = r.beneficiary_id
             WHERE r.public_id=:public_id AND r.sender_user_id=:user_id LIMIT 1',
            [':public_id' => $publicId, ':user_id' => $userId]
        )->queryOne();
        return $row === false ? null : $row;
    }

    public function findRemittanceByPublicId(string $publicId): ?array
    {
        $row = $this->db->createCommand(
            'SELECT r.id,r.public_id,r.status,r.beneficiary_id,r.receive_amount,r.receive_currency,r.sender_user_id,
                    b.payout_method_code
             FROM {{%remittances}} r
             JOIN {{%beneficiaries}} b ON b.id = r.beneficiary_id
             WHERE r.public_id=:public_id LIMIT 1',
            [':public_id' => $publicId]
        )->queryOne();
        return $row === false ? null : $row;
    }

    public function findIdempotency(string $scope, string $key): ?array
    {
        $row = $this->db->createCommand(
            'SELECT * FROM {{%idempotency_keys}} WHERE scope=:scope AND idempotency_key=:key AND (expires_at IS NULL OR expires_at > CURRENT_TIMESTAMP) LIMIT 1',
            [':scope' => $scope, ':key' => $key]
        )->queryOne();
        return $row === false ? null : $row;
    }

    public function findRemittanceByPayout(string $payoutPublicId, int $userId): ?array
    {
        $row = $this->db->createCommand(
            'SELECT r.id,r.public_id,r.status,r.beneficiary_id,r.receive_amount,r.receive_currency,r.sender_user_id,
                    b.payout_method_code
             FROM {{%payout_orders}} p
             JOIN {{%remittances}} r ON r.id = p.remittance_id
             JOIN {{%beneficiaries}} b ON b.id = r.beneficiary_id
             WHERE p.public_id=:payout_public_id AND r.sender_user_id=:user_id LIMIT 1',
            [':payout_public_id' => $payoutPublicId, ':user_id' => $userId]
        )->queryOne();
        return $row === false ? null : $row;
    }

    public function findRemittanceByPayoutPublicId(string $payoutPublicId): ?array
    {
        $row = $this->db->createCommand(
            'SELECT r.id,r.public_id,r.status,r.beneficiary_id,r.receive_amount,r.receive_currency,r.sender_user_id,
                    b.payout_method_code
             FROM {{%payout_orders}} p
             JOIN {{%remittances}} r ON r.id = p.remittance_id
             JOIN {{%beneficiaries}} b ON b.id = r.beneficiary_id
             WHERE p.public_id=:payout_public_id LIMIT 1',
            [':payout_public_id' => $payoutPublicId]
        )->queryOne();
        return $row === false ? null : $row;
    }

    public function findPayoutForDelivery(string $payoutPublicId, int $userId): ?array
    {
        $row = $this->db->createCommand(
            'SELECT p.id,p.public_id,p.status,p.payment_method_code,p.pickup_code_hash,p.pickup_code_expires_at,
                    p.delivery_confirmed_at,p.remittance_id,
                    r.id AS remittance_id,r.public_id AS remittance_public_id,r.status AS remittance_status,
                    r.beneficiary_id,r.receive_amount,r.receive_currency,r.sender_user_id
             FROM {{%payout_orders}} p
             JOIN {{%remittances}} r ON r.id = p.remittance_id
             WHERE p.public_id=:payout_public_id AND r.sender_user_id=:user_id LIMIT 1',
            [':payout_public_id' => $payoutPublicId, ':user_id' => $userId]
        )->queryOne();
        return $row === false ? null : $row;
    }

    /**
     * @return array{id:int,pickup_code:?string,existing?:bool,public_id?:string}
     */
    public function create(array $remittance, string $publicId, Transaction $transaction): array
    {
        $existing = $this->db->createCommand(
            'SELECT id, public_id, status, pickup_code_hash FROM {{%payout_orders}} WHERE remittance_id=:remittance_id AND status=:status ORDER BY id DESC LIMIT 1 FOR UPDATE',
            [':remittance_id' => $remittance['id'], ':status' => 'pending']
        )->queryOne();
        if ($existing !== false) {
            return [
                'id' => (int) $existing['id'],
                'public_id' => (string) $existing['public_id'],
                'pickup_code' => null,
                'existing' => true,
            ];
        }

        $pickupCode = null;
        $pickupCodeHash = null;
        $pickupCodeExpiresAt = null;
        if (($remittance['payout_method_code'] ?? null) === 'cash_pickup') {
            $pickupCode = $this->generatePickupCode();
            $pickupCodeHash = $this->hashPickupCode($pickupCode, $publicId);
            $pickupCodeExpiresAt = (new \DateTimeImmutable('+72 hours'))->format('Y-m-d H:i:s');
        }

        $this->db->createCommand()->insert('{{%payout_orders}}', [
            'public_id' => $publicId,
            'remittance_id' => $remittance['id'],
            'beneficiary_id' => $remittance['beneficiary_id'],
            'payment_method_code' => $remittance['payout_method_code'],
            'provider' => 'simulator',
            'amount' => $remittance['receive_amount'],
            'currency_code' => $remittance['receive_currency'],
            'status' => 'pending',
            'pickup_code_hash' => $pickupCodeHash,
            'pickup_code_expires_at' => $pickupCodeExpiresAt,
        ])->execute();
        $id = (int) $this->db->createCommand("SELECT currval(pg_get_serial_sequence('payout_orders', 'id'))")->queryScalar();
        return ['id' => $id, 'pickup_code' => $pickupCode];
    }

    public function complete(array $remittance, string $payoutPublicId, Transaction $transaction): void
    {
        $order = $this->db->createCommand(
            'SELECT id,status,payment_method_code,delivery_confirmed_at FROM {{%payout_orders}} WHERE public_id=:public_id AND remittance_id=:remittance_id FOR UPDATE',
            [':public_id' => $payoutPublicId, ':remittance_id' => $remittance['id']]
        )->queryOne();
        if ($order === false) {
            throw new \DomainException('Payout not found');
        }
        if ($order['status'] === 'paid') {
            return;
        }
        if ($order['status'] !== 'pending') {
            throw new \DomainException('Payout is not pending');
        }

        $currentStatus = $this->db->createCommand(
            'SELECT status FROM {{%remittances}} WHERE id=:id FOR UPDATE',
            [':id' => $remittance['id']]
        )->queryScalar();
        if (!is_string($currentStatus)) {
            throw new \DomainException('Remittance not found');
        }

        $this->transition((int) $remittance['id'], $currentStatus, 'funds_confirmed', 'Sandbox funds confirmed before payout');
        $this->transition((int) $remittance['id'], 'funds_confirmed', 'payout_pending', 'Sandbox payout started');

        $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
        $update = [
            'status' => 'paid',
            'provider_reference' => 'sim-payout-' . bin2hex(random_bytes(6)),
            'paid_at' => $now,
        ];
        // For cash pickup, simulated completion records synthetic delivery evidence
        // so the flow remains traceable; real deliveries should use confirm-delivery.
        if (($order['payment_method_code'] ?? null) === 'cash_pickup' && empty($order['delivery_confirmed_at'])) {
            $update['delivery_confirmed_at'] = $now;
            $update['delivery_recipient_name'] = 'Simulated beneficiary';
            $update['delivery_receipt_reference'] = 'SIM-RECEIPT-' . strtoupper(bin2hex(random_bytes(4)));
            $update['delivery_notes'] = 'Simulated cash pickup confirmation (development/sandbox)';
            $update['delivery_evidence'] = new JsonExpression([
                'type' => 'simulated_cash_pickup',
                'confirmed_at' => $now,
                'simulated' => true,
            ]);
        }

        $this->db->createCommand()->update('{{%payout_orders}}', $update, ['id' => $order['id']])->execute();
        $this->db->createCommand()->insert('{{%payout_attempts}}', [
            'payout_order_id' => $order['id'],
            'attempt_no' => 1,
            'provider_request_id' => 'sim-request-' . bin2hex(random_bytes(6)),
            'status' => 'succeeded',
            'request_payload' => new JsonExpression(['simulated' => true]),
            'response_payload' => new JsonExpression(['status' => 'paid']),
            'started_at' => $now,
            'finished_at' => $now,
        ])->execute();
        $this->postLedger($remittance, $order['id']);
        (new AccountingRepository($this->db))->postPayoutDelivered((int) $remittance['id'], $transaction);

        $this->transition((int) $remittance['id'], 'payout_pending', 'paid', 'Simulated payout completed', [
            'paid_at' => $now,
        ]);
        $this->transition((int) $remittance['id'], 'paid', 'reconciliation_pending', 'Simulated payout completed; awaiting reconciliation');
    }

    /**
     * Confirms cash delivery to the beneficiary with proof of delivery.
     *
     * @param array<string,mixed> $evidence
     * @return array<string,mixed>
     */
    public function confirmDelivery(array $remittance, string $payoutPublicId, int $actorUserId, array $evidence, Transaction $transaction): array
    {
        $order = $this->db->createCommand(
            'SELECT id,status,public_id,payment_method_code,pickup_code_hash,pickup_code_expires_at,delivery_confirmed_at,provider_reference
             FROM {{%payout_orders}} WHERE public_id=:public_id AND remittance_id=:remittance_id FOR UPDATE',
            [':public_id' => $payoutPublicId, ':remittance_id' => $remittance['id']]
        )->queryOne();
        if ($order === false) {
            throw new \DomainException('Payout not found');
        }
        if ($order['status'] === 'paid' && !empty($order['delivery_confirmed_at'])) {
            return [
                'public_id' => (string) $order['public_id'],
                'status' => 'reconciliation_pending',
                'delivery_confirmed_at' => $order['delivery_confirmed_at'],
                'already_confirmed' => true,
            ];
        }
        if ($order['status'] !== 'pending') {
            throw new \DomainException('Payout is not pending');
        }

        if (($order['payment_method_code'] ?? null) !== 'cash_pickup') {
            throw new \DomainException('Delivery confirmation is only required for cash pickup payouts');
        }

        $pickupCode = trim((string) ($evidence['pickup_code'] ?? ''));
        if ($pickupCode === '') {
            throw new \DomainException('Pickup code is required');
        }
        $expectedHash = (string) ($order['pickup_code_hash'] ?? '');
        if ($expectedHash === '' || !hash_equals($expectedHash, $this->hashPickupCode($pickupCode, $payoutPublicId))) {
            throw new \DomainException('Invalid pickup code');
        }
        $expiresAt = $order['pickup_code_expires_at'] ?? null;
        if (is_string($expiresAt) && $expiresAt !== '' && new \DateTimeImmutable($expiresAt) <= new \DateTimeImmutable()) {
            throw new \DomainException('Pickup code has expired');
        }

        $recipientName = trim((string) ($evidence['recipient_name'] ?? ''));
        $recipientDocumentType = trim((string) ($evidence['recipient_document_type'] ?? ''));
        $recipientDocumentMasked = trim((string) ($evidence['recipient_document_masked'] ?? ''));
        $receiptReference = trim((string) ($evidence['receipt_reference'] ?? ''));
        $notes = trim((string) ($evidence['notes'] ?? ''));

        if ($recipientName === '') {
            throw new \DomainException('Recipient name is required');
        }
        if ($recipientDocumentType === '' || $recipientDocumentMasked === '') {
            throw new \DomainException('Recipient document information is required');
        }

        $currentStatus = $this->db->createCommand(
            'SELECT status FROM {{%remittances}} WHERE id=:id FOR UPDATE',
            [':id' => $remittance['id']]
        )->queryScalar();
        if (!is_string($currentStatus)) {
            throw new \DomainException('Remittance not found');
        }

        if ($currentStatus === 'approved') {
            $this->transition((int) $remittance['id'], $currentStatus, 'funds_confirmed', 'Funds confirmed before cash delivery', [], $actorUserId);
            $currentStatus = 'funds_confirmed';
        }
        if ($currentStatus === 'funds_confirmed') {
            $this->transition((int) $remittance['id'], $currentStatus, 'payout_pending', 'Cash payout dispatched for pickup', [], $actorUserId);
            $currentStatus = 'payout_pending';
        }
        if ($currentStatus !== 'payout_pending') {
            throw new \DomainException('Remittance is not ready for delivery confirmation');
        }

        $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
        $this->db->createCommand()->update('{{%payout_orders}}', [
            'status' => 'paid',
            'provider_reference' => $order['provider_reference'] ?: ('cash-pickup-' . bin2hex(random_bytes(6))),
            'paid_at' => $now,
            'delivery_confirmed_at' => $now,
            'delivery_confirmed_by_user_id' => $actorUserId,
            'delivery_recipient_name' => mb_substr($recipientName, 0, 190),
            'delivery_recipient_document_type' => mb_substr($recipientDocumentType, 0, 40),
            'delivery_recipient_document_masked' => mb_substr($recipientDocumentMasked, 0, 80),
            'delivery_receipt_reference' => $receiptReference !== '' ? mb_substr($receiptReference, 0, 160) : null,
            'delivery_notes' => $notes !== '' ? $notes : null,
            'delivery_evidence' => new JsonExpression([
                'type' => 'cash_pickup',
                'confirmed_at' => $now,
                'confirmed_by_user_id' => $actorUserId,
                'pickup_code_verified' => true,
                'recipient_name' => mb_substr($recipientName, 0, 190),
                'recipient_document_type' => mb_substr($recipientDocumentType, 0, 40),
                'recipient_document_masked' => mb_substr($recipientDocumentMasked, 0, 80),
                'receipt_reference' => $receiptReference !== '' ? mb_substr($receiptReference, 0, 160) : null,
            ]),
        ], ['id' => $order['id']])->execute();

        $this->db->createCommand()->insert('{{%payout_attempts}}', [
            'payout_order_id' => $order['id'],
            'attempt_no' => $this->nextAttemptNo((int) $order['id']),
            'provider_request_id' => 'cash-delivery-' . bin2hex(random_bytes(6)),
            'status' => 'succeeded',
            'request_payload' => new JsonExpression(['type' => 'cash_pickup_delivery_confirmation']),
            'response_payload' => new JsonExpression(['status' => 'delivered', 'receipt_reference' => $receiptReference]),
            'started_at' => $now,
            'finished_at' => $now,
        ])->execute();

        $this->postLedger($remittance, (int) $order['id']);
        (new AccountingRepository($this->db))->postPayoutDelivered((int) $remittance['id'], $transaction);

        $this->transition((int) $remittance['id'], 'payout_pending', 'paid', 'Cash pickup confirmed with proof of delivery', [
            'paid_at' => $now,
        ], $actorUserId);
        $this->transition((int) $remittance['id'], 'paid', 'reconciliation_pending', 'Cash pickup delivered; awaiting reconciliation', [], $actorUserId);

        return [
            'public_id' => (string) $order['public_id'],
            'status' => 'reconciliation_pending',
            'delivery_confirmed_at' => $now,
            'already_confirmed' => false,
        ];
    }

    private function nextAttemptNo(int $payoutOrderId): int
    {
        $max = $this->db->createCommand(
            'SELECT MAX(attempt_no) FROM {{%payout_attempts}} WHERE payout_order_id=:id',
            [':id' => $payoutOrderId]
        )->queryScalar();
        return ((int) $max) + 1;
    }

    private function transition(int $remittanceId, string $from, string $to, string $reason, array $extra = [], ?int $actorUserId = null): void
    {
        (new RemittanceStateMachine())->assertCanTransition($from, $to);
        $this->db->createCommand()->update('{{%remittances}}', array_merge(['status' => $to], $extra), ['id' => $remittanceId])->execute();
        $this->db->createCommand()->insert('{{%remittance_state_events}}', [
            'remittance_id' => $remittanceId,
            'from_status' => $from,
            'to_status' => $to,
            'actor_user_id' => $actorUserId,
            'reason' => $reason,
        ])->execute();
    }

    private function postLedger(array $remittance, int $payoutOrderId): void
    {
        $currency = $remittance['receive_currency'];
        $suffix = strtolower($currency);
        $accounts = $this->db->createCommand(
            'SELECT id,code FROM {{%ledger_accounts}} WHERE code IN (:funds,:payout)',
            [':funds' => 'ledger-sandbox-funds-' . $suffix, ':payout' => 'ledger-sandbox-payout-' . $suffix]
        )->queryAll();
        $byCode = [];
        foreach ($accounts as $account) {
            $byCode[$account['code']] = (int) $account['id'];
        }
        if (count($byCode) !== 2) {
            throw new \RuntimeException('Sandbox ledger accounts are not configured');
        }
        $amount = (string) $remittance['receive_amount'];
        (new DoubleEntryValidator())->assertBalanced([
            ['direction' => 'debit', 'amount' => $amount, 'currency' => $currency],
            ['direction' => 'credit', 'amount' => $amount, 'currency' => $currency],
        ]);
        $this->db->createCommand()->insert('{{%ledger_transactions}}', [
            'public_id' => $this->uuid(),
            'reference' => 'PAYOUT-' . $payoutOrderId,
            'remittance_id' => $remittance['id'],
            'status' => 'posted',
            'description' => 'Simulated payout',
            'posted_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
        ])->execute();
        $transactionId = (int) $this->db->createCommand("SELECT currval(pg_get_serial_sequence('ledger_transactions', 'id'))")->queryScalar();
        foreach ([
            ['ledger-sandbox-funds-' . $suffix, 'debit'],
            ['ledger-sandbox-payout-' . $suffix, 'credit'],
        ] as [$code, $direction]) {
            $this->db->createCommand()->insert('{{%ledger_entries}}', [
                'ledger_transaction_id' => $transactionId,
                'ledger_account_id' => $byCode[$code],
                'direction' => $direction,
                'amount' => $amount,
                'currency_code' => $currency,
                'idempotency_key' => 'payout:' . $payoutOrderId . ':' . $direction,
            ])->execute();
        }
    }

    public function saveIdempotency(string $scope, string $key, string $hash, array $response, Transaction $transaction): void
    {
        $this->db->createCommand()->insert('{{%idempotency_keys}}', [
            'scope' => $scope, 'idempotency_key' => $key, 'request_hash' => $hash,
            'response_status' => 201, 'response_body' => new JsonExpression($response),
            'resource_type' => 'payout_order', 'resource_id' => $response['public_id'],
            'expires_at' => (new \DateTimeImmutable('+24 hours'))->format('Y-m-d H:i:s'),
        ])->execute();
    }

    public function beginTransaction(): Transaction { return $this->db->beginTransaction(); }

    private function generatePickupCode(): string
    {
        return str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT);
    }

    private function hashPickupCode(string $code, string $payoutPublicId): string
    {
        $secret = (string) (getenv('SEDERG_PICKUP_CODE_KEY') ?: getenv('SEDERG_COOKIE_KEY') ?: 'local-development-only');
        return hash_hmac('sha256', $payoutPublicId . ':' . $code, $secret);
    }

    private function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
