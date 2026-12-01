<?php

use yii\db\Migration;

/**
 * Журнал аудита: кто, когда и что изменил. Пишется автоматически через
 * common\components\AuditLogBehavior (см. behaviors() у User) либо вручную
 * через AuditLog::log() там, где модели нет (RBAC-роли/права — не
 * ActiveRecord, а объекты authManager).
 */
class m260101_000003_create_audit_log_table extends Migration
{
    public function safeUp()
    {
        $this->createTable('{{%audit_log}}', [
            'id' => $this->primaryKey(),
            'user_id' => $this->integer()->null(), // null — действие консоли/системы, не человека
            'entity' => $this->string(64)->notNull(), // 'user', 'user_role', 'rbac_role', 'rbac_permission' и сущности проекта
            'entity_id' => $this->string(64)->null(), // строкой — чтобы покрыть и числовой id, и имя роли/права
            'action' => $this->string(16)->notNull(), // create / update / delete / run
            'changes' => $this->text()->null(), // JSON: {"поле": [старое, новое], ...}
            'created_at' => $this->dateTime()->notNull(),
        ]);

        $this->createIndex('idx-audit_log-entity', '{{%audit_log}}', ['entity', 'entity_id']);
        $this->createIndex('idx-audit_log-created_at', '{{%audit_log}}', 'created_at');
        $this->createIndex('idx-audit_log-user_id', '{{%audit_log}}', 'user_id');

        $this->addForeignKey(
            'fk-audit_log-user_id',
            '{{%audit_log}}',
            'user_id',
            '{{%user}}',
            'id',
            'SET NULL',
            'CASCADE'
        );
    }

    public function safeDown()
    {
        $this->dropForeignKey('fk-audit_log-user_id', '{{%audit_log}}');
        $this->dropTable('{{%audit_log}}');
    }
}
