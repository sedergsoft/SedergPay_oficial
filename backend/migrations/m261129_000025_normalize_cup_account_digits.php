<?php

declare(strict_types=1);

use yii\db\Migration;

/**
 * Normaliza las cuentas CUP de 12 a 16 dígitos.
 *
 * La migración 000023 sembró una cuenta de sandbox con 12 ceros y deixó
 * `account_digits = 12` en el método `cu_bank_transfer`. Como esa migración ya
 * estaba aplicada en los servidores, cambiar el archivo no actualiza los datos
 * existentes. Esta migración corrige la configuración y los marcadores de
 * relleno (`000...`) sin tocar cuentas introducidas por un administrador.
 */
final class m261129_000025_normalize_cup_account_digits extends Migration
{
    private const OLD_DIGITS = 12;
    private const NEW_DIGITS = 16;

    public function safeUp(): void
    {
        $this->updateConfigurationDigits(self::NEW_DIGITS);
        $this->normalizePlaceholderAccounts(self::OLD_DIGITS, self::NEW_DIGITS);
    }

    public function safeDown(): void
    {
        $this->normalizePlaceholderAccounts(self::NEW_DIGITS, self::OLD_DIGITS);
        $this->updateConfigurationDigits(self::OLD_DIGITS);
    }

    private function updateConfigurationDigits(int $digits): void
    {
        $rows = $this->db->createCommand(
            'SELECT configuration FROM {{%funding_payment_methods}} WHERE code = :code',
            [':code' => 'cu_bank_transfer']
        )->queryAll();

        foreach ($rows as $row) {
            $value = $row['configuration'] ?? null;
            $decoded = is_array($value) ? $value : json_decode((string) $value, true);
            if (!is_array($decoded)) {
                continue;
            }
            $decoded['account_digits'] = $digits;
            $configuration = json_encode($decoded, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            $this->db->createCommand(
                'UPDATE {{%funding_payment_methods}} SET configuration = :configuration, updated_at = CURRENT_TIMESTAMP WHERE code = :code',
                [':configuration' => $configuration, ':code' => 'cu_bank_transfer']
            )->execute();
        }
    }

    private function normalizePlaceholderAccounts(int $fromDigits, int $toDigits): void
    {
        $key = (string) getenv('SEDERG_ACCOUNT_ENCRYPTION_KEY');
        if (strlen($key) < 32) {
            return;
        }

        $rows = $this->db->createCommand(
            'SELECT DISTINCT a.id, a.account_identifier_ciphertext, a.account_mask
             FROM {{%platform_funding_accounts}} a
             INNER JOIN {{%funding_account_methods}} m ON m.funding_account_id = a.id
             WHERE a.currency_code = :currency AND m.payment_method_code = :method',
            [':currency' => 'CUP', ':method' => 'cu_bank_transfer']
        )->queryAll();

        $placeholder = str_repeat('0', $fromDigits);

        foreach ($rows as $row) {
            $raw = base64_decode((string) ($row['account_identifier_ciphertext'] ?? ''), true);
            if ($raw === false) {
                continue;
            }
            $plain = Yii::$app->security->decryptByKey($raw, $key);
            if (!is_string($plain) || $plain !== $placeholder) {
                continue;
            }

            $normalized = str_repeat('0', $toDigits);
            $this->db->createCommand(
                'UPDATE {{%platform_funding_accounts}}
                 SET account_identifier_ciphertext = :ciphertext, account_mask = :mask, updated_at = CURRENT_TIMESTAMP
                 WHERE id = :id',
                [
                    ':ciphertext' => base64_encode(Yii::$app->security->encryptByKey($normalized, $key)),
                    ':mask' => '••••' . substr($normalized, -4),
                    ':id' => (int) $row['id'],
                ]
            )->execute();
        }
    }
}
