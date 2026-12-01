<?php

declare(strict_types=1);

use yii\db\Migration;

/**
 * Flujo de doble verificación (CU→RU, TransferMóvil):
 *  - El remitente reporta los datos de la transferencia (sender_*).
 *  - El gestor/admin confirma y compara contra el reporte del remitente;
 *    solo si coinciden se marca como recibida y la remesa avanza.
 */
final class m261201_000028_add_sender_transfer_reports extends Migration
{
    public function safeUp(): void
    {
        $this->addColumn('{{%deposit_requests}}', 'sender_transfer_reference', $this->string(120)->null());
        $this->addColumn('{{%deposit_requests}}', 'sender_reported_amount', $this->decimal(20, 2)->null());
        $this->addColumn('{{%deposit_requests}}', 'sender_reported_transfer_date', $this->date()->null());
        $this->addColumn('{{%deposit_requests}}', 'sender_reported_by_user_id', $this->bigInteger()->null());
        $this->addColumn('{{%deposit_requests}}', 'sender_reported_at', $this->dateTime()->null());
        $this->addForeignKey(
            'fk_deposit_sender_reported_by',
            '{{%deposit_requests}}',
            'sender_reported_by_user_id',
            '{{%users}}',
            'id',
            'SET NULL',
            'CASCADE'
        );
    }

    public function safeDown(): void
    {
        $this->dropForeignKey('fk_deposit_sender_reported_by', '{{%deposit_requests}}');
        $this->dropColumn('{{%deposit_requests}}', 'sender_reported_at');
        $this->dropColumn('{{%deposit_requests}}', 'sender_reported_by_user_id');
        $this->dropColumn('{{%deposit_requests}}', 'sender_reported_transfer_date');
        $this->dropColumn('{{%deposit_requests}}', 'sender_reported_amount');
        $this->dropColumn('{{%deposit_requests}}', 'sender_transfer_reference');
    }
}
