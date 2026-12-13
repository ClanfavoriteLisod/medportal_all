<?php

declare(strict_types=1);

namespace common\components\export;

use common\components\action\ActionException;
use common\components\export\steps\StudyExportTemplate;
use common\components\tasks\TaskEngine;
use common\components\tasks\TaskRegistry;
use common\components\i18n\Tr;
use common\components\notify\StaffContacts;
use common\components\pacs\PacsDownloadService;
use common\components\pacs\PacsStudyFinder;
use common\components\pacs\PrepareProfile;
use common\components\storage\StorageRegistry;
use common\components\worker\JobLog;
use common\models\PacsDownloadJob;
use common\models\Patient;
use common\models\PatientEvent;
use common\models\PatientMisCard;
use common\models\StudyExport;
use common\models\StudyExportItem;
use common\models\Task;
use common\models\User;
use Yii;

/**
 * Выгрузка исследований для описания (spec/STUDY-EXPORT.md).
 *
 *  create()  — сотрудник отметил исследования пациента: запись выгрузки и задания скачивания PACS с профилем «выгрузка» (PrepareProfile::EXPORT;
 *              скачивание, сжатие и подготовку делают воркеры pacs-download, pacs-compress, pacs-prepare со своими настройками);
 *  tick()    — воркер study-export: все задания готовы → архив (StudyExportArchive) → хранилище «Выгрузка для описания» (FTP в DMZ)
 *              → ссылка (StudyExportLink) → письмо (StudyExportMail); по сроку — удаление с сервера.
 * Здесь — только ход выгрузки и её состояние; упаковка, ссылка и письмо — в своих классах.
 */
final class StudyExportService
{
    public const PURPOSE = 'export';

    /** Начало текста ошибки: на каком шаге сбой (для хода по шагам — StudyExportSteps). */
    public const ERR_PACK = 'Архив: ';
    public const ERR_UPLOAD = 'Выгрузка на сервер: ';

    /**
     * @param string[] $iuids StudyInstanceUID исследований пациента (одна выгрузка — один пациент)
     * @throws ActionException
     */
    public static function create(Patient $patient, array $iuids, int $userId, ?int $recipientId, string $comment = ''): StudyExport
    {
        $iuids = array_values(array_unique(array_filter(array_map('strval', $iuids))));
        if ($iuids === []) {
            throw new ActionException(Yii::t('medadmin', 'Отметьте исследования для выгрузки.'));
        }
        if (StorageRegistry::codeFor(self::PURPOSE) === null) {
            throw new ActionException(Yii::t('medadmin', 'Не настроено хранилище «Выгрузка для описания» (backend → Хранилища → Назначения).'));
        }
        if (!StudyExportLink::configured()) {
            throw new ActionException(Yii::t('medadmin', 'Не заданы адрес скрипта и ключ подписи ссылок (backend → Модули → Выгрузка для описания).'));
        }
        $recipientId = $recipientId ?: $userId;
        $email = StaffContacts::email($recipientId);
        if ($email === null) {
            throw new ActionException(Yii::t('medadmin', 'У получателя нет адреса почты.'));
        }
        // исследования — только этого пациента (по всем его MOID), как в карточке
        $found = PacsStudyFinder::forPatient($patient, PatientMisCard::find()->where(['patient_id' => $patient->id])->all());
        $byIuid = array_column($found['studies'] ?? [], null, 'study_iuid');
        $rows = [];
        foreach ($iuids as $iuid) {
            if (!isset($byIuid[$iuid])) {
                throw new ActionException(Yii::t('medadmin', 'Исследование не найдено в PACS у этого пациента.'));
            }
            $rows[] = $byIuid[$iuid];
        }
        if (self::viaTasks()) {
            return self::createTask($patient, $rows, $userId, $recipientId, $email, $comment);
        }
        $tx = Yii::$app->db->beginTransaction();
        try {
            $e = new StudyExport([
                'patient_id' => $patient->id, 'created_by' => $userId, 'recipient_id' => $recipientId, 'recipient_email' => $email,
                'comment' => mb_substr(trim($comment), 0, 500) ?: null, 'status' => StudyExport::QUEUED, 'attempts' => 0, 'created_at' => time(),
            ]);
            $e->save(false);
            foreach ($rows as $st) {
                $job = PacsDownloadJob::enqueue((string) $st['study_iuid'], (int) $patient->id, $userId, isset($st['server_id']) ? (int) $st['server_id'] : null, $st, PrepareProfile::EXPORT);
                (new StudyExportItem([
                    'export_id' => $e->id, 'study_iuid' => (string) $st['study_iuid'], 'server_id' => isset($st['server_id']) ? (int) $st['server_id'] : null,
                    'job_id' => $job->id, 'pat_id' => mb_substr((string) ($st['pat_id'] ?? ''), 0, 64) ?: null,
                    'study_date' => mb_substr((string) ($st['study_datetime'] ?? ''), 0, 32) ?: null,
                    'modality' => mb_substr(trim((string) ($st['mods_in_study'] ?? '')), 0, 64) ?: null,
                    'description' => mb_substr(trim((string) ($st['study_desc'] ?? '')), 0, 255) ?: null,
                ]))->save(false);
            }
            $tx->commit();
        } catch (\Throwable $ex) {
            $tx->rollBack();
            throw $ex;
        }
        PatientEvent::log((int) $patient->id, 'export', (string) $e->id, 'create', Tr::fmt('выгрузка для описания: {n} иссл., письмо — {to}', ['n' => count($rows), 'to' => $email]));

        return $e;
    }

