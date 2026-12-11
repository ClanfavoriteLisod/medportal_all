<?php

use yii\db\Migration;

/**
 * Документы из МИС: когда шаблон МИС впервые появился у нас (пометка «новый» в форме правила — появился после последней правки правила);
 * исключения шаблонов в правилах больше не нужны (в правиле хранятся только шаблоны) — колонка misdoc_rule.templates_except удаляется.
 */
class m261208_500001_misdoc_template_seen extends Migration
{
    public function safeUp()
    {
        if ($this->db->getTableSchema('{{%misdoc_template_seen}}', true) === null) {
            $this->createTable('{{%misdoc_template_seen}}', [
                'branch_id' => $this->integer()->notNull(),
                'template_id' => $this->string(64)->notNull(),
                'seen_at' => $this->integer()->notNull()->defaultValue(0), // 0 — был уже при первой проверке
            ]);
            $this->addPrimaryKey('pk_misdoc_template_seen', '{{%misdoc_template_seen}}', ['branch_id', 'template_id']);
        }
        if ($this->db->getTableSchema('{{%misdoc_rule}}', true)?->getColumn('templates_except') !== null) {
            $this->dropColumn('{{%misdoc_rule}}', 'templates_except');
        }
    }

    public function safeDown()
    {
        $this->dropTable('{{%misdoc_template_seen}}');
    }
}
