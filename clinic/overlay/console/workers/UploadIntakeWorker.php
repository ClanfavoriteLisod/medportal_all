<?php

namespace console\workers;

use common\components\upload\UploadIntake;
use Yii;

/**
 * Воркер upload-intake: приём отправок пациентов (исследования ZIP и документы) — клиника сама забирает их с портала (портал ничего не инициирует),
 * проверяет файл (защита от zip-бомб, DICOM, дубликаты), передаёт на решение медадмину и сообщает порталу состояния. За проход — одна проверка файла
 * (она может быть долгой); остальное — быстро. Выключено настройкой upload.enabled.
 */
class UploadIntakeWorker extends BaseWorker
{
    protected $needsDataDisk = true;

    public $defaultInterval = 30;

    public function tick(): void
    {
        if (!UploadIntake::enabled()) {
            return;
        }
        $new = UploadIntake::pull();
        if ($new > 0) {
            fwrite(STDOUT, sprintf("[%s] новых отправок с портала: %d\n", date('c'), $new));
        }
        for ($i = 0; $i < 5; $i++) { // несколько файлов за проход, пока есть работа; один тяжёлый не держит остальные дольше интервала
            $done = UploadIntake::processNext();
            if ($done === null) {
                break;
            }
            fwrite(STDOUT, '[' . date('c') . '] ' . $done . "\n");
        }
        UploadIntake::expire();
        $sent = UploadIntake::pushResults();
        if ($sent > 0) {
            fwrite(STDOUT, sprintf("[%s] состояний передано порталу: %d\n", date('c'), $sent));
        }
    }
}
