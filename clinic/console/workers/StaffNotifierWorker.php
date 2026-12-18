<?php

namespace console\workers;

use common\components\notify\StaffContacts;
use common\components\notify\StaffMailer;
use common\components\notify\StaffMonitor;
use Yii;
use Medportal\Core\Worker\BaseWorker;

/**
 * Воркер staff-notifier: уведомления сотрудникам. На каждом проходе — проверки для IT (StaffMonitor), отправка писем (StaffMailer);
 * раз в сутки — обновление почты сотрудников из LDAP и очистка старых уведомлений.
 */
class StaffNotifierWorker extends BaseWorker
{
    public $defaultInterval = 60;

    private int $lastDaily = 0;

    public function tick(): void
    {
        $made = StaffMonitor::run();
        $sent = StaffMailer::sendQueued();
        if (time() - $this->lastDaily >= 86400) {
            $this->lastDaily = time();
            try {
                $upd = StaffContacts::refreshStale();
                $del = StaffMonitor::cleanup();
                fwrite(STDOUT, sprintf("[%s] почта из LDAP обновлена: %d, старых уведомлений удалено: %d\n", date('c'), $upd, $del));
            } catch (\Throwable $e) {
                Yii::warning('Суточные дела staff-notifier: ' . $e->getMessage(), 'notify');
            }
        }
        if ($made + $sent > 0) {
            fwrite(STDOUT, sprintf("[%s] уведомлений IT создано: %d, писем отправлено: %d\n", date('c'), $made, $sent));
        }
    }
}
