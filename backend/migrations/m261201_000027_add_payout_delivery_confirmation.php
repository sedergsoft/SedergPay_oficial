<?php

declare(strict_types=1);

use yii\db\Migration;

/**
 * Verificación de recepción de efectivo por el beneficiario.
 *
 * Añade campos de prueba de entrega (PoD) a payout_orders para que el estado
 * "paid" en entregas cash_pickup solo se alcance tras confirmar la recepción
 * con código de retiro y evidencia del receptor.
 */
final class m261201_000027_add_payout_delivery_confirmation extends Migration
{
    public function safeUp(): void
    {
        $this->addColumn('{{%payout_orders}}', 'pickup_code_hash', $this->string(128)->null());
        $this->addColumn('{{%payout_orders}}', 'pickup_code_expires_at', $this->dateTime()->null());
        $this->addColumn('{{%payout_orders}}', 'delivery_confirmed_at', $this->dateTime()->null());
        $this->addColumn('{{%payout_orders}}', 'delivery_confirmed_by_user_id', $this->bigInteger()->null());
        $this->addColumn('{{%payout_orders}}', 'delivery_recipient_name', $this->string(190)->null());
        $this->addColumn('{{%payout_orders}}', 'delivery_recipient_document_type', $this->string(40)->null());
        $this->addColumn('{{%payout_orders}}', 'delivery_recipient_document_masked', $this->string(80)->null());
        $this->addColumn('{{%payout_orders}}', 'delivery_receipt_reference', $this->string(160)->null());
        $this->addColumn('{{%payout_orders}}', 'delivery_notes', $this->text()->null());
        $this->addColumn('{{%payout_orders}}', 'delivery_evidence', $this->json()->null());

        $this->createIndex(
            'ix_payout_delivery_confirmed_by',
            '{{%payout_orders}}',
            'delivery_confirmed_by_user_id'
        );
        $this->addForeignKey(
            'fk_payout_delivery_confirmed_by_user',
            '{{%payout_orders}}',
            'delivery_confirmed_by_user_id',
            '{{%users}}',
            'id',
            'SET NULL',
            'CASCADE'
        );
    }

    public function safeDown(): void
    {
        $this->dropForeignKey('fk_payout_delivery_confirmed_by_user', '{{%payout_orders}}');
        $this->dropIndex('ix_payout_delivery_confirmed_by', '{{%payout_orders}}');

        $this->dropColumn('{{%payout_orders}}', 'delivery_evidence');
        $this->dropColumn('{{%payout_orders}}', 'delivery_notes');
        $this->dropColumn('{{%payout_orders}}', 'delivery_receipt_reference');
        $this->dropColumn('{{%payout_orders}}', 'delivery_recipient_document_masked');
        $this->dropColumn('{{%payout_orders}}', 'delivery_recipient_document_type');
        $this->dropColumn('{{%payout_orders}}', 'delivery_recipient_name');
        $this->dropColumn('{{%payout_orders}}', 'delivery_confirmed_by_user_id');
        $this->dropColumn('{{%payout_orders}}', 'delivery_confirmed_at');
        $this->dropColumn('{{%payout_orders}}', 'pickup_code_expires_at');
        $this->dropColumn('{{%payout_orders}}', 'pickup_code_hash');
    }
}
