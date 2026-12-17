<?php

use yii\db\Migration;

/**
 * Архивная МИС подразделения (spec/MIS-ARCHIVE.md): branch.archive_of — подразделение, чья это прежняя МИС (например, старая ARIA главной клиники).
 * null — обычное подразделение. Повторно безопасна.
 */
class m261217_300001_branch_archive_of extends Migration
{
    public function safeUp()
    {
        if ($this->db->getTableSchema('{{%branch}}', true)->getColumn('archive_of') === null) {
            $this->addColumn('{{%branch}}', 'archive_of', $this->integer()->null()->after('is_main'));
            $this->createIndex('ix-branch-archive_of', '{{%branch}}', 'archive_of');
        }
    }

    public function safeDown()
    {
        $this->dropColumn('{{%branch}}', 'archive_of');
    }
}
