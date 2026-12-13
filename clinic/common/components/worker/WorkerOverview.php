<?php

declare(strict_types=1);

namespace common\components\worker;

use common\models\Branch;
use common\models\MisImportState;
use common\models\PacsDownloadJob;
use common\models\PacsReceiver;
use common\models\PatientMisCard;
use common\models\PortalOutbox;
use common\models\StudyArchive;
use Yii;

/**
 * Данные для страницы «Воркеры и очереди»: что за воркер, жив ли он и что у него в очереди (счётчики и «проблемные» задания). Только чтение.
 */
final class WorkerOverview
{
    /** Сколько последних заданий воркера показывать на странице по умолчанию (остальные — в «История»). */
    public const PREVIEW = 5;

    /** Воркеры системы: имя => [название, что делает, юнит systemd]. */
    public static function catalog(): array
    {
        return [
            'mis-import' => ['Импорт из МИС', 'Читает карточки пациентов и сотрудников подразделений из МИС, сливает дубли, назначает ответственных администраторов.'],
            'pacs-download' => ['Скачивание из PACS', 'Переносит подтверждённые исследования из PACS (C-MOVE) на сервер клиники, до нескольких загрузок одновременно.'],
            'pacs-compress' => ['Сжатие снимков', 'Сжимает скачанные снимки без потерь (JPEG 2000, JPEG-LS или RLE — по настройке) отдельно от скачивания; ход виден по числу обработанных файлов. Если сжатие выключено, этап пропускается.'],
            'pacs-prepare' => ['Подготовка просмотра', 'Создаёт DICOMDIR, рисует кадры JPEG для браузерного просмотрщика и кладёт программы просмотра; ход виден по числу кадров.'],
            'archive-builder' => ['Упаковка архивов', 'Пакует подготовленное исследование в ZIP с паролем и проверяет архив.'],
            'archive-upload' => ['Выгрузка в хранилище', 'Загружает готовые архивы в S3 и сообщает порталу, что архив готов.'],
            'portal-sender' => ['Передача на портал', 'Отправляет порталу очередь команд (пациенты, пароли, исследования, документы) строго по порядку.'],
            'notification-sender' => ['Уведомления пациентам', 'Отправляет SMS (письмом на email-шлюз брокера) и email (SMTP клиники), когда на портале появилось новое. Один воркер на оба канала.'],
            'upload-intake' => ['Приём от пациентов', 'Забирает с портала присланные пациентами исследования (ZIP) и документы, проверяет файлы (zip-бомбы, DICOM, дубликаты), передаёт на решение медадмину и сообщает порталу состояние.'],
            'retention' => ['Сроки хранения', 'Проверяет сроки хранения архивов и документов и по настройке продлевает, скрывает или удаляет их, сообщая порталу; всё пишет в журнал аудита.'],
            'portal-fetch' => ['События портала', 'Сама забирает с портала, что сделал пациент: скачал архив, открыл документ, попросил «Підготувати образ» (портал клинику не вызывает).'],
            'live-hub' => ['Живые обновления (SSE)', 'Держит потоки событий для страниц мед.администратора и backend: ход подготовки исследований приходит сам, без постоянных запросов браузера. Следит за базой только пока кто-то подписан; нужен ProxyPass /live/ в Apache (docs/LIVE.md); отдельного выключателя нет.'],
            'video-copy' => ['Видео: копирование', 'Копирует привязанную запись процедуры из общей папки кабинета на диск данных клиники (исходник не меняется).'],
            'video-prepare' => ['Видео: подготовка', 'Готовит запись для браузера (ffmpeg): переносит дорожки в MP4 или перекодирует в H.264, убирает звук по просьбе, делает обложку.'],
            'video-upload' => ['Видео: выгрузка', 'Выгружает готовое видео и обложку в хранилище «Видео процедур»; убирает с сервера и из облака удалённые записи.'],
            'study-export' => ['Выгрузка для описания', 'Собирает архив исследований для рентгенолога, когда все исследования скачаны, кладёт его на FTP-сервер в DMZ, отправляет письмо со ссылкой; удаляет архивы по сроку.'],
            'misdoc-sync' => ['Документы из МИС', 'Берёт документы из МИС в карточки по правилам автозабора (настройка misdoc.auto), обновляет взятые при изменении в МИС и убирает удалённые и закрытые в МИС.'],
            'staff-notifier' => ['Уведомления сотрудникам', 'Следит за системой (воркеры, PACS, хранилища, портал, МИС, LDAP, диск, сроки) и пишет IT; отправляет сотрудникам письма об уведомлениях; обновляет их почту из LDAP.'],
            'system-monitor' => ['Мониторинг сервера', 'Раз в минуту замеряет диски (системный и диск данных), память, подкачку и нагрузку для панели управления; отмечает подключение и отключение диска данных.', 'system-monitor'],
            'heartbeat' => ['Проверочный', 'Пробный воркер: пишет в журнал «жив». Нужен только для проверки окружения.'],
        ] + self::taskWorkers();
    }

