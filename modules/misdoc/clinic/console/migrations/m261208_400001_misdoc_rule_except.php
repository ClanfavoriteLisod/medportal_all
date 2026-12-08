<?php

use yii\db\Migration;

/** Правила «Документов из МИС»: шаблоны-исключения внутри отмеченных видов (вид отмечен целиком, отдельные шаблоны выключены). */
class m261208_400001_misdoc_rule_except extends Migration
{
    public function safeUp()
    {
        $t = $this->db->getTableSchema('{{%misdoc_rule}}', true);
        if ($t !== null && $t->getColumn('templates_except') === null) {
            $this->addColumn('{{%misdoc_rule}}', 'templates_except', $this->text()->null()->after('templates')); // JSON: ИД шаблонов, исключённых из отмеченных видов
        }
    }

    public function safeDown()
    {
        if ($this->db->getTableSchema('{{%misdoc_rule}}', true)?->getColumn('templates_except') !== null) {
            $this->dropColumn('{{%misdoc_rule}}', 'templates_except');
        }
    }
}
