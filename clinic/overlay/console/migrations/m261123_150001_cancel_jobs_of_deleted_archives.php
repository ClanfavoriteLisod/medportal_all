<?php

use yii\db\Migration;

/**
 * Удаление кабинета пациента стирало файлы архивов, но задание PACS оставалось «выполнено»: повторное подтверждение исследования
 * находило такое задание и ничего не скачивало. Здесь задания, у которых архив уже стёрт вместе с кабинетом (и нового архива нет), отменяются
 * (дальше это делает сам CabinetService::delete).
 */
class m261123_150001_cancel_jobs_of_deleted_archives extends Migration
{
    public function safeUp()
    {
        $this->execute("UPDATE {{%pacs_download_job}} j
            SET j.status = 'cancelled', j.error = 'кабинет удалён'
            WHERE j.status = 'done'
              AND EXISTS (SELECT 1 FROM {{%study_archive}} a WHERE a.job_id = j.id AND a.retention_state = 'deleted')
              AND NOT EXISTS (SELECT 1 FROM {{%study_archive}} b WHERE b.study_iuid = j.study_iuid AND b.patient_id = j.patient_id
                              AND (b.retention_state IS NULL OR b.retention_state <> 'deleted'))");
    }

    public function safeDown()
    {
        return true;
    }
}