    /**
     * Воркеры очередей задач (пакет medportal/tasks): их объявляет модуль «Задачи» по зарегистрированным шагам — task-pacs, task-ftp…
     *
     * @return array<string,array{0:string,1:string}>
     */
    public static function taskWorkers(): array
    {
        if (!class_exists(\common\modules\tasks\TasksModule::class)) {
            return [];
        }
        $kinds = [];
        foreach (\common\components\tasks\TaskRegistry::steps() as $kind => $_) {
            $step = \common\components\tasks\TaskRegistry::step((string) $kind);
            if ($step !== null && !$step instanceof \common\components\tasks\TaskHandoffStep) {
                $kinds[$step->queue()][] = $step->title();
            }
        }
        $out = [];
        foreach ((new \common\modules\tasks\TasksModule())->workerDefinitions() as $name => $def) {
            $queue = (string) $def['queue'];
            $out[$name] = [
                'Задачи: ' . mb_strtolower(\common\modules\tasks\TasksModule::QUEUES[$queue] ?? $queue),
                'Выполняет шаги задач очереди «' . $queue . '»: ' . implode(', ', array_unique($kinds[$queue] ?? [])) . '. Каждый шаг — отдельный процесс, одновременно — до tasks.threads_' . $queue . '. Задачи целиком — backend → «Задачи обработки».',
            ];
        }

        return $out;
    }

    /** Счётчики и текущие шаги очереди задач для страницы. */
    private static function taskQueue(string $queue, int $now): array
    {
        $c = [];
        foreach ((new \yii\db\Query())->select(['status', 'n' => 'COUNT(*)'])->from('{{%task_step}}')->where(['queue' => $queue])->groupBy('status')->all() as $r) {
            $c[(string) $r['status']] = (int) $r['n'];
        }
        $items = [];
        $steps = \common\models\TaskStepRecord::find()->where(['queue' => $queue])
            ->andWhere(['or', ['status' => [\common\models\TaskStepRecord::RUNNING, \common\models\TaskStepRecord::QUEUED, \common\models\TaskStepRecord::ERROR]], ['>', 'finished_at', $now - 3600]])
            ->orderBy(['id' => SORT_DESC])->limit(self::PREVIEW)->with(['item', 'task'])->all();
        foreach ($steps as $s) {
            $title = \common\components\tasks\TaskRegistry::stepTitle((string) $s->kind);
            $object = 'Задача #' . $s->task_id . ' · ' . $title . ($s->item !== null ? ' · ' . $s->item->label : '');
            $tone = $s->statusTone();
            $detail = ($s->units_total ? (int) $s->units_done . ' из ' . (int) $s->units_total : '') . ((string) $s->note !== '' ? ' ' . $s->note : '') . ($s->attempts > 1 ? ' · попытка ' . (int) $s->attempts : '');
            $items[] = self::item('#' . $s->id, $object, \common\models\TaskStepRecord::statusLabels()[$s->status] ?? $s->status, $tone, trim($detail),
                $s->started_at ? (int) $s->started_at : null, $s->finished_at ? (int) $s->finished_at : null, $s->status === \common\models\TaskStepRecord::RUNNING ? $s->percent() : ($s->status === \common\models\TaskStepRecord::DONE ? 100 : null),
                $s->status === \common\models\TaskStepRecord::ERROR || ($s->status === \common\models\TaskStepRecord::QUEUED && (string) $s->error !== '') ? (string) $s->error : null);
        }

        return ['counts' => [['в очереди', $c['queued'] ?? 0, 'info'], ['выполняется', $c['running'] ?? 0, 'primary'], ['готово', $c['done'] ?? 0, 'success'], ['ошибка', $c['error'] ?? 0, 'danger']], 'items' => $items, 'note' => null];
    }

