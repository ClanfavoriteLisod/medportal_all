<?php

use yii\db\Migration;

/**
 * Документы из МИС без файла до публикации, правила публикации по отправке на почту, снятие подтверждения (spec/MIS-DOCS.md, раздел 10):
 * misdoc_rule.sent; misdoc_item — кто опубликовал, почему скрыт, когда видели отправку, кто удалил у нас.
 */
class m261208_200001_misdoc_live extends Migration
{
    public function safeUp()
    {
        $rule = $this->db->getTableSchema('{{%misdoc_rule}}', true);
        if ($rule !== null && $rule->getColumn('sent') === null) {
            $this->addColumn('{{%misdoc_rule}}', 'sent', $this->smallInteger()->null()->after('statuses')); // null — любой, 1 — отправлен на почту, 0 — нет
        }
        $item = $this->db->getTableSchema('{{%misdoc_item}}', true);
        if ($item === null) {
            return;
        }
        foreach ([
            'published_by' => $this->string(8)->null(),      // auto | user — кто опубликовал
            'hidden_reason' => $this->string(16)->null(),    // unapproved | staff
            'hidden_info' => $this->string(255)->null(),     // «дата, кто» из истории МИС
            'hidden_at' => $this->integer()->null(),
            'sent_seen_at' => $this->integer()->null(),      // когда воркер видел отправку на почту в журнале МИС
            'removed_at' => $this->integer()->null(),        // удалил сотрудник у нас
            'removed_by' => $this->integer()->null(),
        ] as $col => $type) {
            if ($item->getColumn($col) === null) {
                $this->addColumn('{{%misdoc_item}}', $col, $type);
            }
        }
        // взятые и потом удалённые сотрудником (до этой версии оставались «в карточке»)
        $this->execute("UPDATE {{%misdoc_item}} i JOIN {{%patient_document}} d ON d.id = i.document_id SET i.state = 'removed', i.removed_at = d.deleted_at, i.removed_by = d.deleted_by
WHERE i.state = 'taken' AND d.deleted_at IS NOT NULL AND COALESCE(d.deleted_by, 0) > 0");
        $this->execute("UPDATE {{%misdoc_item}} i JOIN {{%patient_document}} d ON d.id = i.document_id SET i.published_by = i.taken_by WHERE i.state = 'taken' AND d.published = 1");
    }

    public function safeDown()
    {
        foreach (['published_by', 'hidden_reason', 'hidden_info', 'hidden_at', 'sent_seen_at', 'removed_at', 'removed_by'] as $col) {
            if ($this->db->getTableSchema('{{%misdoc_item}}', true)?->getColumn($col) !== null) {
                $this->dropColumn('{{%misdoc_item}}', $col);
            }
        }
        if ($this->db->getTableSchema('{{%misdoc_rule}}', true)?->getColumn('sent') !== null) {
            $this->dropColumn('{{%misdoc_rule}}', 'sent');
        }
    }
}
