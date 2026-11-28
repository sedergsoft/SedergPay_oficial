<?php

declare(strict_types=1);

use yii\db\Migration;

/**
 * Módulo de contabilidad: cuentas RUB/CUP, cuenta de comisiones y auditoría.
 *
 * Los asientos se registran en el ledger existente (ledger_transactions /
 * ledger_entries). Esta migración añade las cuentas dedicadas del módulo y
 * una tabla de control que permite saber qué asiento corresponde a cada
 * evento de una remesa y revertirlo por completo si se cancela.
 */
class m261127_000021_create_accounting_module extends Migration
{
    /** @var list<array{0:string,1:string,2:string,3:string}> */
    private const ACCOUNTS = [
        ['accounting-cash-rub', 'Cuenta RUB de la plataforma', 'asset', 'RUB'],
        ['accounting-cash-cup', 'Cuenta CUP de la plataforma', 'asset', 'CUP'],
        ['accounting-commission-rub', 'Comisiones RUB', 'asset', 'RUB'],
        ['accounting-commission-cup', 'Comisiones CUP', 'asset', 'CUP'],
        ['accounting-clearing-rub', 'Liquidación/conversión RUB', 'liability', 'RUB'],
        ['accounting-clearing-cup', 'Liquidación/conversión CUP', 'liability', 'CUP'],
    ];

    public function safeUp(): void
    {
        foreach (self::ACCOUNTS as [$code, $name, $type, $currency]) {
            $this->insert('{{%ledger_accounts}}', [
                'public_id' => $this->uuid(),
                'code' => $code,
                'name' => $name,
                'account_type' => $type,
                'currency_code' => $currency,
                'status' => 'active',
            ]);
        }

        $this->createTable('{{%accounting_postings}}', [
            'id' => $this->bigPrimaryKey(),
            'remittance_id' => $this->bigInteger()->notNull(),
            'event_type' => $this->string(24)->notNull(),
            'ledger_transaction_id' => $this->bigInteger()->notNull(),
            'status' => $this->string(16)->notNull()->defaultValue('posted'),
            'reverses_posting_id' => $this->bigInteger()->null(),
            'reversed_by_posting_id' => $this->bigInteger()->null(),
            'reason' => $this->string(255)->null(),
            'created_at' => $this->dateTime()->notNull()->defaultExpression('CURRENT_TIMESTAMP'),
        ]);
        $this->createIndex(
            'ix_accounting_postings_remittance_event',
            '{{%accounting_postings}}',
            ['remittance_id', 'event_type', 'status']
        );
        $this->createIndex('ix_accounting_postings_status', '{{%accounting_postings}}', ['status', 'created_at']);
        $this->createIndex('ux_accounting_postings_ledger_transaction', '{{%accounting_postings}}', 'ledger_transaction_id', true);
        $this->addForeignKey(
            'fk_accounting_postings_remittance',
            '{{%accounting_postings}}',
            'remittance_id',
            '{{%remittances}}',
            'id',
            'RESTRICT',
            'CASCADE'
        );
        $this->addForeignKey(
            'fk_accounting_postings_ledger_transaction',
            '{{%accounting_postings}}',
            'ledger_transaction_id',
            '{{%ledger_transactions}}',
            'id',
            'RESTRICT',
            'CASCADE'
        );
        $this->addForeignKey(
            'fk_accounting_postings_reverses',
            '{{%accounting_postings}}',
            'reverses_posting_id',
            '{{%accounting_postings}}',
            'id',
            'SET NULL',
            'CASCADE'
        );
        $this->addForeignKey(
            'fk_accounting_postings_reversed_by',
            '{{%accounting_postings}}',
            'reversed_by_posting_id',
            '{{%accounting_postings}}',
            'id',
            'SET NULL',
            'CASCADE'
        );
        $this->execute(
            "ALTER TABLE {{%accounting_postings}} ADD CONSTRAINT chk_accounting_postings_event "
            . "CHECK (event_type IN ('funds_received', 'payout_delivered', 'reversal'))"
        );
        $this->execute(
            "ALTER TABLE {{%accounting_postings}} ADD CONSTRAINT chk_accounting_postings_status "
            . "CHECK (status IN ('posted', 'reversed'))"
        );

        // Marcas de revisión de los gestores de remesas (auditoría activa).
        $this->createTable('{{%accounting_review_flags}}', [
            'id' => $this->bigPrimaryKey(),
            'remittance_id' => $this->bigInteger()->notNull(),
            'flagged_by_user_id' => $this->bigInteger()->notNull(),
            'reason' => $this->string(255)->notNull(),
            'flagged_at' => $this->dateTime()->notNull()->defaultExpression('CURRENT_TIMESTAMP'),
        ]);
        $this->createIndex('ux_accounting_review_flags_remittance', '{{%accounting_review_flags}}', 'remittance_id', true);
        $this->addForeignKey(
            'fk_accounting_review_flags_remittance',
            '{{%accounting_review_flags}}',
            'remittance_id',
            '{{%remittances}}',
            'id',
            'CASCADE',
            'CASCADE'
        );
        $this->addForeignKey(
            'fk_accounting_review_flags_actor',
            '{{%accounting_review_flags}}',
            'flagged_by_user_id',
            '{{%users}}',
            'id',
            'RESTRICT',
            'CASCADE'
        );

        $this->createTable('{{%accounting_audit_notes}}', [
            'id' => $this->bigPrimaryKey(),
            'remittance_id' => $this->bigInteger()->notNull(),
            'author_user_id' => $this->bigInteger()->notNull(),
            'note' => $this->text()->notNull(),
            'created_at' => $this->dateTime()->notNull()->defaultExpression('CURRENT_TIMESTAMP'),
        ]);
        $this->createIndex(
            'ix_accounting_audit_notes_remittance',
            '{{%accounting_audit_notes}}',
            ['remittance_id', 'created_at']
        );
        $this->addForeignKey(
            'fk_accounting_audit_notes_remittance',
            '{{%accounting_audit_notes}}',
            'remittance_id',
            '{{%remittances}}',
            'id',
            'CASCADE',
            'CASCADE'
        );
        $this->addForeignKey(
            'fk_accounting_audit_notes_author',
            '{{%accounting_audit_notes}}',
            'author_user_id',
            '{{%users}}',
            'id',
            'RESTRICT',
            'CASCADE'
        );
    }

    public function safeDown(): void
    {
        $this->dropTable('{{%accounting_audit_notes}}');
        $this->dropTable('{{%accounting_review_flags}}');
        $this->dropTable('{{%accounting_postings}}');
        $this->delete('{{%ledger_accounts}}', ['code' => array_column(self::ACCOUNTS, 0)]);
    }

    private function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