    /** @return array<string,array<string,mixed>> имя воркера => строка worker_state */
    public static function states(): array
    {
        $out = [];
        foreach ((new \yii\db\Query())->from('{{%worker_state}}')->all() as $row) {
            $out[(string) $row['name']] = $row;
        }

        return $out;
    }

    /** @return array<string,int> статус => число */
    private static function counts(string $class, string $column, array $where = []): array
    {
        $rows = $class::find()->select([$column, 'n' => 'COUNT(*)'])->where($where)->groupBy($column)->asArray()->all();
        $out = [];
        foreach ($rows as $r) {
            $out[(string) $r[$column]] = (int) $r['n'];
        }

        return $out;
    }

    /**
     * Очереди по воркерам: имя воркера => ['counts' => [[подпись, число, тон]...], 'items' => проблемные и текущие задания].
     *
     * @return array<string,array{counts:array,items:array}>
     */
    public static function queues(?int $now = null): array
    {
        $now ??= time();
        $db = Yii::$app->db;
        $q = [];

        // ---- скачивание из PACS
        $c = self::counts(PacsDownloadJob::class, 'status');
        $items = [];
        $receivers = [];
        $receiverName = [];
        $serverName = \yii\helpers\ArrayHelper::map(\common\models\PacsServer::allOrdered(), 'id', 'name');
        $multi = count($serverName) > 1; // при нескольких серверах приёмник показываем с названием сервера
        foreach (PacsReceiver::find()->orderBy(['server_id' => SORT_ASC, 'id' => SORT_ASC])->all() as $r) {
            $label = ($multi && isset($serverName[(int) $r->server_id]) ? $serverName[(int) $r->server_id] . ': ' : '') . $r->aet . ':' . $r->port;
            $receiverName[(int) $r->id] = $label;
            $receivers[] = ['name' => $label, 'active' => (bool) $r->active, 'job' => $r->busy_job_id !== null ? (int) $r->busy_job_id : null, 'since' => $r->locked_at !== null ? (int) $r->locked_at : null];
        }
        $items = WorkerJobList::page('pacs-download', self::PREVIEW, 0, 'all', $now)['items'];
        $downloadErrors = (int) PacsDownloadJob::find()->where(['status' => PacsDownloadJob::ERROR, 'compress_attempts' => 0, 'prepare_attempts' => 0])->count();
        $q['pacs-download'] = ['counts' => [['в очереди', $c['queued'] ?? 0, 'info'], ['загружается', $c['running'] ?? 0, 'primary'], ['загружено', ($c['done'] ?? 0) + ($c['downloaded'] ?? 0) + ($c['compressing'] ?? 0) + ($c['compressed'] ?? 0) + ($c['preparing'] ?? 0), 'success'], ['ошибка', $downloadErrors, 'danger']], 'items' => $items, 'receivers' => $receivers];

        // ---- сжатие снимков
        $compressErrors = (int) PacsDownloadJob::find()->where(['status' => PacsDownloadJob::ERROR, 'prepare_attempts' => 0])->andWhere(['>', 'compress_attempts', 0])->count();
        $passedCompress = PacsDownloadJob::find()->where(['status' => [PacsDownloadJob::COMPRESSED, PacsDownloadJob::PREPARING, PacsDownloadJob::DONE]])->andWhere(['is not', 'compress_started_at', null]);
        $compressDone = (int) (clone $passedCompress)->count();
        $items = WorkerJobList::page('pacs-compress', self::PREVIEW, 0, 'all', $now)['items'];
        $q['pacs-compress'] = ['counts' => [['ждут сжатия', $c['downloaded'] ?? 0, 'info'], ['сжимается', $c['compressing'] ?? 0, 'primary'], ['сжато', $compressDone, 'success'], ['ошибка', $compressErrors, 'danger']], 'items' => $items];

        // ---- подготовка просмотра (DICOMDIR, кадры)
        $prepErrors = (int) PacsDownloadJob::find()->where(['status' => PacsDownloadJob::ERROR])->andWhere(['>', 'prepare_attempts', 0])->count();
        $prepDone = (int) PacsDownloadJob::find()->where(['status' => PacsDownloadJob::DONE])->andWhere(['is not', 'prepare_started_at', null])->count();
        $items = WorkerJobList::page('pacs-prepare', self::PREVIEW, 0, 'all', $now)['items'];
        $q['pacs-prepare'] = ['counts' => [['ждут подготовки', $c['compressed'] ?? 0, 'info'], ['готовится', $c['preparing'] ?? 0, 'primary'], ['подготовлено', $prepDone, 'success'], ['ошибка', $prepErrors, 'danger']], 'items' => $items];

        // ---- упаковка
        $c = self::counts(StudyArchive::class, 'status');
        $items = WorkerJobList::page('archive-builder', self::PREVIEW, 0, 'all', $now)['items'];
        $q['archive-builder'] = ['counts' => [['в очереди', $c['queued'] ?? 0, 'info'], ['упаковывается', $c['running'] ?? 0, 'primary'], ['готово', $c['ready'] ?? 0, 'success'], ['ошибка', $c['error'] ?? 0, 'danger']], 'items' => $items];

        // ---- выгрузка
        $c = self::counts(StudyArchive::class, 'upload_status', ['status' => StudyArchive::READY]);
        $items = WorkerJobList::page('archive-upload', self::PREVIEW, 0, 'all', $now)['items'];
        $q['archive-upload'] = ['counts' => [['ожидает', $c['pending'] ?? 0, 'info'], ['выгружается', $c['uploading'] ?? 0, 'primary'], ['в хранилище', $c['uploaded'] ?? 0, 'success'], ['ошибка', $c['error'] ?? 0, 'danger']], 'items' => $items];

        // ---- передача на портал
        $c = self::counts(PortalOutbox::class, 'status');
        $oldest = PortalOutbox::find()->where(['status' => PortalOutbox::QUEUED])->min('created_at');
        $items = WorkerJobList::page('portal-sender', self::PREVIEW, 0, 'all', $now)['items'];
        $q['portal-sender'] = ['counts' => [['в очереди', $c['queued'] ?? 0, 'info'], ['отправлено', $c['sent'] ?? 0, 'success'], ['отклонено порталом', $c['dead'] ?? 0, 'danger']],
            'items' => $items, 'note' => $oldest !== null && $oldest !== false ? 'самая старая команда в очереди — {ago:' . (int) $oldest . '}' : null];

        // ---- уведомления пациентам (SMS и email)
        $c = [];
        foreach ($db->createCommand('SELECT status, COUNT(*) AS n FROM {{%notification}} GROUP BY status')->queryAll() as $r) {
            $c[(string) $r['status']] = (int) $r['n'];
        }
        $items = WorkerJobList::page('notification-sender', self::PREVIEW, 0, 'all', $now)['items'];
        $off = array_filter([(bool) Yii::$app->settings->get('sms.enabled') ? null : 'SMS выключены в настройках (sms.enabled)', (bool) Yii::$app->settings->get('email.enabled') ? null : 'Email выключен в настройках (email.enabled)']);
        $q['notification-sender'] = ['counts' => [['в очереди', $c['queued'] ?? 0, 'info'], ['отправлено', $c['sent'] ?? 0, 'success'], ['не удалось', $c['failed'] ?? 0, 'danger']], 'items' => $items,
            'note' => $off === [] ? null : implode('; ', $off) . ': эти сообщения остаются в очереди'];

        // ---- уведомления сотрудникам (история писем и записей для колокольчика)
        $since = $now - 86400;
        $mail = [];
        foreach ($db->createCommand('SELECT email_status, COUNT(*) AS n FROM {{%staff_notification}} WHERE created_at >= :t GROUP BY email_status', [':t' => $since])->queryAll() as $r) {
            $mail[(string) $r['email_status']] = (int) $r['n'];
        }
        $items = WorkerJobList::page('staff-notifier', self::PREVIEW, 0, 'all', $now)['items'];
        $q['staff-notifier'] = ['counts' => [['уведомлений за сутки', array_sum($mail), 'info'], ['письма отправлены', $mail['sent'] ?? 0, 'success'], ['письма в очереди', $mail['queued'] ?? 0, 'info'], ['письма не отправлены', $mail['failed'] ?? 0, 'danger']], 'items' => $items,
            'note' => (bool) Yii::$app->settings->get('notify.staff_email') ? null : 'Письма сотрудникам выключены в настройках (notify.staff_email): уведомления только в интерфейсе'];

        // ---- приём от пациентов
        $c = [];
        foreach ($db->createCommand('SELECT status, COUNT(*) AS n FROM {{%patient_upload}} GROUP BY status')->queryAll() as $r) {
            $c[(string) $r['status']] = (int) $r['n'];
        }
        $items = WorkerJobList::page('upload-intake', self::PREVIEW, 0, 'all', $now)['items'];
        $q['upload-intake'] = ['counts' => [['забрано', ($c['uploaded'] ?? 0), 'info'], ['проверяется', $c['checking'] ?? 0, 'primary'], ['ждёт решения', $c['review'] ?? 0, 'warning'], ['принято', $c['accepted'] ?? 0, 'success'], ['отклонено', ($c['rejected'] ?? 0) + ($c['duplicate'] ?? 0) + ($c['failed'] ?? 0), 'danger']],
            'items' => $items, 'note' => (bool) Yii::$app->settings->get('upload.enabled') ? null : 'Приём от пациентов выключен в настройках (upload.enabled)'];

        // ---- сроки хранения и события портала
        $now ??= time();
        $arc = \common\models\StudyArchive::find()->where(['upload_status' => 'uploaded'])->andWhere(['not', ['storage_key' => null]]);
        $doc = \common\models\PatientDocument::find()->where(['deleted_at' => null])->andWhere(['not', ['storage_key' => null]]);
        $overdue = (int) (clone $arc)->andWhere(['retention_state' => null])->andWhere(['<=', 'expires_at', $now])->count() + (int) (clone $doc)->andWhere(['retention_state' => null])->andWhere(['<=', 'expires_at', $now])->count();
        $hidden = (int) (clone $arc)->andWhere(['retention_state' => 'hidden'])->count() + (int) (clone $doc)->andWhere(['retention_state' => 'hidden'])->count();
        $soon = (int) (clone $arc)->andWhere(['retention_state' => null])->andWhere(['between', 'expires_at', $now + 1, $now + 7 * 86400])->count() + (int) (clone $doc)->andWhere(['retention_state' => null])->andWhere(['between', 'expires_at', $now + 1, $now + 7 * 86400])->count();
        $q['retention'] = ['counts' => [['просрочено', $overdue, 'danger'], ['скрыто, ждёт удаления', $hidden, 'warning'], ['истекает за 7 дней', $soon, 'info']], 'items' => WorkerJobList::page('retention', self::PREVIEW, 0, 'all', $now)['items'], 'note' => null];
        $newReq = (int) \common\models\RetentionRequest::find()->where(['status' => 'new'])->count();
        $q['portal-fetch'] = ['counts' => [['заявок «заново» в работе', $newReq, 'info'], ['событий портала учтено', (int) (\common\models\PortalServer::current()->events_cursor ?? 0), 'secondary']], 'items' => [], 'note' => null];

        // ---- импорт из МИС
        $items = [];
        $bad = 0;
        $ok = 0;
        $cardsInDb = array_map('intval', PatientMisCard::find()->select(['n' => 'COUNT(*)', 'branch_id'])->groupBy('branch_id')->indexBy('branch_id')->column()); // карточек в базе клиники по подразделениям
        foreach (Branch::find()->where(['active' => 1])->orderBy('id')->all() as $b) {
            $st = MisImportState::findOne($b->id);
            if ($st === null || $st->last_run_at === null) {
                continue;
            }
            $failed = $st->last_status === 'error';
            $failed ? $bad++ : $ok++;
            $items[] = self::item('№' . $b->id, $b->name, $failed ? 'ошибка' : ($st->last_status === 'partial' ? 'частично (продолжится)' : 'ок'), $failed ? 'danger' : ($st->last_status === 'partial' ? 'warning' : 'success'),
                'за последний запуск обработано ' . (int) $st->last_processed . ', с начала работы ' . (int) $st->total_processed . ' (повторные проходы считаются заново); карточек в базе клиники ' . ($cardsInDb[(int) $b->id] ?? 0) . ', в МИС ' . ($st->mis_total === null ? 'ещё не посчитано' : (int) $st->mis_total . ' (на ' . WorkerState::ago((int) $st->mis_total_at, $now) . ')') . ($st->users_synced_at ? ', сотрудники синхронизированы ' . WorkerState::ago((int) $st->users_synced_at, $now) : ''), (int) $st->last_run_at, (int) $st->last_run_at, $failed || $st->in_progress ? null : 100, $st->last_error);
        }
        $q['mis-import'] = ['counts' => [['подразделений без ошибок', $ok, 'success'], ['с ошибкой', $bad, 'danger']], 'items' => $items];

        // ---- очереди задач (task-pacs, task-ftp…)
        foreach (self::taskWorkers() as $name => $_) {
            $q[$name] = self::taskQueue(substr($name, 5), $now);
        }

        return $q;
    }

