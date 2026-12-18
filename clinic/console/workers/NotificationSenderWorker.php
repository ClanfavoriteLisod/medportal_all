<?php

namespace console\workers;

use common\components\email\EmailSender;
use Medportal\Common\I18n\PortalLang;
use Medportal\Sms\Sender;
use common\models\Notification;
use common\models\Patient;
use Yii;
use Medportal\Core\Worker\BaseWorker;

/**
 * Воркер отправки уведомлений пациентам: один на оба канала. Берёт из очереди (таблица notification) сообщения, которым пора уйти,
 * и шлёт каждое своим способом: email — через SMTP клиники, SMS — письмом на email-шлюз брокера (тоже через SMTP клиники). Сбой — повтор
 * с нарастающей паузой (до Notification::MAX_ATTEMPTS попыток), потом статус «не удалось». Канал, выключенный в настройках (sms.enabled /
 * email.enabled) или вне разрешённого времени (NotifyWindow), ждёт: сообщения остаются в очереди, а второй канал при этом работает. Если почта настроена на запись в файл
 * (useFileTransport), сообщение помечается отправленным с предупреждением «наружу не ушло». Отдельная очередь не мешает передаче команд на портал.
 */
class NotificationSenderWorker extends BaseWorker
{
    public $defaultInterval = 10;

    /** @var array<string,string> канал => настройка, включающая его глобально */
    private const SWITCHES = [Notification::EMAIL => 'email.enabled', Notification::SMS => 'sms.enabled'];

    /** Один проход: для каждого включённого канала берёт сообщения, которым пора уйти, и отправляет их. */
    public function tick(): void
    {
        // письма сотрудникам по шагам задач (выгрузка рентгенологу): не ждут окна и не выключаются выключателем писем пациентам
        foreach (Notification::dueTask() as $n) {
            if ($this->stopping()) {
                return;
            }
            $this->deliver($n);
        }
        foreach (self::SWITCHES as $channel => $setting) {
            if (!(bool) Yii::$app->settings->get($setting)) {
                continue; // канал выключен глобально: очередь ждёт
            }
            if (!\common\components\notify\NotifyWindow::open($channel)) {
                continue; // вне разрешённого времени (notify.window_*): очередь ждёт до начала окна
            }
            foreach (Notification::due($channel) as $n) {
                if ($this->stopping()) {
                    return;
                }
                $this->deliver($n);
            }
        }
    }

    private function deliver(Notification $n): void
    {
        $sms = $n->channel === Notification::SMS;
        if ($n->kind === Notification::TASK) { // письмо сотруднику — шаг задачи: письмо собирает вид шага (TaskMail)
            $r = \common\components\notify\TaskMail::deliver($n);
        } elseif ($sms) {
            $r = Sender::send((string) $n->address, (string) $n->text);
        } elseif (str_starts_with((string) $n->kind, 'ready')) { // исследование готово — письмом уходит буклет исследования с гостевой ссылкой (шаблон — модуль «Кабинет пациента»)
            $r = \common\components\cabinet\BookletMail::studyNotice($n)
                ?? ['ok' => false, 'error' => 'буклет исследования не собрать: ссылки на исследование ещё нет (или срок хранения вышел) — повтор позже', 'fileTransport' => false];
        } else {
            $r = EmailSender::send((string) $n->address, (string) $n->subject, (string) $n->text, PortalLang::of((string) Patient::find()->select('language')->where(['id' => $n->patient_id])->scalar()));
        }
        $label = $sms ? 'SMS' : 'email';
        if ($r['ok']) {
            $n->markSent($r['fileTransport'] ? 'ВНИМАНИЕ: почта пишет письма в файл (useFileTransport=true) — наружу не отправлено.' : null);
            fwrite(STDOUT, sprintf("[%s] %s: пациент %d%s%s\n", date('c'), $label, $n->patient_id, $sms ? ', ' . $r['address'] : '', $r['fileTransport'] ? ' (файловый транспорт — не отправлено)' : ''));
            if (($step = $n->taskStepId()) !== null) {
                \common\components\notify\TaskMail::result($step, true, null, $r['fileTransport'] ? 'Почта пишет письма в файл (useFileTransport) — наружу не отправлено.' : '');
            }

            return;
        }
        $final = $n->markAttemptFailed((string) $r['error']);
        if ($final && ($step = $n->taskStepId()) !== null) {
            \common\components\notify\TaskMail::result($step, false, (string) $r['error']);
        }
        fwrite(STDERR, sprintf("[%s] %s: пациент %d — %s%s\n", date('c'), $label, $n->patient_id, $r['error'], $final ? ' (попытки исчерпаны)' : ''));
    }
}
