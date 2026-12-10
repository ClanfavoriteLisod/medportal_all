<?php

use yii\db\Migration;

/**
 * Справочник пользователей МИС (врачи, администраторы, регистраторы) по подразделениям: нужен, чтобы по идентификатору из
 * карточки пациента показывать имя и сопоставлять сотрудников МИС с учётными записями системы (staff_branch_id).
 * Исчезнувшие из МИС не удаляются, а помечаются active = 0: привязки и история остаются.
 * В mis_import_state — состояние ежесуточной синхронизации пользователей.
 */
class m261102_000004_create_mis_user_table extends Migration
{
    public function safeUp()
    {
        $this->createTable('{{%mis_user}}', [
            'id' => $this->primaryKey(),
            'branch_id' => $this->integer()->notNull(),
            'mis_id' => $this->string(128)->notNull(), // ключ, под которым пользователь встречается в карточках (Doctor Eleks — логин, ARIA — userid)
            'login' => $this->string(128)->null(), // доменный логин (login_userid)
            'full_name' => $this->string(255)->notNull(),
            'mis_ref' => $this->string(128)->null(), // moid (Doctor Eleks) / stkh_id (ARIA)
            'active' => $this->boolean()->notNull()->defaultValue(1),
            'first_seen_at' => $this->integer()->notNull(),
            'last_seen_at' => $this->integer()->notNull(),
            'updated_at' => $this->integer()->notNull(),
        ]);
        $this->createIndex('ux-mis_user-branch_misid', '{{%mis_user}}', ['branch_id', 'mis_id'], true);
        $this->createIndex('ix-mis_user-login', '{{%mis_user}}', 'login');
        $this->createIndex('ix-mis_user-full_name', '{{%mis_user}}', 'full_name');
        $this->addForeignKey('fk-mis_user-branch', '{{%mis_user}}', 'branch_id', '{{%branch}}', 'id', 'CASCADE', 'CASCADE');

        $this->addColumn('{{%mis_import_state}}', 'users_synced_at', $this->integer()->null());
        $this->addColumn('{{%mis_import_state}}', 'users_count', $this->integer()->null());
        $this->addColumn('{{%mis_import_state}}', 'users_error', $this->text()->null());
    }

    public function safeDown()
    {
        $this->dropColumn('{{%mis_import_state}}', 'users_error');
        $this->dropColumn('{{%mis_import_state}}', 'users_count');
        $this->dropColumn('{{%mis_import_state}}', 'users_synced_at');
        $this->dropTable('{{%mis_user}}');
    }
}
