<?php

use yii\db\Migration;

/**
 * «Документы из МИС»: в правиле выбираются только наборы шаблонов. Свои шаблоны правила переносятся в новый набор
 * «Шаблоны правила …» той же МИС, и он выбирается в правиле.
 */
class m261208_800001_misdoc_rule_sets_only extends Migration
{
    public function safeUp()
    {
        if ($this->db->getTableSchema('{{%misdoc_template_set}}', true) === null) {
            return;
        }
        $rows = (new \yii\db\Query())->from('{{%misdoc_rule}}')->where(['not', ['templates' => null]])->andWhere(['not', ['branch_id' => null]])->all($this->db);
        foreach ($rows as $r) {
            $tpls = json_decode((string) $r['templates'], true);
            if (!is_array($tpls) || $tpls === []) {
                continue;
            }
            $base = 'Шаблоны правила «' . (trim((string) $r['title']) !== '' ? trim((string) $r['title']) : '№ ' . $r['id']) . '»';
            $name = $base;
            for ($i = 2; (new \yii\db\Query())->from('{{%misdoc_template_set}}')->where(['branch_id' => $r['branch_id'], 'name' => $name])->exists($this->db); $i++) {
                $name = $base . ' (' . $i . ')';
            }
            $this->insert('{{%misdoc_template_set}}', ['branch_id' => $r['branch_id'], 'name' => mb_substr($name, 0, 255), 'templates' => json_encode(array_values(array_map('strval', $tpls))), 'updated_at' => time()]);
            $setId = (int) $this->db->getLastInsertID();
            $sets = json_decode((string) $r['sets'], true);
            $sets = is_array($sets) ? $sets : [];
            $sets[] = (string) $setId;
            $this->update('{{%misdoc_rule}}', ['templates' => null, 'sets' => json_encode(array_values(array_unique($sets)))], ['id' => $r['id']]);
        }
    }

    public function safeDown()
    {
        return true;
    }
}
