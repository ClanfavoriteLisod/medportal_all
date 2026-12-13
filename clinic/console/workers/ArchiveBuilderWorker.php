<?php

namespace console\workers;

use common\components\pacs\ArchiveBuilderService;
use common\models\PacsDownloadJob;
use common\models\StudyArchive;
use Yii;

/**
 * Воркер сборки архивов (ТЗ Ар-1…Ар-4): для каждого скачанного и упакованного (DICOM, DICOMDIR, VIEWER.html) исследования создаёт защищённый
 * ZIP с паролем, проверяет его и удаляет папку задания. Работает по одному архиву за проход: упаковка нагружает процессор и диск.
 * Отдельно от скачивания, чтобы их можно было запускать и масштабировать независимо (Н-9).
 */
class ArchiveBuilderWorker extends BaseWorker
{
    protected $needsDataDisk = true;

    public $defaultInterval = 10;

    /** @var bool первый проход после запуска уже был */
    private $booted = false;

    public function tick(): void
    {
        if (!$this->booted) {
            // предыдущий экземпляр воркера остановлен (блокировка воркера единственная): незавершённые упаковки начинаем заново
            StudyArchive::updateAll(['status' => StudyArchive::QUEUED, 'retry_after' => null], ['status' => StudyArchive::RUNNING, 'task_id' => null]);
            $this->booted = true;
        }
        $this->enqueueNew();

        $a = StudyArchive::find()->where(['status' => StudyArchive::QUEUED, 'task_id' => null]) // архивы задач упаковывает шаг archive.pack
            ->andWhere(['or', ['retry_after' => null], ['<=', 'retry_after', time()]])
            ->orderBy(['id' => SORT_ASC])->one();
        if ($a === null) {
            return;
        }
        $status = (new ArchiveBuilderService())->run($a);
        $a->refresh();
        fwrite(STDOUT, sprintf("[%s] архив: задание %d, %s%s%s\n", date('c'), $a->job_id, $status, $a->name ? ' (' . $a->name . '.zip, ' . round(((int) $a->size) / 1048576) . ' МБ)' : '', $a->error ? ' — ' . $a->error : ''));
    }

    /** Скачанные задания без архива → записи архивов в очереди (пароль создаётся здесь и хранится зашифрованным). */
    private function enqueueNew(): void
    {
        $len = (int) Yii::$app->settings->get('archive.password_length');
        $jobs = PacsDownloadJob::find()->alias('j')
            ->where(['j.status' => PacsDownloadJob::DONE, 'j.profile' => \common\components\pacs\PrepareProfile::PORTAL]) // выгрузку для описания упаковывает study-export
            ->andWhere(['not', ['j.dir' => null]])
            ->andWhere(['not exists', StudyArchive::find()->where('{{%study_archive}}.job_id = j.id')])
            ->orderBy(['j.id' => SORT_ASC])->limit(20)->all();
        foreach ($jobs as $job) {
            try {
                StudyArchive::createFor($job, $len);
            } catch (\yii\db\Exception $e) {
                // другой проход уже создал запись архива этого задания (уникальный индекс) — не ошибка
            }
        }
    }
}
