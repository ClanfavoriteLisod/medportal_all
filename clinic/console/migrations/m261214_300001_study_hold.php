<?php

use yii\db\Migration;

/**
 * Модуль «Выдача после разрешения» (spec/STUDY-HOLD.md): таблица study_hold и права study_hold.view / study_hold.allow —
 * ролям, у которых есть решение по исследованиям (study.decide), и IT (manageSystem). Повторный запуск безопасен.
 */
class m261214_300001_study_hold extends Migration
{
    public function safeUp()
    {
        if ($this->db->getTableSchema('{{%study_hold}}', true) === null) {
            $this->createTable('{{%study_hold}}', [
                'id' => $this->primaryKey(),
                'patient_id' => $this->integer()->notNull(),
                'study_iuid' => $this->string(64)->notNull(),
                'reason' => $this->string(16)->notNull()->defaultValue('doctor'),
                'created_at' => $this->integer()->notNull(),
                'created_by' => $this->integer()->null(),
                'allowed_at' => $this->integer()->null(),
                'allowed_by' => $this->integer()->null(),
                'allowed_via' => $this->string(16)->null(),
                'allowed_note' => $this->string(255)->null(),
                'sheet_row' => $this->integer()->null(),
                'sheet_checked' => $this->tinyInteger()->null(),
                'sheet_mismatch' => $this->string(255)->null(),
                'sheet_seen_at' => $this->integer()->null(),
                'unchecked_at' => $this->integer()->null(),
                'cancelled_at' => $this->integer()->null(),
            ], $this->db->driverName === 'mysql' ? 'CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE=InnoDB' : null);
            $this->createIndex('ux_study_hold', '{{%study_hold}}', ['patient_id', 'study_iuid'], true);
            $this->createIndex('ix_study_hold_wait', '{{%study_hold}}', ['allowed_at', 'cancelled_at']);
        }
        $auth = Yii::$app->authManager;
        $perms = ['study_hold.view' => 'Выдача после разрешения: список «Ожидают разрешения»', 'study_hold.allow' => 'Выдача после разрешения: «Врач разрешил», «Не ждать»'];
        foreach ($perms as $name => $title) {
            if ($auth->getPermission($name) === null) {
                $p = $auth->createPermission($name);
                $p->description = $title;
                $auth->add($p);
            }
        }
        foreach ($auth->getRoles() as $role) {
            $has = $auth->getPermissionsByRole($role->name);
            if (!isset($has['study.decide']) && !isset($has['manageSystem'])) {
                continue;
            }
            foreach (array_keys($perms) as $name) {
                $p = $auth->getPermission($name);
                if (!$auth->hasChild($role, $p) && $auth->canAddChild($role, $p)) {
                    $auth->addChild($role, $p);
                }
            }
        }
    }

    public function safeDown()
    {
        $this->dropTable('{{%study_hold}}');
    }
}
