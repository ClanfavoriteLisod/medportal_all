<?php

declare(strict_types=1);

namespace common\components\worker;

use common\models\Branch;
use common\models\MisImportState;
use Medportal\Pacs\Models\PacsReceiver;
use common\models\PatientMisCard;
use Medportal\PortalLink\Models\PortalOutbox;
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
            'portal-sender' => ['Передача на портал', 'Отправляет порталу очередь команд (пациенты, пароли, исследования, документы) строго по порядку.'],
            'notification-sender' => ['Уведомления пациентам', 'Отправляет SMS (письмом на email-шлюз брокера) и email (SMTP клиники), когда на портале появилось новое. Один воркер на оба канала.'],
            'portal-intake' => ['Приём от пациентов', 'Забирает с портала присланные пациентами исследования (ZIP) и документы и ставит задачу проверки (очереди «Файлы от пациентов: документы» и «…: исследования»), убирает файлы из буфера по срокам, ставит порталу состояния (portal-sender).'],
            'mis-document-sync' => ['Документы из МИС', 'Читает журнал изменений документов в МИС каждого подразделения: взятые в карточку обновляет (показанному пациенту — новая версия без уведомления), удалённые и закрытые в МИС убирает у нас. Включается настройкой «Следить за документами в МИС».'],
            'retention' => ['Сроки хранения', 'Проверяет сроки хранения архивов, документов и видео и по настройке продлевает, скрывает или удаляет их, сообщая порталу; удаляет с FTP архивы выгрузок для описания по сроку и убирает удалённые видео с сервера и из облака; всё пишет в журнал аудита.'],
            'portal-fetch' => ['События портала', 'Сама забирает с портала, что сделал пациент: скачал архив, открыл документ, попросил «Підготувати образ» (портал клинику не вызывает).'],
            'live-hub' => ['Живые обновления (SSE)', 'Держит потоки событий для страниц мед.администратора и backend: ход подготовки исследований приходит сам, без постоянных запросов браузера. Следит за базой только пока кто-то подписан; нужен ProxyPass /live/ в Apache (docs/LIVE.md); отдельного выключателя нет.'],
            'staff-notifier' => ['Уведомления сотрудникам', 'Следит за системой (воркеры, PACS, хранилища, портал, МИС, LDAP, диск, сроки) и пишет IT; отправляет сотрудникам письма об уведомлениях; обновляет их почту из LDAP.'],
            'system-monitor' => ['Мониторинг сервера', 'Раз в минуту замеряет диски (системный и диск данных), память, подкачку и нагрузку для панели управления; отмечает подключение и отключение диска данных.', 'system-monitor'],
            'study-hold-sheet' => ['Таблица врачей (Google Sheets)', 'Читает таблицу врачей Google Sheets и отмечает разрешения врачей на выдачу исследований (модуль «Выдача после разрешения»); читает только, пока есть ждущие.'],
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
        if (!class_exists(\Medportal\Tasks\Module::class)) {
            return [];
        }
        $kinds = [];
        foreach (\Medportal\Tasks\Registry::steps() as $kind => $_) {
            $step = \Medportal\Tasks\Registry::step((string) $kind);
            if ($step !== null && !$step instanceof \Medportal\Tasks\HandoffStep) {
                $kinds[$step->queue()][] = $step->title();
            }
        }
        $out = [];
        foreach ((new \Medportal\Tasks\Module())->workerDefinitions() as $name => $def) {
            $queue = (string) $def['queue'];
            $out[$name] = [
                'Задачи: ' . (static fn (string $t): string => preg_match('/^.\p{Lu}/u', $t) ? $t : mb_strtolower(mb_substr($t, 0, 1)) . mb_substr($t, 1))(\Medportal\Tasks\Registry::queueLabels()[$queue] ?? $queue), // «FTP в DMZ», «S3» — как есть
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
        $steps = \Medportal\Tasks\Models\TaskStep::find()->where(['queue' => $queue])
            ->andWhere(['or', ['status' => [\Medportal\Tasks\Models\TaskStep::RUNNING, \Medportal\Tasks\Models\TaskStep::QUEUED, \Medportal\Tasks\Models\TaskStep::ERROR]], ['>', 'finished_at', $now - 3600]])
            ->orderBy(['id' => SORT_DESC])->limit(self::PREVIEW)->with(['item', 'task'])->all();
        foreach ($steps as $s) {
            $title = \Medportal\Tasks\Registry::stepTitle((string) $s->kind);
            $object = 'Задача #' . $s->task_id . ' · ' . $title . ($s->item !== null ? ' · ' . $s->item->label : '');
            $tone = $s->statusTone();
            $detail = \Medportal\Tasks\Progress::unitsText((string) $s->kind, $s->units_done !== null ? (int) $s->units_done : null, $s->units_total !== null ? (int) $s->units_total : null) . ((string) $s->note !== '' ? ' ' . $s->note : '') . ($s->attempts > 1 ? ' · попытка ' . (int) $s->attempts : '');
            $items[] = self::item('#' . $s->id, $object, \Medportal\Tasks\Models\TaskStep::statusLabels()[$s->status] ?? $s->status, $tone, trim($detail),
                $s->started_at ? (int) $s->started_at : null, $s->finished_at ? (int) $s->finished_at : null, $s->status === \Medportal\Tasks\Models\TaskStep::RUNNING ? $s->percent() : ($s->status === \Medportal\Tasks\Models\TaskStep::DONE ? 100 : null),
                $s->status === \Medportal\Tasks\Models\TaskStep::ERROR || ($s->status === \Medportal\Tasks\Models\TaskStep::QUEUED && (string) $s->error !== '') ? (string) $s->error : null);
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
        foreach ($db->createCommand('SELECT status, COUNT(*) AS n FROM {{%portal_intake_file}} GROUP BY status')->queryAll() as $r) {
            $c[(string) $r['status']] = (int) $r['n'];
        }
        $items = WorkerJobList::page('portal-intake', self::PREVIEW, 0, 'all', $now)['items'];
        $q['portal-intake'] = ['counts' => [['забрано', ($c['uploaded'] ?? 0), 'info'], ['проверяется', $c['checking'] ?? 0, 'primary'], ['ждёт решения', $c['review'] ?? 0, 'warning'], ['принято', $c['accepted'] ?? 0, 'success'], ['отклонено', ($c['rejected'] ?? 0) + ($c['duplicate'] ?? 0) + ($c['failed'] ?? 0), 'danger']],
            'items' => $items, 'note' => (bool) Yii::$app->settings->get('portal_intake.file.enabled') ? null : 'Приём от пациентов выключен в настройках (portal_intake.file.enabled)'];

        // ---- сроки хранения и события портала
        $now ??= time();
        $arc = \common\models\StudyArchive::find()->where(['upload_status' => 'uploaded'])->andWhere(['not', ['storage_key' => null]]);
        $overdue = (int) (clone $arc)->andWhere(['retention_state' => null])->andWhere(['<=', 'expires_at', $now])->count();
        $hidden = (int) (clone $arc)->andWhere(['retention_state' => 'hidden'])->count();
        $soon = (int) (clone $arc)->andWhere(['retention_state' => null])->andWhere(['between', 'expires_at', $now + 1, $now + 7 * 86400])->count();
        $q['retention'] = ['counts' => [['просрочено', $overdue, 'danger'], ['скрыто, ждёт удаления', $hidden, 'warning'], ['истекает за 7 дней', $soon, 'info']], 'items' => WorkerJobList::page('retention', self::PREVIEW, 0, 'all', $now)['items'], 'note' => null];
        $newReq = (int) \common\models\RetentionRequest::find()->where(['status' => 'new'])->count();
        $q['portal-fetch'] = ['counts' => [['заявок «заново» в работе', $newReq, 'info'], ['событий портала учтено', (int) (\Medportal\PortalLink\Models\PortalServer::current()->events_cursor ?? 0), 'secondary']], 'items' => [], 'note' => null];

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

        // ---- очереди задач (task-pacs, task-ftp…); у скачивания — ещё приёмники PACS (занятые шагами задач: busy_job_id = −id шага)
        foreach (self::taskWorkers() as $name => $_) {
            $q[$name] = self::taskQueue(substr($name, 5), $now);
        }
        if (isset($q['task-pacs'])) {
            $serverName = \yii\helpers\ArrayHelper::map(\Medportal\Pacs\Models\PacsServer::allOrdered(), 'id', 'name');
            $multi = count($serverName) > 1; // при нескольких серверах приёмник показываем с названием сервера
            foreach (PacsReceiver::find()->orderBy(['server_id' => SORT_ASC, 'id' => SORT_ASC])->all() as $r) {
                $label = ($multi && isset($serverName[(int) $r->server_id]) ? $serverName[(int) $r->server_id] . ': ' : '') . $r->aet . ':' . $r->port;
                $q['task-pacs']['receivers'][] = ['name' => $label, 'active' => (bool) $r->active, 'job' => $r->busy_job_id !== null ? (int) $r->busy_job_id : null, 'since' => $r->locked_at !== null ? (int) $r->locked_at : null];
            }
        }

        return $q;
    }

    /** Строка задания для страницы: progress 0–100 или null, если прогресс неизвестен. */
    /** Исследование в понятном виде: «ИД пациента в PACS · модальность · дата исследования» (данные берутся из решения мед.администратора, а если его нет — из подписи исследования в задаче; иначе запасное имя или UID). */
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
            if ($ap === null && class_exists(\Medportal\Tasks\Models\TaskItem::class)) {
                // решения нет (выгрузка для описания, ещё не рассмотрено): подпись исследования из задачи
                $label = \Medportal\Tasks\Models\TaskItem::find()->select('label')->where(['study_iuid' => $iuid])->andWhere(['is not', 'label', null])->orderBy(['id' => SORT_DESC])->scalar();
                $parts = $label === false || $label === null || $label === '' ? [] : [(string) $label];
            }
            $memo[$iuid] = $parts === [] ? null : implode(' · ', $parts);
        }

        return $memo[$iuid] ?? ($fallback !== null && $fallback !== '' ? $fallback : $iuid);
    }

    /**
     * Номер задачи по исследованию (последняя по id) — сквозной номер, по которому видно, к какой задаче относится строка любого воркера
     * (уведомление, отправка порталу). null — задач по исследованию нет.
     */
    public static function jobNo(?string $iuid): ?int
    {
        static $memo = [];
        $iuid = (string) $iuid;
        if ($iuid === '') {
            return null;
        }
        if (!array_key_exists($iuid, $memo)) {
            $id = class_exists(\Medportal\Tasks\Models\TaskItem::class) ? \Medportal\Tasks\Models\TaskItem::find()->select('task_id')->where(['study_iuid' => $iuid])->orderBy(['id' => SORT_DESC])->scalar() : null;
            $memo[$iuid] = $id === false || $id === null ? null : (int) $id;
        }

        return $memo[$iuid];
    }

    /**
     * Номер строки и подпись объекта для воркеров, не владеющих задачей: «№» — номер задачи исследования (если исследование известно),
     * собственный номер записи очереди уходит в подпись («запись №…»), чтобы не пропал.
     *
     * @return array{0:string,1:string,2:int} № для колонки, подпись объекта, собственный номер (для кнопок)
     */
    /** Ключ команды портала для показа: patient:38, cabinet:38 → «пациент 92426» (MOID); share:38:… → «share · пациент 92426 · …»; остальное как есть. */
    public static function outboxKey(string $key): string
    {
        return (string) preg_replace_callback('/^(patient|cabinet|cabinetdel|cred|link|unlock|share|sharerev):(\d+)(?::(.*))?$/s', static function (array $m): string {
            $who = 'пациент ' . \common\components\patient\PatientMoid::of((int) $m[2]);

            return in_array($m[1], ['share', 'sharerev'], true) ? $m[1] . ' · ' . $who . ' · ' . str_replace(':', ' · ', (string) ($m[3] ?? '')) : $who;
        }, $key);
    }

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
