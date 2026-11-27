<?php

declare(strict_types=1);

namespace app\Infrastructure\Accounting;

use app\Domain\Accounting\RemittanceAccountingPolicy;
use app\Domain\Ledger\DoubleEntryValidator;
use RuntimeException;
use Yii;
use yii\db\Connection;
use yii\db\JsonExpression;
use yii\db\Transaction;

/**
 * Persistencia del módulo de contabilidad.
 *
 * Reutiliza el ledger de doble partida existente y añade una tabla de control
 * para saber qué evento de qué remesa generó cada asiento. Todas las escrituras
 * reciben la transacción abierta por el proceso que originó el evento, de modo
 * que contabilidad y negocio se confirman o se revierten juntos.
 */
final class AccountingRepository
{
    public const EVENT_FUNDS_RECEIVED = 'funds_received';
    public const EVENT_PAYOUT_DELIVERED = 'payout_delivered';
    public const EVENT_REVERSAL = 'reversal';

    public function __construct(private readonly Connection $db)
    {
    }

    public function postFundsReceived(int $remittanceId, Transaction $transaction): void
    {
        $this->postEvent($remittanceId, self::EVENT_FUNDS_RECEIVED, $transaction);
    }

    public function postPayoutDelivered(int $remittanceId, Transaction $transaction): void
    {
        $this->postEvent($remittanceId, self::EVENT_PAYOUT_DELIVERED, $transaction);
    }

    /**
     * Revierte todos los asientos todavía vigentes de una remesa.
     * Devuelve cuántos asientos se reversaron.
     */
    public function reverseAll(int $remittanceId, Transaction $transaction, string $reason): int
    {
        $postings = $this->db->createCommand(
            'SELECT id, event_type, ledger_transaction_id FROM {{%accounting_postings}}
             WHERE remittance_id = :id AND status = :status
               AND event_type IN (:funds, :payout)
             ORDER BY id DESC',
            [
                ':id' => $remittanceId,
                ':status' => 'posted',
                ':funds' => self::EVENT_FUNDS_RECEIVED,
                ':payout' => self::EVENT_PAYOUT_DELIVERED,
            ]
        )->queryAll();

        $reversed = 0;
        foreach ($postings as $posting) {
            $entries = $this->entriesForLedgerTransaction((int) $posting['ledger_transaction_id']);
            $reversedEntries = (new RemittanceAccountingPolicy())->reverse($entries);
            $postingId = $this->insertPosting(
                $remittanceId,
                self::EVENT_REVERSAL,
                'ACC-REVERSAL-' . $posting['id'],
                'Reversión contable: ' . $reason,
                $reversedEntries,
                'accounting-reversal:' . $posting['id'],
                ['reverses_posting_id' => (int) $posting['id'], 'reason' => $reason]
            );
            $this->db->createCommand()->update('{{%accounting_postings}}', [
                'status' => 'reversed',
                'reversed_by_posting_id' => $postingId,
            ], ['id' => $posting['id']])->execute();
            $reversed++;
        }

        return $reversed;
    }

