<?php

declare(strict_types=1);

namespace app\Infrastructure\Accounting;

use app\Domain\Accounting\DepositPolicy;
use app\Domain\Accounting\RemittanceAccountingPolicy;
use app\Domain\Ledger\DoubleEntryValidator;
use app\Infrastructure\Security\AuditLog;
use RuntimeException;
use Yii;
use yii\db\Connection;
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
    public const EVENT_DEPOSIT = 'deposit';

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
     * Ingresa dinero desde fuera de la plataforma en una cuenta de la empresa.
     *
     * @return array<string,mixed>
     */
    public function deposit(string $accountCode, string $amount, string $description, int $actorUserId): array
    {
        $entries = (new DepositPolicy())->entries($accountCode, $amount);
        $normalized = $entries[0]['amount'];
        $currency = $entries[0]['currency'];
        $account = $this->db->createCommand(
            'SELECT id, code, name, currency_code FROM {{%ledger_accounts}}
             WHERE code = :code AND status = :status LIMIT 1',
            [':code' => $accountCode, ':status' => 'active']
        )->queryOne();
        if ($account === false || (string) $account['currency_code'] !== $currency) {
            throw new RuntimeException('La cuenta de destino del depósito no está disponible');
        }

        $publicId = $this->uuid();
        $transaction = $this->db->beginTransaction();
        try {
            $postingId = $this->insertPosting(
                null,
                self::EVENT_DEPOSIT,
                'ACC-DEPOSIT-' . $publicId,
                $description !== '' ? 'Depósito en cuenta de la empresa: ' . $description : 'Depósito en cuenta de la empresa',
                $entries,
                'accounting-deposit:' . $publicId,
                ['reason' => $description !== '' ? $description : null]
            );
            $this->db->createCommand()->insert('{{%accounting_deposits}}', [
                'public_id' => $publicId,
                'posting_id' => $postingId,
                'ledger_account_id' => (int) $account['id'],
                'actor_user_id' => $actorUserId,
                'amount' => $normalized,
                'currency_code' => $currency,
                'description' => $description !== '' ? $description : null,
            ])->execute();
            (new AuditLog($this->db))->insert(
                action: 'accounting.deposit.created',
                entityType: 'account',
                actorUserId: $actorUserId,
                entityId: $accountCode,
                ipAddress: Yii::$app->request->userIP,
                userAgent: substr((string) Yii::$app->request->userAgent, 0, 500),
                afterData: [
                    'public_id' => $publicId,
                    'amount' => $normalized,
                    'currency' => $currency,
                    'description' => $description !== '' ? $description : null,
                ],
            );

            $ledgerTransactionId = (int) $this->db->createCommand(
                'SELECT ledger_transaction_id FROM {{%accounting_postings}} WHERE id = :id',
                [':id' => $postingId]
            )->queryScalar();
            $balance = $this->balanceForAccount((int) $account['id']);
            $transaction->commit();

            return [
                'public_id' => $publicId,
                'account_code' => $accountCode,
                'account_name' => (string) $account['name'],
                'amount' => $normalized,
                'currency' => $currency,
                'description' => $description !== '' ? $description : null,
                'balance_after' => $balance,
                'created_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
                'ledger_transaction_id' => $ledgerTransactionId,
            ];
        } catch (\Throwable $exception) {
            if ($transaction->getIsActive()) {
                $transaction->rollBack();
            }
            throw $exception;
        }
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

    /**
     * Saldo disponible de la cuenta de efectivo de la empresa en una moneda.
     * Es el saldo que se usa para comprobar si hay liquidez en el país de
     * destino antes de aceptar una remesa.
     */
    public function cashBalance(string $currencyCode): string
    {
        $currency = strtoupper(trim($currencyCode));
        if (preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            return '0.00';
        }

        $row = $this->db->createCommand(
            'SELECT COALESCE(SUM(CASE WHEN le.direction = \'debit\' THEN le.amount ELSE -le.amount END), 0::numeric) AS balance
             FROM {{%ledger_accounts}} a
             LEFT JOIN {{%ledger_entries}} le ON le.ledger_account_id = a.id
             WHERE a.code = :code AND a.status = :status',
            [':code' => 'accounting-cash-' . strtolower($currency), ':status' => 'active']
        )->queryOne();

        return bcadd((string) ($row['balance'] ?? '0'), '0.00', 2);
    }

    /** @return array{accounts:list<array<string,mixed>>,balances:array<string,string>,totals:array<string,array<string,string>>,consolidated:array<string,string|null>,deposits:list<array<string,mixed>>} */
    public function overview(): array
    {
        $rows = $this->db->createCommand(
            'SELECT a.code, a.name, a.account_type, a.currency_code,
                    COALESCE(SUM(CASE WHEN le.direction = \'debit\' THEN le.amount ELSE -le.amount END), 0::numeric) AS balance
             FROM {{%ledger_accounts}} a
             LEFT JOIN {{%ledger_entries}} le ON le.ledger_account_id = a.id
             WHERE a.code LIKE :prefix AND a.status = :status AND a.code NOT LIKE :exclude
             GROUP BY a.id, a.code, a.name, a.account_type, a.currency_code
             ORDER BY a.code',
            [':prefix' => 'accounting-%', ':status' => 'active', ':exclude' => 'accounting-capital-%']
        )->queryAll();

        $balances = [
            'cash_rub' => '0.00',
            'cash_cup' => '0.00',
            'commission_rub' => '0.00',
            'commission_cup' => '0.00',
            'clearing_rub' => '0.00',
            'clearing_cup' => '0.00',
        ];
        $totals = [
            'RUB' => ['cash' => '0.00', 'commission' => '0.00', 'clearing' => '0.00', 'total' => '0.00'],
            'CUP' => ['cash' => '0.00', 'commission' => '0.00', 'clearing' => '0.00', 'total' => '0.00'],
        ];
        $accounts = [];
        foreach ($rows as $row) {
            $code = (string) $row['code'];
            $currency = (string) $row['currency_code'];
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
            $bucket = match (true) {
                str_starts_with($code, 'accounting-cash-') => 'cash',
                str_starts_with($code, 'accounting-commission-') => 'commission',
                str_starts_with($code, 'accounting-clearing-') => 'clearing',
                default => null,
            };
            if ($bucket !== null && isset($totals[$currency])) {
                $totals[$currency][$bucket] = bcadd($totals[$currency][$bucket], $balance, 2);
            }
            $accounts[] = [
                'code' => $code,
                'name' => (string) $row['name'],
                'account_type' => (string) $row['account_type'],
                'currency' => $currency,
                'balance' => $balance,
                'role' => $key ?? 'other',
            ];
        }
        foreach ($totals as $currency => $parts) {
            $totals[$currency]['total'] = bcadd($parts['cash'], $parts['commission'], 2);
        }

        $rate = $this->db->createCommand(
            'SELECT rate FROM {{%exchange_rates}}
             WHERE base_currency = :base AND quote_currency = :quote AND valid_until IS NULL
             ORDER BY valid_from DESC, id DESC LIMIT 1',
            [':base' => 'CUP', ':quote' => 'RUB']
        )->queryScalar();
        $consolidated = [
            'currency' => 'RUB',
            'rate_cup_rub' => $rate === false ? null : (string) $rate,
            'total_rub' => $rate === false ? null : bcadd(
                $totals['RUB']['total'],
                bcmul($totals['CUP']['total'], (string) $rate, 2),
                2
            ),
        ];

        $deposits = $this->db->createCommand(
            'SELECT d.public_id, d.amount, d.currency_code, d.description, d.created_at,
                    la.code AS account_code, la.name AS account_name, u.email AS actor_email
             FROM {{%accounting_deposits}} d
             INNER JOIN {{%ledger_accounts}} la ON la.id = d.ledger_account_id
             INNER JOIN {{%users}} u ON u.id = d.actor_user_id
             ORDER BY d.created_at DESC, d.id DESC
             LIMIT 20'
        )->queryAll();

        return [
            'accounts' => $accounts,
            'balances' => $balances,
            'totals' => $totals,
            'consolidated' => $consolidated,
            'deposits' => $deposits,
        ];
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
        if (in_array($eventType, [
            self::EVENT_FUNDS_RECEIVED,
            self::EVENT_PAYOUT_DELIVERED,
            self::EVENT_REVERSAL,
            self::EVENT_DEPOSIT,
        ], true)) {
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
                    d.amount AS deposit_amount, d.currency_code AS deposit_currency,
                    da.code AS deposit_account_code,
                    rlt.reference AS reverses_reference
             FROM {{%accounting_postings}} p
             INNER JOIN {{%ledger_transactions}} lt ON lt.id = p.ledger_transaction_id
             LEFT JOIN {{%remittances}} r ON r.id = p.remittance_id
             LEFT JOIN {{%accounting_deposits}} d ON d.posting_id = p.id
             LEFT JOIN {{%ledger_accounts}} da ON da.id = d.ledger_account_id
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
            (new AuditLog($this->db))->insert(
                action: 'accounting.audit_note.added',
                entityType: 'remittance',
                actorUserId: $authorUserId,
                entityId: is_string($publicId) ? $publicId : null,
                ipAddress: Yii::$app->request->userIP,
                userAgent: substr((string) Yii::$app->request->userAgent, 0, 500),
                afterData: ['note' => $note],
            );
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
        (new AuditLog($this->db))->insert(
            action: $action,
            entityType: 'remittance',
            actorUserId: $actorUserId,
            entityId: is_string($publicId) ? $publicId : null,
            ipAddress: Yii::$app->request->userIP,
            userAgent: substr((string) Yii::$app->request->userAgent, 0, 500),
            afterData: $after,
        );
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
        ?int $remittanceId,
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

    private function balanceForAccount(int $accountId): string
    {
        $value = $this->db->createCommand(
            'SELECT COALESCE(SUM(CASE WHEN direction = \'debit\' THEN amount ELSE -amount END), 0::numeric)
             FROM {{%ledger_entries}} WHERE ledger_account_id = :id',
            [':id' => $accountId]
        )->queryScalar();

        return bcadd((string) $value, '0.00', 2);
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
