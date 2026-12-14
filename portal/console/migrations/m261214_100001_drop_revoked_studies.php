<?php

use yii\db\Migration;

/**
 * Скрытое исследование на портале не хранится (spec/GUEST-LINKS.md): прежние строки «снято» и ссылки на них удаляются.
 * Клиника больше не присылает состояние revoked — вместо него команда study.delete.
 */
class m261214_100001_drop_revoked_studies extends Migration
{
    public function safeUp()
    {
        $rows = (new \yii\db\Query())->select(['patient_id', 'study_uid'])->from('{{%study}}')->where(['status' => 'revoked'])->all($this->db);
        foreach ($rows as $r) {
            $this->delete('{{%study_share}}', ['patient_id' => $r['patient_id'], 'study_uid' => $r['study_uid']]);
        }
        $this->delete('{{%study}}', ['status' => 'revoked']);
    }

    public function safeDown()
    {
        return true;
    }
}