    /** @return array{accounts:list<array<string,mixed>>,balances:array<string,string>} */
    public function overview(): array
    {
        $rows = $this->db->createCommand(
            'SELECT a.code, a.name, a.account_type, a.currency_code,
                    COALESCE(SUM(CASE WHEN le.direction = \'debit\' THEN le.amount ELSE -le.amount END), 0::numeric) AS balance
             FROM {{%ledger_accounts}} a
             LEFT JOIN {{%ledger_entries}} le ON le.ledger_account_id = a.id
             WHERE a.code LIKE :prefix AND a.status = :status
             GROUP BY a.id, a.code, a.name, a.account_type, a.currency_code
             ORDER BY a.code',
            [':prefix' => 'accounting-%', ':status' => 'active']
        )->queryAll();

        $balances = [
            'cash_rub' => '0.00',
            'cash_cup' => '0.00',
            'commission_rub' => '0.00',
            'commission_cup' => '0.00',
            'clearing_rub' => '0.00',
            'clearing_cup' => '0.00',
        ];
        $accounts = [];
        foreach ($rows as $row) {
            $code = (string) $row['code'];
            $key = match ($code) {
                'accounting-cash-rub' => 'cash_rub',
                'accounting-cash-cup' => 'cash_cup',
                'accounting-commission-rub' => 'commission_rub',
                'accounting-commission-cup' => 'commission_cup',
                'accounting-clearing-rub' => 'clearing_rub',
                'accounting-clearing-cup' => 'clearing_cup',
                default => null,
            };
            $balance = bcadd((string) $row['balance'], '0.00', 2);
            if ($key !== null) {
                $balances[$key] = $balance;
            }
            $accounts[] = [
                'code' => $code,
                'name' => (string) $row['name'],
                'account_type' => (string) $row['account_type'],
                'currency' => (string) $row['currency_code'],
                'balance' => $balance,
                'role' => $key ?? 'other',
            ];
        }

        return ['accounts' => $accounts, 'balances' => $balances];
    }

    /** @return list<array<string,mixed>> */
    public function movements(
        int $limit = 50,
        int $offset = 0,
        string $eventType = '',
        string $remittancePublicId = '',
        string $from = '',
        string $to = ''
    ): array {
        $where = ['1 = 1'];
        $params = [];
        if (in_array($eventType, [self::EVENT_FUNDS_RECEIVED, self::EVENT_PAYOUT_DELIVERED, self::EVENT_REVERSAL], true)) {
            $where[] = 'p.event_type = :event';
            $params[':event'] = $eventType;
        }
        if ($remittancePublicId !== '') {
            $where[] = 'r.public_id = :remittance';
            $params[':remittance'] = $remittancePublicId;
        }
        if ($from !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) === 1) {
            $where[] = 'p.created_at >= :from';
            $params[':from'] = $from . ' 00:00:00';
        }
        if ($to !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) === 1) {
            $where[] = 'p.created_at < (:to::date + INTERVAL \'1 day\')';
            $params[':to'] = $to;
        }
        $limit = max(1, min($limit, 200));
        $offset = max(0, $offset);
        $params[':limit'] = $limit;
        $params[':offset'] = $offset;

        $rows = $this->db->createCommand(
            'SELECT p.id, p.event_type, p.status, p.reason, p.created_at,
                    lt.reference, lt.description,
                    r.public_id AS remittance_public_id, r.reference AS remittance_reference,
                    r.status AS remittance_status, r.direction,
                    r.send_amount, r.send_currency, r.receive_amount, r.receive_currency,
                    r.exchange_rate, r.fee_amount, r.fee_currency, r.total_debit_amount,
                    rlt.reference AS reverses_reference
             FROM {{%accounting_postings}} p
             INNER JOIN {{%ledger_transactions}} lt ON lt.id = p.ledger_transaction_id
             INNER JOIN {{%remittances}} r ON r.id = p.remittance_id
             LEFT JOIN {{%accounting_postings}} rp ON rp.id = p.reverses_posting_id
             LEFT JOIN {{%ledger_transactions}} rlt ON rlt.id = rp.ledger_transaction_id
             WHERE ' . implode(' AND ', $where) . '
             ORDER BY p.created_at DESC, p.id DESC
             LIMIT :limit OFFSET :offset',
            $params
        )->queryAll();

        $result = [];
        foreach ($rows as $row) {
            $row['entries'] = $this->entriesForPosting((int) $row['id']);
            $result[] = $row;
        }

        return $result;
    }

