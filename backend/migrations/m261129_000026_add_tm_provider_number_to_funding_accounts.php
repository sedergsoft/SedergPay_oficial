<?php

declare(strict_types=1);

use yii\db\Migration;

/**
 * Número de proveedor TransferMóvil para pagos compra en línea (tm_compra_en_linea).
 * El deep link oficial requiere numero_proveedor como entero.
 */
final class m261129_000026_add_tm_provider_number_to_funding_accounts extends Migration
{
    public function safeUp(): void
    {
        $this->addColumn('{{%platform_funding_accounts}}', 'tm_provider_number', $this->string(20)->null());
    }

    public function safeDown(): void
    {
        $this->dropColumn('{{%platform_funding_accounts}}', 'tm_provider_number');
    }
}
