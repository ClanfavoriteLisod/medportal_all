<?php

namespace console\workers;

use common\components\sync\PortalEvents;
use Medportal\Core\Worker\BaseWorker;

/**
 * Воркер portal-fetch: клиника сама забирает с портала события пациентов — скачал архив, открыл документ, попросил «Підготувати образ» (Син-13).
 * Портал клинику не вызывает. Нужен для сроков хранения «от первого скачивания», варианта «продлить, если не скачано» и кнопки «заново».
 */
class PortalFetchWorker extends BaseWorker
{
    public $defaultInterval = 30;

    public function tick(): void
    {
        if (!PortalEvents::enabled()) {
            return;
        }
        $n = PortalEvents::pull();
        if ($n > 0) {
            fwrite(STDOUT, sprintf("[%s] событий портала обработано: %d\n", date('c'), $n));
        }
    }
}
