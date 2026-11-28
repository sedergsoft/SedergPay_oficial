<?php

declare(strict_types=1);

use yii\db\Migration;

/**
 * Depósitos en las cuentas de la empresa y saldo total.
 *
 * - Añade una cuenta de capital por moneda como contrapartida de los depósitos.
 * - Permite asientos no ligados a una remesa (remittance_id nullable).
 * - Registra cada depósito en accounting_deposits para auditoría e historial.
 */
class m261127_000022_add_accounting_deposits extends Migration
{
    /** @var list<array{0:string,1:string,2:string,3:string}> */
    private const CAPITAL_ACCOUNTS = [
        ['accounting-capital-rub', 'Capital aportado RUB', 'equity', 'RUB'],
        ['accounting-capital-cup', 'Capital aportado CUP', 'equity', 'CUP'],
    ];

    public function safeUp(): void
    {
        foreach (self::CAPITAL_ACCOUNTS as [$code, $name, $type, $currency]) {
            $this->insert('{{%ledger_accounts}}', [
                'public_id' => $this->uuid(),
                'code' => $code,
                'name' => $name,
                'account_type' => $type,
                'currency_code' => $currency,
                'status' => 'active',
            ]);
        }

        // Los depósitos no pertenecen a una remesa.
        $this->execute('ALTER TABLE {{%accounting_postings}} DROP CONSTRAINT fk_accounting_postings_remittance');
        $this->execute('ALTER TABLE {{%accounting_postings}} ALTER COLUMN remittance_id DROP NOT NULL');
        $this->execute(
            'ALTER TABLE {{%accounting_postings}} ADD CONSTRAINT fk_accounting_postings_remittance '
            . 'FOREIGN KEY (remittance_id) REFERENCES {{%remittances}} (id) ON DELETE RESTRICT ON UPDATE CASCADE'
        );
        $this->execute('ALTER TABLE {{%accounting_postings}} DROP CONSTRAINT chk_accounting_postings_event');
        $this->execute(
            "ALTER TABLE {{%accounting_postings}} ADD CONSTRAINT chk_accounting_postings_event "
            . "CHECK (event_type IN ('funds_received', 'payout_delivered', 'reversal', 'deposit'))"
        );

        $this->createTable('{{%accounting_deposits}}', [
            'id' => $this->bigPrimaryKey(),
            'public_id' => $this->char(36)->notNull(),
            'posting_id' => $this->bigInteger()->notNull(),
            'ledger_account_id' => $this->bigInteger()->notNull(),
            'actor_user_id' => $this->bigInteger()->notNull(),
            'amount' => $this->decimal(20, 2)->notNull(),
            'currency_code' => $this->char(3)->notNull(),
            'description' => $this->string(255)->null(),
            'created_at' => $this->dateTime()->notNull()->defaultExpression('CURRENT_TIMESTAMP'),
        ]);
        $this->createIndex('ux_accounting_deposits_public_id', '{{%accounting_deposits}}', 'public_id', true);
        $this->createIndex('ux_accounting_deposits_posting', '{{%accounting_deposits}}', 'posting_id', true);
        $this->createIndex('ix_accounting_deposits_created', '{{%accounting_deposits}}', ['created_at', 'id']);
        $this->addForeignKey(
            'fk_accounting_deposits_posting',
            '{{%accounting_deposits}}',
            'posting_id',
            '{{%accounting_postings}}',
            'id',
            'CASCADE',
            'CASCADE'
        );
        $this->addForeignKey(
            'fk_accounting_deposits_account',
            '{{%accounting_deposits}}',
            'ledger_account_id',
            '{{%ledger_accounts}}',
            'id',
            'RESTRICT',
            'CASCADE'
        );
        $this->addForeignKey(
            'fk_accounting_deposits_actor',
            '{{%accounting_deposits}}',
            'actor_user_id',
            '{{%users}}',
            'id',
            'RESTRICT',
            'CASCADE'
        );
        $this->addForeignKey(
            'fk_accounting_deposits_currency',
            '{{%accounting_deposits}}',
            'currency_code',
            '{{%currencies}}',
            'code',
            'RESTRICT',
            'CASCADE'
        );
        $this->execute(
            'ALTER TABLE {{%accounting_deposits}} ADD CONSTRAINT chk_accounting_deposits_amount CHECK (amount > 0)'
        );
    }

    public function safeDown(): void
    {
        // Se eliminan primero los depósitos para poder restaurar el NOT NULL.
        $ledgerTransactionIds = $this->db->createCommand(
            'SELECT lt.id FROM {{%accounting_postings}} p
             INNER JOIN {{%ledger_transactions}} lt ON lt.id = p.ledger_transaction_id
             WHERE p.event_type = :event',
            [':event' => 'deposit']
        )->queryColumn();
        $this->delete('{{%accounting_deposits}}');
        $this->delete('{{%accounting_postings}}', ['event_type' => 'deposit']);
        if ($ledgerTransactionIds !== []) {
            $this->db->createCommand()->delete('{{%ledger_entries}}', ['ledger_transaction_id' => $ledgerTransactionIds])->execute();
            $this->db->createCommand()->delete('{{%ledger_transactions}}', ['id' => $ledgerTransactionIds])->execute();
        }

        $this->dropTable('{{%accounting_deposits}}');
        $this->execute('ALTER TABLE {{%accounting_postings}} DROP CONSTRAINT fk_accounting_postings_remittance');
        $this->execute('ALTER TABLE {{%accounting_postings}} ALTER COLUMN remittance_id SET NOT NULL');
        $this->execute(
            'ALTER TABLE {{%accounting_postings}} ADD CONSTRAINT fk_accounting_postings_remittance '
            . 'FOREIGN KEY (remittance_id) REFERENCES {{%remittances}} (id) ON DELETE RESTRICT ON UPDATE CASCADE'
        );
        $this->execute('ALTER TABLE {{%accounting_postings}} DROP CONSTRAINT chk_accounting_postings_event');
        $this->execute(
            "ALTER TABLE {{%accounting_postings}} ADD CONSTRAINT chk_accounting_postings_event "
            . "CHECK (event_type IN ('funds_received', 'payout_delivered', 'reversal'))"
        );
        $this->delete('{{%ledger_accounts}}', ['code' => array_column(self::CAPITAL_ACCOUNTS, 0)]);
    }

    private function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
