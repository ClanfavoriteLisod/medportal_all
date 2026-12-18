<?php

namespace console\workers;

use Medportal\PortalLink\Sync\PortalSender;
use Medportal\Core\Worker\BaseWorker;

/**
 * Воркер отправки команд на портал (ТЗ Син-4, Н-9): очередь уходит строго по порядку, при отсутствии интернета стоит и повторяет с нарастающей
 * паузой, ничего не теряя. Клиника сама инициирует соединение (исходящее по HTTPS), портал к клинике не обращается.
 */
class PortalSenderWorker extends BaseWorker
{
    public $defaultInterval = 5;

    /** @var string|null последнее выведенное сообщение о блокировке (не повторять одно и то же каждые 5 секунд) */
    private $lastBlocked;

    public function tick(): void
    {
        $r = (new PortalSender())->flush(50);
        if ($r['sent'] > 0 || $r['dead'] > 0) {
            fwrite(STDOUT, sprintf("[%s] портал: отправлено %d, отклонено порталом %d\n", date('c'), $r['sent'], $r['dead']));
        }
        if ($r['blocked'] !== null && $r['blocked'] !== $this->lastBlocked) {
            fwrite(STDERR, sprintf("[%s] портал: очередь стоит — %s\n", date('c'), $r['blocked']));
        }
        $this->lastBlocked = $r['blocked'];
        // шаги задач «Портал» (archive.portal) ждут итога команды — закрыть принятые и отклонённые
        \common\components\archive\steps\ArchivePortalStep::settle();
    }
}
