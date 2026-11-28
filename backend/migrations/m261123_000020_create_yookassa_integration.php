<?php

declare(strict_types=1);

use yii\db\Migration;

/**
 * Integración YooKassa (fase 0): metadatos de verificación de webhooks,
 * conexión de pasarela, métodos de fondeo, cuenta de comercio y cuentas
 * contables propias.
 *
 * Los métodos se siembran INACTIVOS. Activarlos requiere contrato/credenciales
 * y una decisión explícita del back-office.
 */
final class m261123_000020_create_yookassa_integration extends Migration
{
    private const METHODS = ['ru_yookassa_sbp', 'ru_yookassa_card'];
    private const ACCOUNT_CODES = ['ledger-yookassa-funds-rub', 'ledger-yookassa-deposits-rub'];

    public function safeUp(): void
    {
        $this->addColumn('{{%bank_webhook_events}}', 'verification_method', $this->string(40)->null());
        $this->addColumn('{{%bank_webhook_events}}', 'verification_result', $this->string(20)->null());
        $this->addColumn('{{%bank_webhook_events}}', 'provider_created_at', $this->dateTime()->null());

        $ruCountryId = (int) $this->db->createCommand(
            "SELECT id FROM {{%countries}} WHERE iso2 = 'RU' LIMIT 1"
        )->queryScalar();
        if ($ruCountryId <= 0) {
            throw new RuntimeException('RU country must exist before seeding YooKassa');
        }

        $configuration = [
            'provider' => 'yookassa',
            'shop_id_env' => 'YOOKASSA_SHOP_ID',
            'secret_key_env' => 'YOOKASSA_SECRET_KEY',
            'api_base' => 'https://api.yookassa.ru/v3',
            'webhook_path' => '/api/v1/webhooks/yookassa',
            'ip_allowlist_enforced' => true,
        ];

        $this->insert('{{%bank_connections}}', [
            'bank_code' => 'yookassa',
            'connection_name' => 'YooKassa (API v3) — sandbox',
            'environment' => 'sandbox',
            'account_token' => 'yookassa-sandbox',
            'account_mask' => 'YU-KASSA',
            'account_currency' => 'RUB',
            'country_id' => $ruCountryId,
            'integration_mode' => 'api',
            'status' => 'active',
            'configuration' => json_encode($configuration + [
                'environment' => 'sandbox',
                'production_enabled' => false,
            ], JSON_THROW_ON_ERROR),
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        $this->insert('{{%bank_connections}}', [
            'bank_code' => 'yookassa',
            'connection_name' => 'YooKassa (API v3) — producción',
            'environment' => 'production',
            'account_token' => 'yookassa-production',
            'account_mask' => 'YU-KASSA',
            'account_currency' => 'RUB',
            'country_id' => $ruCountryId,
            'integration_mode' => 'api',
            'status' => 'inactive',
            'configuration' => json_encode($configuration + [
                'environment' => 'production',
                'production_enabled' => false,
            ], JSON_THROW_ON_ERROR),
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        // Cuenta receptora lógica: YooKassa no expone un número de cuenta, solo
        // el shopId. No se almacena ningún número bancario ni secreto.
        $this->insert('{{%platform_funding_accounts}}', [
            'public_id' => $this->uuid(),
            'country_id' => $ruCountryId,
            'currency_code' => 'RUB',
            'bank_code' => 'yookassa',
            'bank_name' => 'YooKassa',
            'account_holder_name' => 'SEDERG_PAY',
            'legal_entity_name' => null,
            'account_type' => 'merchant_shop',
            'account_identifier_ciphertext' => 'env:YOOKASSA_SHOP_ID',
            'account_mask' => 'YU-KASSA-SHOP',
            'environment' => 'sandbox',
            'status' => 'active',
            'valid_from' => date('Y-m-d H:i:s'),
            'notes' => 'Cuenta lógica de comercio YooKassa; las credenciales viven en variables de entorno.',
        ]);
        $sandboxAccountId = (int) $this->db->createCommand(
            "SELECT currval(pg_get_serial_sequence('platform_funding_accounts', 'id'))"
        )->queryScalar();

        $this->insert('{{%platform_funding_accounts}}', [
            'public_id' => $this->uuid(),
            'country_id' => $ruCountryId,
            'currency_code' => 'RUB',
            'bank_code' => 'yookassa',
            'bank_name' => 'YooKassa',
            'account_holder_name' => 'SEDERG_PAY',
            'legal_entity_name' => null,
            'account_type' => 'merchant_shop',
            'account_identifier_ciphertext' => 'env:YOOKASSA_SHOP_ID',
            'account_mask' => 'YU-KASSA-SHOP',
            'environment' => 'production',
            'status' => 'inactive',
            'notes' => 'Pendiente de contrato, validación del sitio y credenciales reales.',
        ]);
        $productionAccountId = (int) $this->db->createCommand(
            "SELECT currval(pg_get_serial_sequence('platform_funding_accounts', 'id'))"
        )->queryScalar();

        $this->batchInsert('{{%funding_payment_methods}}', [
            'code', 'name', 'country_id', 'currency_code', 'method_type', 'provider_code',
            'supports_dynamic_qr', 'requires_reference', 'is_active', 'configuration',
        ], [
            [
                'ru_yookassa_sbp',
                'СБП — YooKassa (QR)',
                $ruCountryId,
                'RUB',
                'instant_qr',
                'yookassa',
                1,
                1,
                0,
                json_encode([
                    'rail' => 'sbp_c2b',
                    'payment_method' => 'sbp',
                    'confirmation' => 'qr',
                    'production_enabled' => false,
                ], JSON_THROW_ON_ERROR),
            ],
            [
                'ru_yookassa_card',
                'Tarjeta bancaria — YooKassa',
                $ruCountryId,
                'RUB',
                'hosted_redirect',
                'yookassa',
                0,
                1,
                0,
                json_encode([
                    'rail' => 'card_acquiring',
                    'payment_method' => 'bank_card',
                    'confirmation' => 'redirect',
                    'production_enabled' => false,
                ], JSON_THROW_ON_ERROR),
            ],
        ]);

        foreach ([
            [$sandboxAccountId, 'ru_yookassa_sbp'],
            [$sandboxAccountId, 'ru_yookassa_card'],
            [$productionAccountId, 'ru_yookassa_sbp'],
            [$productionAccountId, 'ru_yookassa_card'],
        ] as [$accountId, $methodCode]) {
            $this->insert('{{%funding_account_methods}}', [
                'funding_account_id' => $accountId,
                'payment_method_code' => $methodCode,
            ]);
        }

        foreach ([
            ['ledger-yookassa-funds-rub', 'YooKassa funds RUB', 'asset', 'RUB'],
            ['ledger-yookassa-deposits-rub', 'YooKassa deposits RUB', 'liability', 'RUB'],
        ] as [$code, $name, $type, $currency]) {
            $this->insert('{{%ledger_accounts}}', [
                'public_id' => $this->uuid(),
                'code' => $code,
                'name' => $name,
                'account_type' => $type,
                'currency_code' => $currency,
                'status' => 'active',
            ]);
        }
    }

    public function safeDown(): void
    {
        $this->delete('{{%funding_account_methods}}', ['payment_method_code' => self::METHODS]);
        $this->delete('{{%platform_funding_accounts}}', ['bank_code' => 'yookassa']);
        $this->delete('{{%funding_payment_methods}}', ['code' => self::METHODS]);
        $this->delete('{{%bank_connections}}', ['bank_code' => 'yookassa']);
        $this->delete('{{%ledger_accounts}}', ['code' => self::ACCOUNT_CODES]);

        $this->dropColumn('{{%bank_webhook_events}}', 'provider_created_at');
        $this->dropColumn('{{%bank_webhook_events}}', 'verification_result');
        $this->dropColumn('{{%bank_webhook_events}}', 'verification_method');
    }

    private function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
