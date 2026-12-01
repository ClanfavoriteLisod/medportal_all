<?php

declare(strict_types=1);

namespace common\components\worker;

use common\models\PacsDownloadJob;
use common\models\PortalOutbox;
use common\models\StudyArchive;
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
            'pacs-download' => match ($status) {
                PacsDownloadJob::QUEUED => [self::CANCEL],
                PacsDownloadJob::ERROR, PacsDownloadJob::CANCELLED => [self::RETRY],
                default => [],
            },
            'pacs-compress' => match ($status) {
                PacsDownloadJob::DOWNLOADED, PacsDownloadJob::COMPRESSING => [self::CANCEL],
                PacsDownloadJob::ERROR, PacsDownloadJob::CANCELLED => [self::RETRY],
                default => [],
            },
            'pacs-prepare' => match ($status) {
                PacsDownloadJob::COMPRESSED, PacsDownloadJob::PREPARING => [self::CANCEL],
                PacsDownloadJob::ERROR, PacsDownloadJob::CANCELLED => [self::RETRY],
                default => [],
            },
            'archive-builder', 'archive-upload' => $status === 'error' ? [self::RETRY] : [],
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
            'upload-intake' => in_array($status, ['stuck', 'failed'], true) ? [self::RETRY] : [],
            default => [],
        };
        $out = [];
        foreach ($ops as $op) {
            [$label, $class, $confirm] = self::LABELS[$op];
            if ($worker === 'portal-sender' && $op === self::RETRY && $type === 'cabinet.delete') {
                $confirm = 'Повторить удаление кабинета? Если кабинет с тех пор создан заново, он будет удалён вместе с исследованиями и документами на портале.';
            } elseif ($worker === 'portal-sender' && $op === self::RETRY) {
                $confirm = 'Отправить команду повторно? Если позже ушла более свежая команда по тому же объекту, старая её перезапишет.';
            } elseif ($worker === 'pacs-compress' && $op === self::CANCEL && $status === PacsDownloadJob::COMPRESSING) {
                $confirm = 'Остановить сжатие? Скачанные файлы останутся, задание получит статус «отменено».';
            } elseif ($worker === 'pacs-prepare' && $op === self::CANCEL && $status === PacsDownloadJob::PREPARING) {
                $confirm = 'Остановить подготовку просмотра? Скачанные и сжатые файлы останутся, «Повторить» продолжит с подготовки.';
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
            'pacs-download', 'pacs-compress', 'pacs-prepare' => self::downloadJob($worker, $id, $op),
            'archive-builder' => self::archive($id, $op, false),
            'archive-upload' => self::archive($id, $op, true),
            'portal-sender' => self::outbox($id, $op),
            'notification-sender' => self::notification($id, $op),
            'upload-intake' => self::upload($id, $op),
            default => throw new \RuntimeException('Для этого воркера действий нет.'),
        };
    }

    private static function downloadJob(string $worker, int $id, string $op): string
    {
        $job = PacsDownloadJob::findOne($id) ?? throw new \RuntimeException('Задание #' . $id . ' не найдено.');
        $allowed = array_map(static fn (array $a): string => $a[0], self::actions($worker, (string) $job->status));
        if (!in_array($op, $allowed, true)) {
            throw new \RuntimeException('Задание #' . $id . ' уже изменилось (' . (PacsDownloadJob::statusLabels()[$job->status] ?? $job->status) . '): действие недоступно.');
        }
        if ($op === self::CANCEL) {
            $job->status = PacsDownloadJob::CANCELLED;
            $job->save(false); // воркер сжатия проверяет статус и останавливается сам
            return 'Задание #' . $id . ' отменено.';
        }
        $job->requeue();

        return 'Задание #' . $id . ' снова в очереди.';
    }

    private static function archive(int $id, string $op, bool $upload): string
    {
        $a = StudyArchive::findOne($id) ?? throw new \RuntimeException('Архив #' . $id . ' не найден.');
        if ($op !== self::RETRY) {
            throw new \RuntimeException('Для архива доступно только «Повторить».');
        }
        if ($upload) {
            if ($a->status !== StudyArchive::READY || $a->upload_status !== StudyArchive::UP_ERROR) {
                throw new \RuntimeException('Выгрузка архива #' . $id . ' уже изменилась: повторять нечего.');
            }
            $a->upload_status = StudyArchive::UP_PENDING;
            $a->upload_attempts = 0;
            $a->upload_retry_after = null;
            $a->upload_error = null;
            $a->save(false);

            return 'Выгрузка архива #' . $id . ' снова в очереди.';
        }
        if ($a->status !== StudyArchive::ERROR) {
            throw new \RuntimeException('Упаковка архива #' . $id . ' уже изменилась: повторять нечего.');
        }
        $a->status = StudyArchive::QUEUED;
        $a->attempts = 0;
        $a->retry_after = null;
        $a->error = null;
        $a->save(false);

        return 'Упаковка архива #' . $id . ' снова в очереди.';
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
        $u = \common\models\PatientUpload::findOne($id) ?? throw new \RuntimeException('Отправка #' . $id . ' не найдена.');
        $stuck = in_array($u->status, [\common\components\upload\UploadStatus::UPLOADED, \common\components\upload\UploadStatus::CHECKING], true);
        $failed = $u->status === \common\components\upload\UploadStatus::FAILED && (string) $u->storage_key !== '';
        if ($op !== self::RETRY || !($stuck || $failed)) {
            throw new \RuntimeException('Отправка #' . $id . ' уже изменилась: действие недоступно.');
        }
        $u->status = \common\components\upload\UploadStatus::CHECKING;
        $u->attempts = 0;
        $u->retry_after = null;
        $u->reason = null;
        $u->patient_reason = null;
        $u->result_sent = 0; // портал узнает, что проверка снова идёт, а потом получит итог
        $u->updated_at = time();
        $u->save(false);

        return 'Отправка #' . $id . ' поставлена на проверку: воркер возьмёт её в ближайший проход.';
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
