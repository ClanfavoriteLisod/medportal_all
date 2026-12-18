<?php

namespace console\workers;

use common\components\health\SystemMetrics;
use Yii;
use Medportal\Core\Worker\BaseWorker;

/**
 * Следит за сервером: диски (системный, диск данных, каталоги PACS), память, подкачка, нагрузка. Раз в минуту пишет снимок
 * (runtime/system-metrics.json) для панели управления и отмечает в журнале подключение и отключение диска данных.
 * О проблемах сотрудникам IT сообщает воркер staff-notifier.
 */
class SystemMonitorWorker extends BaseWorker
{
    public $defaultInterval = 60;

    /** @var bool|null диск данных был подключён на прошлом проходе */
    private $wasMounted;

    public function tick(): void
    {
        $d = SystemMetrics::write();
        $mounted = (bool) $d['data']['mounted'];
        if ($this->wasMounted !== null && $mounted !== $this->wasMounted) {
            $msg = $mounted ? 'Диск данных подключён: ' . $d['data']['path'] : 'Диск данных отключён: ' . $d['data']['path'];
            Yii::warning($msg, 'worker');
            fwrite(STDOUT, $msg . PHP_EOL);
        }
        $this->wasMounted = $mounted;
    }
}
