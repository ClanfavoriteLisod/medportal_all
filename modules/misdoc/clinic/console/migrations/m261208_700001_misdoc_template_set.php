<?php

use yii\db\Migration;

/**
 * «Документы из МИС»: правила и наборы шаблонов привязаны к МИС (подразделению) — шаблоны у каждой МИС свои.
 * Наборы шаблонов — общий список для правил автозабора и публикации своей МИС (misdoc_rule.sets — ИД наборов).
 * Правила «для всех подразделений» раскладываются копиями по подразделениям с МИС.
 */
class m261208_700001_misdoc_template_set extends Migration
{
    public function safeUp()
    {
        if ($this->db->getTableSchema('{{%misdoc_template_set}}', true) === null) {
            $this->createTable('{{%misdoc_template_set}}', [
                'id' => $this->primaryKey(),
                'branch_id' => $this->integer()->notNull(),
                'name' => $this->string(255)->notNull(),
                'templates' => $this->text()->null(), // JSON: ИД шаблонов МИС
                'updated_at' => $this->integer()->notNull()->defaultValue(0),
                'updated_by' => $this->integer()->null(),
            ]);
            $this->createIndex('idx_misdoc_template_set_branch', '{{%misdoc_template_set}}', ['branch_id', 'name'], true);
        }
        $t = $this->db->getTableSchema('{{%misdoc_rule}}', true);
        if ($t === null) {
            return;
        }
        if ($t->getColumn('sets') === null) {
            $this->addColumn('{{%misdoc_rule}}', 'sets', $this->text()->null()->after('templates')); // JSON: ИД наборов шаблонов
        }
        // правило «все подразделения» → копия на каждое подразделение с МИС (у кого задан тип МИС)
        $branches = (new \yii\db\Query())->select('id')->from('{{%branch}}')->where(['active' => 1])->andWhere(['not', ['mis_type' => null]])->andWhere(['not in', 'mis_type', ['', 'none']])->column($this->db);
        foreach ((new \yii\db\Query())->from('{{%misdoc_rule}}')->where(['branch_id' => null])->all($this->db) as $r) {
            if ($branches === []) {
                break;
            }
            $ids = $branches;
            $first = array_shift($ids);
            foreach ($ids as $b) {
                $copy = $r;
                unset($copy['id']);
                $copy['branch_id'] = (int) $b;
                $this->insert('{{%misdoc_rule}}', $copy);
            }
            $this->update('{{%misdoc_rule}}', ['branch_id' => (int) $first], ['id' => $r['id']]);
        }
    }

    public function safeDown()
    {
        $this->dropColumn('{{%misdoc_rule}}', 'sets');
        $this->dropTable('{{%misdoc_template_set}}');
    }
}
