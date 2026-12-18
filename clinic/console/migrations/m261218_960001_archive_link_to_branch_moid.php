<?php

use yii\db\Migration;

/**
 * Карточка старой (архивной) МИС — обычная карточка подразделения (spec/MIS-ARCHIVE.md, 2026-12-18): связь хранится в branch_moid,
 * как у филиала; отдельный archive_link убирается. Повторный запуск безопасен.
 */
class m261218_960001_archive_link_to_branch_moid extends Migration
{
    public function safeUp()
    {
        $t = $this->db->getTableSchema('{{%patient_mis_card}}', true);
        if ($t === null || !isset($t->columns['archive_link'])) {
            return;
        }
        $this->execute('UPDATE {{%patient_mis_card}} SET branch_moid = archive_link
            WHERE archive_link IS NOT NULL AND archive_link <> \'\' AND branch_id IN (SELECT id FROM {{%branch}} WHERE archive_of IS NOT NULL)');
        $this->dropColumn('{{%patient_mis_card}}', 'archive_link');
    }

    public function safeDown()
    {
        return false;
    }
}