    /** Выгрузки делаются задачами (пакет medportal/tasks и шаблон study_export подключены). Иначе — прежний путь (задания скачивания). */
    public static function viaTasks(): bool
    {
        return class_exists(TaskEngine::class) && TaskRegistry::template(StudyExportTemplate::KIND) !== null;
    }

    /**
     * Выгрузка задачей (spec/TASKS.md): запись выгрузки (результат) и задача «Выгрузка исследований для рентгенолога» с исследованиями.
     *
     * @param list<array<string,mixed>> $rows строки PACS отмеченных исследований
     */
    private static function createTask(Patient $patient, array $rows, int $userId, int $recipientId, string $email, string $comment): StudyExport
    {
        $tx = Yii::$app->db->beginTransaction();
        try {
            $e = new StudyExport([
                'patient_id' => $patient->id, 'created_by' => $userId, 'recipient_id' => $recipientId, 'recipient_email' => $email,
                'comment' => mb_substr(trim($comment), 0, 500) ?: null, 'status' => StudyExport::QUEUED, 'attempts' => 0, 'created_at' => time(),
            ]);
            $e->save(false);
            $items = [];
            $labels = [];
            foreach ($rows as $st) {
                $it = new StudyExportItem([
                    'export_id' => $e->id, 'study_iuid' => (string) $st['study_iuid'], 'server_id' => isset($st['server_id']) ? (int) $st['server_id'] : null,
                    'job_id' => null, 'pat_id' => mb_substr((string) ($st['pat_id'] ?? ''), 0, 64) ?: null,
                    'study_date' => mb_substr((string) ($st['study_datetime'] ?? ''), 0, 32) ?: null,
                    'modality' => mb_substr(trim((string) ($st['mods_in_study'] ?? '')), 0, 64) ?: null,
                    'description' => mb_substr(trim((string) ($st['study_desc'] ?? '')), 0, 255) ?: null,
                ]);
                $it->save(false);
                $labels[] = $it->line();
                $items[] = [
                    'study_iuid' => (string) $st['study_iuid'], 'pacs_server_id' => isset($st['server_id']) ? (int) $st['server_id'] : null,
                    'units' => isset($st['num_instances']) ? (int) $st['num_instances'] : null, 'label' => $it->line(),
                ];
            }
            $task = TaskEngine::create(StudyExportTemplate::KIND, [
                'patient_id' => (int) $patient->id, 'created_by' => $userId, 'ref_type' => 'study_export', 'ref_id' => (int) $e->id,
                'title' => mb_strimwidth(implode(', ', $labels), 0, 255, '…'),
            ], $items);
            $e->updateAttributes(['task_id' => (int) $task->id]);
            $tx->commit();
        } catch (\Throwable $ex) {
            $tx->rollBack();
            throw $ex;
        }
        PatientEvent::log((int) $patient->id, 'export', (string) $e->id, 'create', Tr::fmt('выгрузка для описания: {n} иссл., письмо — {to}', ['n' => count($rows), 'to' => $email]));

        return $e;
    }

    /**
     * Кому можно отправить письмо: сотрудники с адресом почты и правом выгрузки (первым — текущий).
     *
     * @return array<int,string> id => имя (адрес)
     */
    public static function recipients(int $userId): array
    {
        $ids = array_unique(array_merge([$userId], \common\components\rbac\AccessGroups::roleUserIds('study_export.create')));
        $mails = (new \yii\db\Query())->select(['email', 'user_id'])->from('{{%staff_contact}}')->where(['user_id' => $ids])->andWhere(['<>', 'email', ''])->indexBy('user_id')->column();
        $out = [];
        foreach (User::find()->where(['id' => array_keys($mails)])->all() as $u) {
            $out[(int) $u->id] = $u->getDisplayName() . ' (' . $mails[$u->id] . ')';
        }
        asort($out);
        if (isset($out[$userId])) {
            $out = [$userId => $out[$userId]] + $out;
        }

        return $out;
    }