    /** @return list<array<string,mixed>> */
    public function auditQueue(): array
    {
        $rows = $this->db->createCommand(
            'SELECT r.public_id, r.reference, r.direction, r.status,
                    r.send_amount, r.send_currency, r.receive_amount, r.receive_currency,
                    r.exchange_rate, r.fee_amount, r.fee_currency, r.created_at,
                    f.reason AS flag_reason, f.flagged_at,
                    (SELECT COUNT(*) FROM {{%accounting_audit_notes}} n WHERE n.remittance_id = r.id)::int AS notes_count,
                    (SELECT COALESCE(json_agg(json_build_object(
                                \'id\', n.id, \'note\', n.note,
                                \'author\', u.email, \'created_at\', n.created_at
                            ) ORDER BY n.created_at, n.id), \'[]\'::json)
                     FROM {{%accounting_audit_notes}} n
                     INNER JOIN {{%users}} u ON u.id = n.author_user_id
                     WHERE n.remittance_id = r.id) AS notes
             FROM {{%remittances}} r
             LEFT JOIN {{%accounting_review_flags}} f ON f.remittance_id = r.id
             ORDER BY COALESCE(f.flagged_at, r.created_at) DESC, r.id DESC
             LIMIT 200'
        )->queryAll();

        foreach ($rows as &$row) {
            $notes = json_decode((string) ($row['notes'] ?? '[]'), true);
            $row['notes'] = is_array($notes) ? $notes : [];
        }
        unset($row);

        return $rows;
    }

    public function findRemittanceId(string $publicId): ?int
    {
        $id = $this->db->createCommand(
            'SELECT id FROM {{%remittances}} WHERE public_id = :id LIMIT 1',
            [':id' => $publicId]
        )->queryScalar();

        return $id === false ? null : (int) $id;
    }

    public function addNote(int $remittanceId, int $authorUserId, string $note): int
    {
        $transaction = $this->db->beginTransaction();
        try {
            $this->db->createCommand()->insert('{{%accounting_audit_notes}}', [
                'remittance_id' => $remittanceId,
                'author_user_id' => $authorUserId,
                'note' => $note,
            ])->execute();
            $noteId = (int) $this->db->createCommand(
                "SELECT currval(pg_get_serial_sequence('accounting_audit_notes', 'id'))"
            )->queryScalar();

            $publicId = $this->db->createCommand(
                'SELECT public_id FROM {{%remittances}} WHERE id = :id',
                [':id' => $remittanceId]
            )->queryScalar();
            $this->db->createCommand()->insert('{{%audit_logs}}', [
                'actor_user_id' => $authorUserId,
                'action' => 'accounting.audit_note.added',
                'entity_type' => 'remittance',
                'entity_id' => is_string($publicId) ? $publicId : null,
                'ip_address' => Yii::$app->request->userIP,
                'user_agent' => substr((string) Yii::$app->request->userAgent, 0, 500),
                'after_data' => new JsonExpression(['note' => $note]),
            ])->execute();
            $transaction->commit();

            return $noteId;
        } catch (\Throwable $exception) {
            if ($transaction->getIsActive()) {
                $transaction->rollBack();
            }
            throw $exception;
        }
    }

    public function setReviewFlag(int $remittanceId, int $actorUserId, string $reason): void
    {
        $this->db->createCommand(
            'INSERT INTO {{%accounting_review_flags}} (remittance_id, flagged_by_user_id, reason, flagged_at)
             VALUES (:remittance, :actor, :reason, CURRENT_TIMESTAMP)
             ON CONFLICT (remittance_id) DO UPDATE
             SET flagged_by_user_id = EXCLUDED.flagged_by_user_id,
                 reason = EXCLUDED.reason,
                 flagged_at = CURRENT_TIMESTAMP',
            [':remittance' => $remittanceId, ':actor' => $actorUserId, ':reason' => $reason]
        )->execute();
        $this->logAudit($remittanceId, $actorUserId, 'accounting.audit_flag.added', ['reason' => $reason]);
    }

    public function clearReviewFlag(int $remittanceId, int $actorUserId): void
    {
        $this->db->createCommand()->delete('{{%accounting_review_flags}}', ['remittance_id' => $remittanceId])->execute();
        $this->logAudit($remittanceId, $actorUserId, 'accounting.audit_flag.removed', []);
    }

    private function logAudit(int $remittanceId, int $actorUserId, string $action, array $after): void
    {
        $publicId = $this->db->createCommand(
            'SELECT public_id FROM {{%remittances}} WHERE id = :id',
            [':id' => $remittanceId]
        )->queryScalar();
        $this->db->createCommand()->insert('{{%audit_logs}}', [
            'actor_user_id' => $actorUserId,
            'action' => $action,
            'entity_type' => 'remittance',
            'entity_id' => is_string($publicId) ? $publicId : null,
            'ip_address' => Yii::$app->request->userIP,
            'user_agent' => substr((string) Yii::$app->request->userAgent, 0, 500),
            'after_data' => new JsonExpression($after),
        ])->execute();
    }

    private function postEvent(int $remittanceId, string $event, Transaction $transaction): void
    {
        $existing = $this->db->createCommand(
            'SELECT id FROM {{%accounting_postings}}
             WHERE remittance_id = :id AND event_type = :event AND status = :status
             LIMIT 1',
            [':id' => $remittanceId, ':event' => $event, ':status' => 'posted']
        )->queryScalar();
        if ($existing !== false) {
            return;
        }

        $remittance = $this->loadRemittance($remittanceId);
        $policy = new RemittanceAccountingPolicy();
        $entries = $event === self::EVENT_FUNDS_RECEIVED
            ? $policy->fundsReceived($remittance)
            : $policy->payoutDelivered($remittance);

        $isFunds = $event === self::EVENT_FUNDS_RECEIVED;
        $this->insertPosting(
            $remittanceId,
            $event,
            ($isFunds ? 'ACC-FUNDS-' : 'ACC-PAYOUT-') . $remittanceId,
            $isFunds ? 'Recepción de dinero del remitente' : 'Entrega de dinero al beneficiario',
            $entries,
            'accounting-' . $event . ':' . $remittanceId
        );
    }

    /** @return array<string,mixed> */
    private function loadRemittance(int $remittanceId): array
    {
        $row = $this->db->createCommand(
            'SELECT id, public_id, send_amount, send_currency, receive_amount, receive_currency,
                    exchange_rate, fee_amount, fee_currency, total_debit_amount, metadata
             FROM {{%remittances}} WHERE id = :id LIMIT 1',
            [':id' => $remittanceId]
        )->queryOne();
        if ($row === false) {
            throw new RuntimeException('Remittance not found for accounting posting');
        }

        return $row;
    }

    /**
     * @param list<array{account_code:string,direction:string,amount:string,currency:string}> $entries
     * @param array<string,mixed> $extra
     */
    private function insertPosting(
        int $remittanceId,
        string $eventType,
        string $reference,
        string $description,
        array $entries,
        string $idempotencyPrefix,
        array $extra = []
    ): int {
        $accountIds = $this->accountIds();
        $validatorEntries = [];
        foreach ($entries as $entry) {
            $validatorEntries[] = [
                'direction' => $entry['direction'],
                'amount' => $entry['amount'],
                'currency' => $entry['currency'],
            ];
        }
        (new DoubleEntryValidator())->assertBalanced($validatorEntries);

        $this->db->createCommand()->insert('{{%ledger_transactions}}', [
            'public_id' => $this->uuid(),
            'reference' => $reference,
            'remittance_id' => $remittanceId,
            'status' => 'posted',
            'description' => $description,
            'posted_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
        ])->execute();
        $ledgerTransactionId = (int) $this->db->createCommand(
            "SELECT currval(pg_get_serial_sequence('ledger_transactions', 'id'))"
        )->queryScalar();

        foreach ($entries as $index => $entry) {
            $code = $entry['account_code'];
            if (!isset($accountIds[$code])) {
                throw new RuntimeException("Accounting ledger account is not configured: {$code}");
            }
            $this->db->createCommand()->insert('{{%ledger_entries}}', [
                'ledger_transaction_id' => $ledgerTransactionId,
                'ledger_account_id' => $accountIds[$code],
                'direction' => $entry['direction'],
                'amount' => $entry['amount'],
                'currency_code' => $entry['currency'],
                'idempotency_key' => $idempotencyPrefix . ':' . $index,
            ])->execute();
        }

        $this->db->createCommand()->insert('{{%accounting_postings}}', array_merge([
            'remittance_id' => $remittanceId,
            'event_type' => $eventType,
            'ledger_transaction_id' => $ledgerTransactionId,
            'status' => 'posted',
            'reason' => null,
        ], $extra))->execute();

        return (int) $this->db->createCommand(
            "SELECT currval(pg_get_serial_sequence('accounting_postings', 'id'))"
        )->queryScalar();
    }

    /** @return array<string,int> */
    private function accountIds(): array
    {
        $rows = $this->db->createCommand(
            'SELECT id, code FROM {{%ledger_accounts}} WHERE code LIKE :prefix AND status = :status',
            [':prefix' => 'accounting-%', ':status' => 'active']
        )->queryAll();
        $ids = [];
        foreach ($rows as $row) {
            $ids[(string) $row['code']] = (int) $row['id'];
        }

        return $ids;
    }

    /** @return list<array{account_code:string,direction:string,amount:string,currency:string}> */
    private function entriesForLedgerTransaction(int $ledgerTransactionId): array
    {
        $rows = $this->db->createCommand(
            'SELECT le.direction, le.amount, le.currency_code, la.code AS account_code
             FROM {{%ledger_entries}} le
             INNER JOIN {{%ledger_accounts}} la ON la.id = le.ledger_account_id
             WHERE le.ledger_transaction_id = :id
             ORDER BY le.id',
            [':id' => $ledgerTransactionId]
        )->queryAll();

        return array_map(
            static fn (array $row): array => [
                'account_code' => (string) $row['account_code'],
                'direction' => (string) $row['direction'],
                'amount' => (string) $row['amount'],
                'currency' => (string) $row['currency_code'],
            ],
            $rows
        );
    }

    /** @return list<array{account_code:string,direction:string,amount:string,currency:string}> */
    private function entriesForPosting(int $postingId): array
    {
        $ledgerTransactionId = $this->db->createCommand(
            'SELECT ledger_transaction_id FROM {{%accounting_postings}} WHERE id = :id',
            [':id' => $postingId]
        )->queryScalar();

        return $ledgerTransactionId === false ? [] : $this->entriesForLedgerTransaction((int) $ledgerTransactionId);
    }

    private function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
