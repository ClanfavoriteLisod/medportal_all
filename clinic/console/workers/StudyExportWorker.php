<?php

namespace console\workers;

use common\components\export\StudyExportService;

/**
 * Выгрузка для описания (spec/STUDY-EXPORT.md): когда все исследования выгрузки скачаны и подготовлены (задания PACS с профилем «выгрузка») —
 * один архив без пароля → хранилище «Выгрузка для описания» (FTP в DMZ) → письмо со ссылкой; по сроку — удаление с сервера.
 */
class StudyExportWorker extends BaseWorker
{
    protected $needsDataDisk = true;

    public $defaultInterval = 10;

    public function tick(): void
    {
        $line = StudyExportService::tick();
        if ($line !== null) {
            fwrite(STDOUT, sprintf("[%s] %s\n", date('c'), $line));
        }
    }
}