    /** Повторить выгрузку с ошибкой (задача — шаги с ошибкой; прежний путь — задания скачивания с ошибкой заново). */
    public static function retry(StudyExport $e): void
    {
        if ($e->task_id) {
            $task = $e->task();
            if ($task === null || $task->status !== Task::ERROR) {
                throw new ActionException(Yii::t('medadmin', 'Задача выгрузки уже не в ошибке или удалена.'));
            }
            TaskEngine::retry($task);

            return;
        }
        foreach ($e->items as $it) {
            $job = $it->job;
            if ($job === null || in_array($job->status, [PacsDownloadJob::ERROR, PacsDownloadJob::CANCELLED], true) || ($job->status === PacsDownloadJob::DONE && !self::hasFiles($job))) {
                $new = PacsDownloadJob::enqueue($it->study_iuid, (int) $e->patient_id, (int) $e->created_by, $it->server_id, ['pat_id' => $it->pat_id], PrepareProfile::EXPORT);
                if ($new->id === $job?->id) {
                    $new->requeue();
                }
                $it->updateAttributes(['job_id' => $new->id]);
            }
        }
        $e->updateAttributes(['status' => StudyExport::QUEUED, 'attempts' => 0, 'retry_after' => null, 'error' => null]);
    }

    /** Удалить архив с сервера сейчас (вручную). Задача в работе — отменяется. */
    public static function remove(StudyExport $e, string $status = StudyExport::DELETED): void
    {
        $task = $e->task();
        if ($task !== null && in_array($task->status, [Task::ACTIVE, Task::ERROR], true)) {
            TaskEngine::cancel($task, 'Выгрузку отменили или удалили.');
        }
        if ($e->name !== null && $e->name !== '' && $e->removed_at === null) {
            StorageRegistry::forCode($e->storage_code)->delete((string) $e->name);
        }
        $e->updateAttributes(['status' => $status, 'removed_at' => time()]);
        self::releaseJobs($e);
    }

    /** Отменить выгрузку, которая ещё готовится или упала с ошибкой: задача останавливается, на сервер ничего не уходит. */
    public static function cancel(StudyExport $e): void
    {
        if (!$e->busy() && $e->status !== StudyExport::ERROR) {
            throw new ActionException(Yii::t('medadmin', 'Отменить можно только выгрузку, которая ещё готовится или с ошибкой.'));
        }
        self::remove($e, $e->name !== null && $e->removed_at === null ? StudyExport::DELETED : StudyExport::CANCELLED);
        PatientEvent::log((int) $e->patient_id, 'export', (string) $e->id, 'cancel', Tr::src('выгрузка для описания отменена'));
    }

    /** Отправить письмо ещё раз. */
    public static function resend(StudyExport $e): void
    {
        if ($e->status !== StudyExport::SENT || $e->link === null) {
            throw new ActionException(Yii::t('medadmin', 'Архив ещё не выгружен или уже удалён.'));
        }
        $task = $e->task();
        if ($task !== null && $task->status === Task::ERROR) { // письмо задачи не ушло — повторить шаг письма (очередь уведомлений)
            TaskEngine::retry($task);

            return;
        }
        StudyExportMail::send($e);
    }

    /** Один шаг воркера: удаление по сроку, затем одна выгрузка, у которой всё скачано. Возвращает строку для журнала воркера или null. */
    public static function tick(): ?string
    {
        $old = StudyExport::find()->where(['status' => StudyExport::SENT])->andWhere(['<', 'expires_at', time()])->orderBy(['id' => SORT_ASC])->one();
        if ($old !== null) {
            try {
                self::remove($old, StudyExport::EXPIRED);

                return "выгрузка {$old->id}: удалена с сервера по сроку";
            } catch (\Throwable $ex) {
                $old->updateAttributes(['expires_at' => time() + 3600, 'error' => mb_strimwidth('удаление по сроку: ' . $ex->getMessage(), 0, 1000, '…')]);

                return "выгрузка {$old->id}: не удалось удалить по сроку — {$ex->getMessage()} (повтор через час)";
            }
        }
        foreach (StudyExport::find()->where(['status' => StudyExport::QUEUED, 'task_id' => null])->andWhere(['or', ['retry_after' => null], ['<=', 'retry_after', time()]])->orderBy(['id' => SORT_ASC])->limit(20)->all() as $e) {
            $state = self::jobsState($e);
            if ($state === 'wait') {
                continue;
            }
            if ($state !== 'ready') {
                $e->updateAttributes(['status' => StudyExport::ERROR, 'error' => $state]);

                return "выгрузка {$e->id}: ошибка — $state";
            }

            return "выгрузка {$e->id}: " . self::process($e);
        }

        return null;
    }

