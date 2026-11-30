<?php

namespace console\workers;

use common\components\pacs\ArchiveUploadService;
use common\models\StudyArchive;

/**
 * Воркер выгрузки готовых архивов в хранилище «данные» (ТЗ О-2): по одному архиву за проход (канал в интернет общий и не резиновый).
 * Отдельный от сборки архивов (Н-9): если интернет пропал, архивы продолжают собираться и ждут выгрузки; воркер повторяет с нарастающей паузой.
 */
class ArchiveUploadWorker extends BaseWorker
{
    protected $needsDataDisk = true;

    public $defaultInterval = 10;

    /** @var bool */
    private $booted = false;

    public function tick(): void
    {
        if (!$this->booted) {
            // предыдущий экземпляр воркера остановлен (блокировка воркера единственная): прерванные выгрузки начинаем заново
            StudyArchive::updateAll(['upload_status' => StudyArchive::UP_PENDING, 'upload_retry_after' => null], ['upload_status' => StudyArchive::UP_RUNNING]);
            $this->booted = true;
        }
        $a = StudyArchive::find()
            ->where(['status' => StudyArchive::READY, 'upload_status' => StudyArchive::UP_PENDING])
            ->andWhere(['or', ['upload_retry_after' => null], ['<=', 'upload_retry_after', time()]])
            ->orderBy(['id' => SORT_ASC])->one();
        if ($a === null) {
            return;
        }
        $status = (new ArchiveUploadService())->run($a);
        $a->refresh();
        fwrite(STDOUT, sprintf("[%s] выгрузка: задание %d, %s%s%s\n", date('c'), $a->job_id, $status, $a->storage_key ? ' (' . $a->storage_key . ')' : '', $a->upload_error ? ' — ' . $a->upload_error : ''));
    }
}
