<?php

declare(strict_types=1);

use yii\db\Migration;

final class m261203_000029_add_auth_version_to_users extends Migration
{
    public function safeUp(): void
    {
        $this->addColumn('{{%users}}', 'auth_version', $this->integer()->notNull()->defaultValue(1));
    }

    public function safeDown(): void
    {
        $this->dropColumn('{{%users}}', 'auth_version');
    }
}
