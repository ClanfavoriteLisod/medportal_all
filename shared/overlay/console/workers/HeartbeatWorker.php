<?php

namespace console\workers;

use Yii;

/**
 * Пробный воркер этапа 0: раз в интервал пишет в лог «жив». Нужен, чтобы проверить цепочку
 * systemd → worker/run → лог и подхват настроек. Настоящие воркеры (Н-9) добавляются в
 * console/config/workers.php по мере этапов.
 */
class HeartbeatWorker extends BaseWorker
{
    public function tick(): void
    {
        Yii::info('heartbeat ' . date('c'), 'worker');
        fwrite(STDOUT, 'heartbeat ' . date('c') . PHP_EOL);
    }
}
