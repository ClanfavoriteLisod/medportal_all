<?php

use yii\db\Migration;

/** Separate cursor lets merge control events bypass patient events deferred by merge locks. */
class m261216_900003_portal_merge_event_cursor extends Migration
{
    public function safeUp()
    {
        $schema = $this->db->getTableSchema('{{%portal_server}}', true);
        if ($schema !== null && !isset($schema->columns['merge_events_cursor'])) {
            $this->addColumn('{{%portal_server}}', 'merge_events_cursor', $this->integer()->notNull()->defaultValue(0));
        }
    }

    public function safeDown()
    {
        $schema = $this->db->getTableSchema('{{%portal_server}}', true);
        if ($schema !== null && isset($schema->columns['merge_events_cursor'])) {
            $this->dropColumn('{{%portal_server}}', 'merge_events_cursor');
        }
    }
}