    /** Состояние заданий скачивания: ready, wait или текст ошибки. */
    private static function jobsState(StudyExport $e): string
    {
        $wait = false;
        foreach ($e->items as $it) {
            $job = $it->job;
            if ($job === null || $job->status === PacsDownloadJob::CANCELLED) {
                return Tr::src('скачивание исследования отменено') . ' (' . $it->line() . ')';
            }
            if ($job->status === PacsDownloadJob::ERROR) {
                return Tr::src('исследование не скачалось') . ' (' . $it->line() . '): ' . (string) $job->error;
            }
            if ($job->status !== PacsDownloadJob::DONE) {
                $wait = true;
            } elseif (!self::hasFiles($job)) {
                return Tr::src('файлы скачанного исследования уже удалены: «Повторить»') . ' (' . $it->line() . ')';
            }
        }

        return $wait ? 'wait' : 'ready';
    }

    private static function hasFiles(PacsDownloadJob $job): bool
    {
        return $job->dir !== null && $job->dir !== '' && is_dir((string) $job->dir . '/' . PacsDownloadService::DICOM_SUBDIR);
    }

    /** Шаг выгрузки: архив (StudyExportArchive) → хранилище → ссылка (StudyExportLink) → письмо (StudyExportMail). */
    private static function process(StudyExport $e): string
    {
        $settings = Yii::$app->settings;
        $log = '';
        $archive = null;
        $e->updateAttributes(['status' => StudyExport::PACKING, 'attempts' => (int) $e->attempts + 1]);
        try {
            $archive = StudyExportArchive::build($e);
            $log .= $archive->log;

            $e->updateAttributes(['status' => StudyExport::UPLOADING]);
            $code = StorageRegistry::codeFor(self::PURPOSE) ?? throw new \RuntimeException('Не настроено хранилище «Выгрузка для описания».');
            StorageRegistry::forCode($code)->putFile($archive->name, $archive->file);
            $days = max(1, (int) $settings->get('study_export.days'));
            $e->updateAttributes([
                'status' => StudyExport::SENT, 'name' => $archive->name, 'storage_code' => $code, 'size' => $archive->size, 'link' => StudyExportLink::make($archive->name),
                'sent_at' => time(), 'expires_at' => time() + $days * 86400, 'error' => null, 'retry_after' => null,
            ]);
            $log .= "Выгружено в хранилище «{$code}».\n";
            StudyExportMail::send($e);
            $log .= $e->mail_status === 'sent' ? "Письмо: {$e->recipient_email}.\n" : "Письмо не отправлено: {$e->mail_error}\n";
            PatientEvent::log((int) $e->patient_id, 'export', (string) $e->id, 'sent', Tr::fmt('архив для описания выгружен, письмо — {to}', ['to' => (string) $e->recipient_email]));
            self::releaseJobs($e);

            return 'отправлено (' . $archive->name . ')';
        } catch (\Throwable $ex) {
            if ($ex instanceof \common\components\pacs\ArchivePackerException) {
                $log .= $ex->log();
            }
            $max = max(1, (int) $settings->get('pacs.download_attempts'));
            // на каком шаге сбой — видно по началу текста (StudyExportSteps): «Архив: …» или «Выгрузка на сервер: …»
            $err = mb_strimwidth(($e->status === StudyExport::UPLOADING ? self::ERR_UPLOAD : self::ERR_PACK) . $ex->getMessage(), 0, 1000, '…');
            if ((int) $e->attempts < $max) {
                $e->updateAttributes(['status' => StudyExport::QUEUED, 'error' => $err, 'retry_after' => time() + JobLog::retryDelay((int) $e->attempts)]);

                return "сбой, повтор позже — $err";
            }
            $e->updateAttributes(['status' => StudyExport::ERROR, 'error' => $err]);

            return "ошибка — $err";
        } finally {
            $archive !== null ? $archive->cleanup() : StudyExportArchive::cleanupFor($e);
            $e->updateAttributes(['log' => JobLog::limit(trim((string) $e->log . "\n" . date('c') . "\n" . $log))]);
        }
    }

    /** Файлы заданий больше не нужны: другой незавершённой выгрузке они не нужны — удаляются. */
    private static function releaseJobs(StudyExport $e): void
    {
        foreach ($e->items as $it) {
            $job = $it->job;
            if ($job === null || $job->profile !== PrepareProfile::EXPORT) {
                continue;
            }
            $needed = StudyExportItem::find()->alias('i')->innerJoin(['x' => StudyExport::tableName()], 'x.id = i.export_id')
                ->where(['i.job_id' => $job->id, 'x.status' => [StudyExport::QUEUED, StudyExport::PACKING, StudyExport::UPLOADING]])
                ->andWhere(['<>', 'x.id', $e->id])->exists();
            if (!$needed && $job->dir !== null) {
                $job->discardFiles();
                $job->save(false);
            }
        }
    }
}