    /** Строка задания для страницы: progress 0–100 или null, если прогресс неизвестен. */
    /** Исследование в понятном виде: «ИД пациента в PACS · модальность · дата исследования» (данные берутся из решения мед.администратора, а если его нет — из самого задания скачивания; иначе запасное имя или UID). */
    public static function studyTitle(string $iuid, ?string $fallback = null): string
    {
        static $memo = [];
        if (!array_key_exists($iuid, $memo)) {
            $ap = \common\models\PatientStudyApproval::find()->where(['study_iuid' => $iuid])->orderBy(['id' => SORT_DESC])->one();
            $parts = $ap === null ? [] : array_filter([
                'ИД ' . $ap->pacs_pat_id,
                $ap->modality,
                $ap->study_datetime ? date('d.m.Y H:i', strtotime((string) $ap->study_datetime)) : null,
            ]);
            if ($ap === null) {
                // решения нет (скачано напрямую или ещё не рассмотрено): данные записаны в само задание при создании
                $job = \common\models\PacsDownloadJob::find()->where(['study_iuid' => $iuid])->andWhere(['is not', 'pat_id', null])->orderBy(['id' => SORT_DESC])->one();
                $parts = $job === null ? [] : array_filter([
                    'ИД ' . $job->pat_id,
                    $job->modality,
                    $job->study_datetime ? date('d.m.Y H:i', strtotime((string) $job->study_datetime)) : null,
                ]);
            }
            $memo[$iuid] = $parts === [] ? null : implode(' · ', $parts);
        }

        return $memo[$iuid] ?? ($fallback !== null && $fallback !== '' ? $fallback : $iuid);
    }

