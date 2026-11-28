<?php

declare(strict_types=1);

use yii\db\Migration;

/**
 * Fondeo Cuba → Rusia por TransferMóvil/ETECSA.
 *
 * - Guarda el reporte del gestor (número de transferencia, importe y fecha).
 * - Configura el método `cu_bank_transfer` para generar el QR TransferMóvil:
 *   la cuenta CUP y el teléfono de confirmación los introduce el administrador.
 */
final class m261128_000023_add_cuba_transfer_reports extends Migration
{
    public function safeUp(): void
    {
        $this->addColumn('{{%deposit_requests}}', 'transfer_reference', $this->string(120)->null());
        $this->addColumn('{{%deposit_requests}}', 'reported_amount', $this->decimal(20, 2)->null());
        $this->addColumn('{{%deposit_requests}}', 'reported_transfer_date', $this->date()->null());
        $this->addColumn('{{%deposit_requests}}', 'reported_by_user_id', $this->bigInteger()->null());
        $this->addColumn('{{%deposit_requests}}', 'reported_at', $this->dateTime()->null());
        $this->addForeignKey(
            'fk_deposit_reported_by',
            '{{%deposit_requests}}',
            'reported_by_user_id',
            '{{%users}}',
            'id',
            'SET NULL',
            'CASCADE'
        );
        $this->createIndex('ix_deposit_transfer_reference', '{{%deposit_requests}}', 'transfer_reference');

        $countryId = $this->db->createCommand(
            'SELECT id FROM {{%countries}} WHERE iso2 = :iso2 LIMIT 1',
            [':iso2' => 'CU']
        )->queryScalar();
        if ($countryId === false) {
            return;
        }

        $configuration = json_encode([
            'qr_format' => 'transfermovil_etecsa',
            'prefix' => 'TRANSFERMOVIL_ETECSA',
            'operation' => 'TRANSFERENCIA',
            'corridor' => 'cu_to_ru',
            'account_digits' => 16,
            'phone_digits' => 8,
            'cup_account_number' => '',
            'confirmation_phone' => '',
            'confirmation' => 'operator_reports_received',
            'production_enabled' => false,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $this->db->createCommand(
            'UPDATE {{%funding_payment_methods}}
             SET configuration = :configuration, is_active = TRUE, updated_at = CURRENT_TIMESTAMP
             WHERE code = :code',
            [':configuration' => $configuration, ':code' => 'cu_bank_transfer']
        )->execute();

        $accountId = $this->db->createCommand(
            'SELECT id FROM {{%platform_funding_accounts}}
             WHERE country_id = :country AND currency_code = :currency AND environment = :environment
             ORDER BY id ASC LIMIT 1',
            [':country' => (int) $countryId, ':currency' => 'CUP', ':environment' => 'sandbox']
        )->queryScalar();

        if ($accountId === false) {
            $key = (string) getenv('SEDERG_ACCOUNT_ENCRYPTION_KEY');
            if (strlen($key) < 32) {
                return;
            }
            $this->db->createCommand()->insert('{{%platform_funding_accounts}}', [
                'public_id' => $this->uuid(),
                'country_id' => (int) $countryId,
                'currency_code' => 'CUP',
                'bank_code' => 'BANMET',
                'bank_name' => 'Banco Metropolitano',
                'account_holder_name' => 'SEDERG_PAY',
                'account_identifier_ciphertext' => base64_encode(Yii::$app->security->encryptByKey('0000000000000000', $key)),
                'account_mask' => '••••0000',
                'environment' => 'sandbox',
                'status' => 'active',
            ])->execute();
            $accountId = $this->db->createCommand('SELECT currval(pg_get_serial_sequence(\'platform_funding_accounts\', \'id\'))')->queryScalar();
        } else {
            $this->db->createCommand(
                'UPDATE {{%platform_funding_accounts}} SET status = :status, updated_at = CURRENT_TIMESTAMP WHERE id = :id',
                [':status' => 'active', ':id' => (int) $accountId]
            )->execute();
        }

        $this->db->createCommand(
            'INSERT INTO {{%funding_account_methods}} (funding_account_id, payment_method_code)
             VALUES (:account, :method) ON CONFLICT DO NOTHING',
            [':account' => (int) $accountId, ':method' => 'cu_bank_transfer']
        )->execute();
    }

    public function safeDown(): void
    {
        $this->dropIndex('ix_deposit_transfer_reference', '{{%deposit_requests}}');
        $this->dropForeignKey('fk_deposit_reported_by', '{{%deposit_requests}}');
        $this->dropColumn('{{%deposit_requests}}', 'reported_at');
        $this->dropColumn('{{%deposit_requests}}', 'reported_by_user_id');
        $this->dropColumn('{{%deposit_requests}}', 'reported_transfer_date');
        $this->dropColumn('{{%deposit_requests}}', 'reported_amount');
        $this->dropColumn('{{%deposit_requests}}', 'transfer_reference');
    }

    private function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
