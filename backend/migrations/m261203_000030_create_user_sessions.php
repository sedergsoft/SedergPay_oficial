<?php

declare(strict_types=1);

use yii\db\Migration;

final class m261203_000030_create_user_sessions extends Migration
{
    public function safeUp(): void
    {
        $this->createTable('{{%user_sessions}}', [
            'id' => $this->primaryKey(),
            'user_id' => $this->bigInteger()->notNull(),
            'session_hash' => $this->string(128)->notNull(),
            'ip_address' => $this->string(45)->null(),
            'user_agent' => $this->string(500)->null(),
            'created_at' => $this->dateTime()->notNull(),
            'expires_at' => $this->dateTime()->notNull(),
            'revoked_at' => $this->dateTime()->null(),
            'last_seen_at' => $this->dateTime()->null(),
        ]);
        $this->createIndex('idx_user_sessions_user_id', '{{%user_sessions}}', 'user_id');
        $this->createIndex('idx_user_sessions_session_hash', '{{%user_sessions}}', 'session_hash', true);
        $this->addForeignKey(
            'fk_user_sessions_user',
            '{{%user_sessions}}',
            'user_id',
            '{{%users}}',
            'id',
            'CASCADE',
            'CASCADE'
        );
    }

    public function safeDown(): void
    {
        $this->dropForeignKey('fk_user_sessions_user', '{{%user_sessions}}');
        $this->dropTable('{{%user_sessions}}');
    }
}
