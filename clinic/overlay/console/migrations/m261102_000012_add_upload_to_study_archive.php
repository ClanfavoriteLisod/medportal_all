<?php

use yii\db\Migration;

/**
 * Выгрузка готового архива в хранилище «данные» (S3 или локальное; ТЗ О-2, Син-7, О-5): ключ объекта, контрольная сумма, статус выгрузки,
 * срок хранения копии в хранилище. Уже готовые архивы получают статус «ожидает выгрузки».
 */
class m261102_000012_add_upload_to_study_archive extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120'); // чужая открытая транзакция не должна вешать миграцию навсегда
        $table = $this->db->getTableSchema('{{%study_archive}}', true);
        $add = function (string $name, $type) use ($table) {
            if (!isset($table->columns[$name])) {
                $this->addColumn('{{%study_archive}}', $name, $type);
            }
        };
        $add('storage_key', $this->string(255)->null());
        $add('sha256', $this->string(64)->null());
        $add('upload_status', $this->string(16)->notNull()->defaultValue('pending')); // pending | uploading | uploaded | error
        $add('upload_attempts', $this->integer()->notNull()->defaultValue(0));
        $add('upload_retry_after', $this->integer()->null());
        $add('upload_error', $this->text()->null());
        $add('uploaded_at', $this->integer()->null());
        $add('expires_at', $this->integer()->null());      // конец срока хранения копии в хранилище (null — бессрочно или ещё не начался)
        $add('local_deleted', $this->boolean()->notNull()->defaultValue(0));
        $this->createIndex('ix-study_archive-upload', '{{%study_archive}}', ['status', 'upload_status', 'upload_retry_after']);
    }

    public function safeDown()
    {
        $this->dropIndex('ix-study_archive-upload', '{{%study_archive}}');
        foreach (['local_deleted', 'expires_at', 'uploaded_at', 'upload_error', 'upload_retry_after', 'upload_attempts', 'upload_status', 'sha256', 'storage_key'] as $c) {
            $this->dropColumn('{{%study_archive}}', $c);
        }
    }
}
