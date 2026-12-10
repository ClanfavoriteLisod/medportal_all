<?php

use yii\db\Migration;

/**
 * Модуль «Документы из МИС» (spec/MIS-DOCS.md): учёт документов МИС, переопределения шаблонов, правила автозабора и публикации,
 * водяной знак по подразделениям, журнал. Убирает таблицы прежнего ручного выбора шапок (mis_doc_part, mis_doc_layout).
 * Права misdoc.view / misdoc.take — ролям, у которых есть document.view / document.upload.
 */
class m261208_100001_misdoc extends Migration
{
    public function safeUp()
    {
        foreach (['{{%mis_doc_layout}}', '{{%mis_doc_part}}'] as $t) {
            if ($this->db->getTableSchema($t, true) !== null) {
                $this->dropTable($t);
            }
        }
        if ($this->db->getTableSchema('{{%misdoc_item}}', true) === null) {
            $this->createTable('{{%misdoc_item}}', [
                'id' => $this->primaryKey(),
                'branch_id' => $this->integer()->notNull(),
                'mis_doc_id' => $this->bigInteger()->notNull(),
                'mis_patient' => $this->string(64)->null(),
                'patient_id' => $this->integer()->null(),
                'template_id' => $this->integer()->null(),
                'version_id' => $this->integer()->null(),
                'title' => $this->string(255)->notNull()->defaultValue(''),
                'kind' => $this->string(16)->notNull()->defaultValue(''),
                'status' => $this->string(16)->notNull()->defaultValue(''),
                'forbidden' => $this->boolean()->notNull()->defaultValue(false),
                'doc_date' => $this->string(16)->null(),
                'state' => $this->string(16)->notNull()->defaultValue('new'),
                'document_id' => $this->integer()->null(),
                'taken_by' => $this->string(8)->null(),
                'src_hash' => $this->string(64)->null(),
                'error' => $this->text()->null(),
                'changed_at' => $this->integer()->null(),
                'created_at' => $this->integer()->notNull(),
                'updated_at' => $this->integer()->notNull(),
            ]);
            $this->createIndex('ux_misdoc_item', '{{%misdoc_item}}', ['branch_id', 'mis_doc_id'], true);
            $this->createIndex('ix_misdoc_item_state', '{{%misdoc_item}}', ['state']);
            $this->createIndex('ix_misdoc_item_patient', '{{%misdoc_item}}', ['patient_id']);
        }
        if ($this->db->getTableSchema('{{%misdoc_template}}', true) === null) {
            $this->createTable('{{%misdoc_template}}', [
                'id' => $this->primaryKey(),
                'branch_id' => $this->integer()->notNull(),
                'template_id' => $this->integer()->notNull(),
                'doc_type' => $this->string(32)->null(),
                'header_mode' => $this->string(8)->notNull()->defaultValue('mis'),
                'header_id' => $this->integer()->null(),
                'footer_mode' => $this->string(8)->notNull()->defaultValue('mis'),
                'footer_id' => $this->integer()->null(),
                'page_numbers' => $this->string(8)->notNull()->defaultValue('mis'),
                'first_page' => $this->string(8)->notNull()->defaultValue('mis'),
                'updated_at' => $this->integer()->notNull(),
            ]);
            $this->createIndex('ux_misdoc_template', '{{%misdoc_template}}', ['branch_id', 'template_id'], true);
        }
        if ($this->db->getTableSchema('{{%misdoc_rule}}', true) === null) {
            $this->createTable('{{%misdoc_rule}}', [
                'id' => $this->primaryKey(),
                'purpose' => $this->string(8)->notNull(), // take | publish
                'title' => $this->string(255)->notNull()->defaultValue(''),
                'branch_id' => $this->integer()->null(), // null — все подразделения
                'sort' => $this->integer()->notNull()->defaultValue(100),
                'enabled' => $this->boolean()->notNull()->defaultValue(true),
                'templates' => $this->text()->null(), // JSON: ИД шаблонов МИС; пусто — любые
                'kinds' => $this->text()->null(), // JSON: коды видов
                'folders' => $this->text()->null(), // JSON: коды папок
                'statuses' => $this->text()->null(), // JSON: коды статусов утверждения ('' — без статуса)
                'action' => $this->string(8)->notNull(), // take: yes|no; publish: show|hide|mis
                'updated_at' => $this->integer()->notNull(),
            ]);
            $this->createIndex('ix_misdoc_rule', '{{%misdoc_rule}}', ['purpose', 'sort']);
        }
        if ($this->db->getTableSchema('{{%misdoc_state}}', true) === null) {
            $this->createTable('{{%misdoc_state}}', [
                'branch_id' => $this->integer()->notNull(),
                'last_change_id' => $this->bigInteger()->notNull()->defaultValue(0),
                'started_at' => $this->integer()->null(),
                'last_run_at' => $this->integer()->null(),
                'last_ok_at' => $this->integer()->null(),
                'last_error' => $this->text()->null(),
                'last_count' => $this->integer()->notNull()->defaultValue(0),
            ]);
            $this->addPrimaryKey('pk_misdoc_state', '{{%misdoc_state}}', 'branch_id');
        }
        if ($this->db->getTableSchema('{{%misdoc_log}}', true) === null) {
            $this->createTable('{{%misdoc_log}}', [
                'id' => $this->primaryKey(),
                'branch_id' => $this->integer()->notNull(),
                'mis_doc_id' => $this->bigInteger()->null(),
                'item_id' => $this->integer()->null(),
                'patient_id' => $this->integer()->null(),
                'document_id' => $this->integer()->null(),
                'event' => $this->string(16)->notNull(),
                'message' => $this->text()->null(),
                'user_id' => $this->integer()->null(),
                'created_at' => $this->integer()->notNull(),
            ]);
            $this->createIndex('ix_misdoc_log_created', '{{%misdoc_log}}', ['created_at']);
            $this->createIndex('ix_misdoc_log_item', '{{%misdoc_log}}', ['item_id']);
        }
        $this->grant();
    }

    private function grant(): void
    {
        $auth = Yii::$app->authManager ?? null;
        if ($auth === null || $this->db->getTableSchema($auth->itemTable, true) === null) {
            echo "    RBAC ещё не создан: права misdoc.* выдаются в backend → Группы доступа.\n";

            return;
        }
        $made = [];
        foreach (['misdoc.view' => ['Документы из МИС: список и просмотр', 'document.view'], 'misdoc.take' => ['Документы из МИС: взять в карточку', 'document.upload']] as $name => [$desc, $from]) {
            $p = $auth->getPermission($name);
            if ($p === null) {
                $p = $auth->createPermission($name);
                $p->description = $desc;
                $auth->add($p);
            }
            foreach ($auth->getRoles() as $role) {
                if ($auth->hasChild($role, $auth->getPermission($from) ?? $p) && !$auth->hasChild($role, $p)) {
                    $auth->addChild($role, $p);
                    $made[] = $role->name . ' +' . $name;
                }
            }
        }
        echo '    права: ' . ($made === [] ? 'выдавать некому' : implode(', ', $made)) . "\n";
    }

    public function safeDown()
    {
        foreach (['{{%misdoc_log}}', '{{%misdoc_state}}', '{{%misdoc_rule}}', '{{%misdoc_template}}', '{{%misdoc_item}}'] as $t) {
            $this->dropTable($t);
        }
    }
}
