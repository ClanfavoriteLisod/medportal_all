<?php

declare(strict_types=1);

namespace common\components\worker;

use Medportal\PortalLink\Models\PortalOutbox;
use Yii;

/**
 * Ручные действия оператора над заданиями на странице «Воркеры»: отменить, повторить, убрать из очереди.
 * Какие действия доступны заданию, решает actions() (по статусу), применяет их apply() — с повторной проверкой статуса,
 * потому что за время между показом кнопки и нажатием воркер мог сменить состояние. PACS и данные пациентов не затрагиваются.
 */
final class WorkerJobs
{
    public const RETRY = 'retry';
    public const CANCEL = 'cancel';
    public const REMOVE = 'remove';

    /** Подписи действий и предупреждение перед ними (confirm) — для кнопок. */
    private const LABELS = [
        self::RETRY => ['Повторить', 'btn-outline-primary', null],
        self::CANCEL => ['Отменить', 'btn-outline-danger', 'Отменить задание?'],
        self::REMOVE => ['Убрать', 'btn-outline-secondary', 'Убрать команду из очереди? Портал её не получит.'],
    ];

    /**
     * Действия, доступные заданию воркера в данном статусе.
     *
     * @return array<int,array{0:string,1:string,2:string,3:?string}> [операция, подпись, css-класс кнопки, текст подтверждения]
     */
    public static function actions(string $worker, string $status, ?string $type = null): array
    {
        $ops = match ($worker) {
            'portal-sender' => match ($status) {
                PortalOutbox::QUEUED => [self::REMOVE],
                PortalOutbox::DEAD => [self::RETRY, self::REMOVE],
                default => [],
            },
            'notification-sender' => match ($status) {
                'queued' => [self::CANCEL],
                'failed' => [self::RETRY],
                default => [],
            },
            // 'stuck' — проверка не удалась (сбой клиники) и ждёт повтора; 'failed' с файлом — «Повторить» проверку заново
            'portal-intake' => in_array($status, ['stuck', 'failed'], true) ? [self::RETRY] : [],
            default => [],
        };
        $out = [];
        foreach ($ops as $op) {
            [$label, $class, $confirm] = self::LABELS[$op];
            if ($worker === 'portal-sender' && $op === self::RETRY && $type === 'cabinet.delete') {
                $confirm = 'Повторить удаление кабинета? Если кабинет с тех пор создан заново, он будет удалён вместе с исследованиями и документами на портале.';
            } elseif ($worker === 'portal-sender' && $op === self::RETRY) {
                $confirm = 'Отправить команду повторно? Если позже ушла более свежая команда по тому же объекту, старая её перезапишет.';
            }
            $out[] = [$op, $label, $class, $confirm];
        }

        return $out;
    }

    /**
     * Применяет действие. Возвращает сообщение для оператора.
     *
     * @throws \RuntimeException действие недоступно (задание сменило состояние, неизвестная операция)
     */
    public static function apply(string $worker, int $id, string $op): string
    {
        return match ($worker) {
            'portal-sender' => self::outbox($id, $op),
            'notification-sender' => self::notification($id, $op),
            'portal-intake' => self::upload($id, $op),
            default => throw new \RuntimeException('Для этого воркера действий нет.'),
        };
    }

    private static function outbox(int $id, string $op): string
    {
        $o = PortalOutbox::findOne($id) ?? throw new \RuntimeException('Команда #' . $id . ' не найдена.');
        $allowed = array_map(static fn (array $a): string => $a[0], self::actions('portal-sender', (string) $o->status));
        if (!in_array($op, $allowed, true)) {
            throw new \RuntimeException('Команда #' . $id . ' уже изменилась (' . (PortalOutbox::statusLabels()[$o->status] ?? $o->status) . '): действие недоступно.');
        }
        if ($op === self::REMOVE) {
            $o->delete();

            return 'Команда #' . $id . ' убрана из очереди.';
        }
        $o->status = PortalOutbox::QUEUED;
        $o->attempts = 0;
        $o->retry_after = null;
        $o->error = null;
        $o->save(false);

        return 'Команда #' . $id . ' снова в очереди на отправку.';
    }

    /** Повторить проверку присланного пациентом файла сразу (не ждать паузы) или заново, если проверка закончилась ошибкой и файл ещё в буфере. */
    private static function upload(int $id, string $op): string
    {
        $u = \Medportal\PortalIntake\File\Models\IntakeFile::findOne($id) ?? throw new \RuntimeException('Отправка #' . $id . ' не найдена.');
        $stuck = in_array($u->status, [\common\components\upload\UploadStatus::UPLOADED, \common\components\upload\UploadStatus::CHECKING], true);
        $failed = $u->status === \common\components\upload\UploadStatus::FAILED && (string) $u->storage_key !== '';
        if ($op !== self::RETRY || !($stuck || $failed)) {
            throw new \RuntimeException('Отправка #' . $id . ' уже изменилась: действие недоступно.');
        }
        $u->status = \common\components\upload\UploadStatus::CHECKING;
        $u->attempts = 0;
        $u->error = null;
        $u->reason = null;
        $u->patient_reason = null;
        $u->result_sent = 0; // портал узнает, что проверка снова идёт, а потом получит итог
        $u->updated_at = time();
        $u->save(false);
        $task = \Medportal\PortalIntake\File\Tasks::start($u);

        return 'Отправка #' . $id . ' поставлена на проверку заново: задача #' . $task->id . '.';
    }

    private static function notification(int $id, string $op): string
    {
        $n = \common\models\Notification::findOne($id) ?? throw new \RuntimeException('Уведомление #' . $id . ' не найдено.');
        $name = ($n->channel === \common\models\Notification::SMS ? 'SMS' : 'Письмо') . ' #' . $id;
        $allowed = array_map(static fn (array $a): string => $a[0], self::actions('notification-sender', (string) $n->status));
        if (!in_array($op, $allowed, true)) {
            throw new \RuntimeException($name . ' уже изменилось: действие недоступно.');
        }
        if ($op === self::CANCEL) {
            $n->cancel();

            return $name . ' отменено.';
        }
        $n->requeue();

        return $name . ' снова в очереди.';
    }
}
