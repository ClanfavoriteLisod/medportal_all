<?php

use yii\db\Migration;

/**
 * Прежние документы пациента и «Документы из МИС» удалены (spec/DOCUMENTS.md, решение 2026-12-15: делаем заново, переносить нечего —
 * на prod документов нет). Удаляются их таблицы, права misdoc.* и сохранённые настройки document.*, misdoc.* и убранные upload.doc_accept_mode / doc_retention / doc_retention_days / doc_expiry_policy (новые модули
 * объявят свои). Права document.* остаются у ролей: новый пакет documents объявляет те же. Как получать документы из МИС Doctor Eleks —
 * spec/MIS-DOCS.md и код пакета medportal/mis (doctoreleks/…/misdoc), он не удалялся.
 */
class m261215_200001_remove_old_documents extends Migration
{
    private const TABLES = [
        'video_document', 'patient_document_study', 'patient_document_version', 'patient_document',
        'misdoc_item', 'misdoc_log', 'misdoc_rule', 'misdoc_state', 'misdoc_template_seen', 'misdoc_template_set', 'misdoc_template',
    ];

    public function safeUp()
    {
        $this->execute('SET FOREIGN_KEY_CHECKS = 0');
        try {
            foreach (self::TABLES as $t) {
                if ($this->db->getTableSchema('{{%' . $t . '}}', true) !== null) {
                    $this->dropTable('{{%' . $t . '}}');
                }
            }
        } finally {
            $this->execute('SET FOREIGN_KEY_CHECKS = 1');
        }
        if ($this->db->getTableSchema('{{%setting}}', true) !== null) {
            $this->delete('{{%setting}}', ['or', ['like', 'name', 'document.%', false], ['like', 'name', 'misdoc.%', false], ['name' => ['upload.doc_accept_mode', 'upload.doc_retention', 'upload.doc_retention_days', 'upload.doc_expiry_policy']]]); // остальные upload.doc_* (doc_max_mb, doc_max_pages, doc_mode) — живые настройки приёма с портала
        }
        $auth = Yii::$app->authManager ?? null;
        if ($auth !== null && $this->db->getTableSchema($auth->itemTable, true) !== null) {
            foreach (['misdoc.view', 'misdoc.take'] as $name) {
                $p = $auth->getPermission($name);
                if ($p !== null) {
                    $auth->remove($p);
                }
            }
        }
    }

    public function safeDown()
    {
        echo "    Таблицы прежних документов не восстанавливаются (данных в них не было).\n";

        return true;
    }
}