    /**
     * Номер задания скачивания по исследованию (последнее по id) — сквозной номер, по которому видно, к какому заданию относится строка любого воркера
     * (уведомление, отправка порталу, архив). null — заданий по исследованию нет.
     */
    public static function jobNo(?string $iuid): ?int
    {
        static $memo = [];
        $iuid = (string) $iuid;
        if ($iuid === '') {
            return null;
        }
        if (!array_key_exists($iuid, $memo)) {
            $id = \common\models\PacsDownloadJob::find()->select('id')->where(['study_iuid' => $iuid])->orderBy(['id' => SORT_DESC])->scalar();
            $memo[$iuid] = $id === false || $id === null ? null : (int) $id;
        }

        return $memo[$iuid];
    }

    /**
     * Номер строки и подпись объекта для воркеров, не владеющих заданием: «№» — номер задания скачивания (если исследование известно),
     * собственный номер записи очереди уходит в подпись («запись №…»), чтобы не пропал.
     *
     * @return array{0:string,1:string,2:int} № для колонки, подпись объекта, собственный номер (для кнопок)
     */
    public static function numbered(int $own, string $object, ?string $iuid): array
    {
        $job = self::jobNo($iuid);

        return $job === null ? ['#' . $own, $object, $own] : ['#' . $job, $object . ' · запись №' . $own, $own];
    }

    public static function item(string $id, string $object, string $status, string $tone, string $detail, ?int $since, ?int $finished, ?int $progress, ?string $error, array $actions = [], ?int $ref = null): array
    {
        return ['id' => $id, 'object' => $object, 'status' => $status, 'tone' => $tone, 'detail' => $detail, 'since' => $since, 'finished' => $finished, 'progress' => $progress, 'error' => $error === null ? null : \common\components\i18n\Tr::out($error), 'actions' => $actions, 'ref' => $ref];
    }
}
