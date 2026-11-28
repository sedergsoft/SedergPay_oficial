<?php

declare(strict_types=1);

use yii\db\Migration;

/**
 * El QR TransferMóvil se deriva de la cuenta CUP receptora activa.
 *
 * Añade el teléfono de confirmación opcional a la cuenta receptora y retira
 * esos datos de la configuración del método, donde no deben duplicarse.
 */
final class m261128_000024_add_funding_account_confirmation_phone extends Migration
{
    public function safeUp(): void
    {
        $this->addColumn('{{%platform_funding_accounts}}', 'confirmation_phone', $this->string(20)->null());

        $configuration = $this->db->createCommand(
            'SELECT configuration FROM {{%funding_payment_methods}} WHERE code = :code',
            [':code' => 'cu_bank_transfer']
        )->queryScalar();
        $decoded = $this->decodeConfiguration($configuration);
        if ($decoded !== []) {
            unset($decoded['cup_account_number'], $decoded['confirmation_phone']);
            $this->db->createCommand(
                'UPDATE {{%funding_payment_methods}} SET configuration = :configuration WHERE code = :code',
                [
                    ':configuration' => json_encode($decoded, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    ':code' => 'cu_bank_transfer',
                ]
            )->execute();
        }
    }

    public function safeDown(): void
    {
        $configuration = $this->db->createCommand(
            'SELECT configuration FROM {{%funding_payment_methods}} WHERE code = :code',
            [':code' => 'cu_bank_transfer']
        )->queryScalar();
        $decoded = $this->decodeConfiguration($configuration);
        if ($decoded !== []) {
            $decoded['cup_account_number'] = '';
            $decoded['confirmation_phone'] = '';
            $this->db->createCommand(
                'UPDATE {{%funding_payment_methods}} SET configuration = :configuration WHERE code = :code',
                [
                    ':configuration' => json_encode($decoded, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    ':code' => 'cu_bank_transfer',
                ]
            )->execute();
        }

        $this->dropColumn('{{%platform_funding_accounts}}', 'confirmation_phone');
    }

    /** @return array<string,mixed> */
    private function decodeConfiguration(mixed $raw): array
    {
        if (is_array($raw)) {
            return $raw;
        }
        if (!is_string($raw) || $raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        if (is_string($decoded)) {
            $decoded = json_decode($decoded, true);
        }
        return is_array($decoded) ? $decoded : [];
    }
}
