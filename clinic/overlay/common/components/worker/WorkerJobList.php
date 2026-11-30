<?php

declare(strict_types=1);

namespace common\components\worker;

use common\models\PacsDownloadJob;
use common\models\PacsReceiver;
use common\models\PortalOutbox;
use common\models\StudyArchive;
use Yii;
use yii\db\Query;

/**
 * Задания, которые выполнял воркер — для страницы «Воркеры и очереди»: по умолчанию последние несколько, полная история — постранично
 * с фильтром («все», «в работе и очередь», «ошибки»). Состояние показано с точки зрения самого воркера и не зависит от того, что
 * потом произошло с исследованием: например, если исследование уже скачано и сжато, а потом публикацию отменили, у воркера сжатия
 * это по-прежнему «сжато», а не «отменено».
 */
final class WorkerJobList
{
    public const FILTERS = ['all' => 'Все', 'active' => 'В работе и очередь', 'error' => 'Ошибки'];

    /** Воркеры, у которых есть история заданий. */
    public static function supports(string $worker): bool
    {
        return in_array($worker, ['pacs-download', 'pacs-compress', 'pacs-prepare', 'archive-builder', 'archive-upload', 'portal-sender', 'notification-sender', 'upload-intake', 'staff-notifier', 'retention'], true);
    }

    /**
     * @return array{items:array<int,array<string,mixed>>,total:int}
     */
    public static function page(string $worker, int $limit = 5, int $offset = 0, string $filter = 'all', ?int $now = null): array
    {
        $now ??= time();
        $limit = max(1, min(200, $limit));
        $offset = max(0, $offset);
        [$query, $conds, $map, $isModel] = self::spec($worker, $now);
        if ($filter !== 'all' && isset($conds[$filter])) {
            $query->andWhere($conds[$filter]);
        }
        $total = (int) (clone $query)->count();
        if ($filter === 'all' && in_array($worker, ['archive-builder', 'archive-upload'], true)) {
            return self::withRemoved($worker, $query, $map, $limit, $offset);
        }
        $rows = $query->orderBy(['id' => SORT_DESC])->offset($offset)->limit($limit)->all();
        $items = [];
        foreach ($rows as $r) {
            $items[] = $map($r);
        }

        return ['items' => $items, 'total' => $total];
    }

    /**
     * Живые архивы и следы удалённых (отозванная публикация, срок хранения, удаление администратором) одним списком, новые сверху:
     * архив удаляется вместе со своей записью, и без следов история этих воркеров была бы пустой.
     *
     * @return array{items:array<int,array<string,mixed>>,total:int}
     */
    private static function withRemoved(string $worker, $live, callable $map, int $limit, int $offset): array
    {
        $log = \common\models\HistoryWorkerArchive::find();
        if ($worker === 'archive-upload') {
            $log->where(['status' => StudyArchive::READY]); // до выгрузки доходят только собранные архивы
        }
        $size = static fn ($b): string => Yii::$app->formatter->asShortSize((int) $b, 1);
        $total = (int) (clone $live)->count() + (int) (clone $log)->count();
        $items = [];
        foreach ($live->orderBy(['id' => SORT_DESC])->limit($offset + $limit)->all() as $r) {
            $items[] = $map($r);
        }
        foreach ($log->orderBy(['id' => SORT_DESC])->limit($offset + $limit)->all() as $l) {
            $up = $worker === 'archive-upload';
            $done = $up ? $l->upload_status === StudyArchive::UP_DONE : $l->status === StudyArchive::READY;
            $items[] = WorkerOverview::item('#' . ($l->job_id ?: $l->archive_id), // № задания скачивания, как на предыдущих этапах
                 WorkerOverview::studyTitle((string) $l->study_iuid, $l->name), 'удалён', 'secondary',
                ($l->size ? $size($l->size) . ', ' : '') . 'архив удалён' . ($l->reason ? ': ' . \common\components\i18n\Tr::out((string) $l->reason) : ''),
                (int) ($up && $l->uploaded_at ? $l->uploaded_at : $l->created_at), (int) $l->removed_at, $done ? 100 : null, $up ? $l->upload_error : $l->error, []);
        }
        usort($items, static fn ($a, $b): int => (int) ($b['finished'] ?? $b['since'] ?? 0) <=> (int) ($a['finished'] ?? $a['since'] ?? 0));

        return ['items' => array_slice($items, $offset, $limit), 'total' => $total];
    }

    /** @return array{0:object,1:array<string,mixed>,2:callable,3:bool} запрос, условия фильтров, преобразование строки в запись страницы */
    private static function spec(string $worker, int $now): array
    {
        $size = static fn ($b): string => Yii::$app->formatter->asShortSize((int) $b, 1);
        switch ($worker) {
            case 'pacs-download':
                $receiverName = [];
                $serverName = \yii\helpers\ArrayHelper::map(\common\models\PacsServer::allOrdered(), 'id', 'name');
                foreach (PacsReceiver::find()->all() as $r) {
                    $receiverName[(int) $r->id] = (count($serverName) > 1 && isset($serverName[(int) $r->server_id]) ? $serverName[(int) $r->server_id] . ': ' : '') . $r->aet . ':' . $r->port;
                }

                return [PacsDownloadJob::find(), [
                    'active' => ['status' => [PacsDownloadJob::RUNNING, PacsDownloadJob::QUEUED]],
                    'error' => ['and', ['status' => PacsDownloadJob::ERROR], ['compress_attempts' => 0], ['prepare_attempts' => 0]],
                ], static function ($j) use ($receiverName, $size) {
                    $got = (int) $j->files_got;
                    $exp = $j->files_expected !== null ? (int) $j->files_expected : null;
                    $laterError = $j->status === PacsDownloadJob::ERROR && ((int) $j->compress_attempts > 0 || (int) $j->prepare_attempts > 0);
                    $fetched = $j->finished_at !== null || in_array($j->status, [PacsDownloadJob::DOWNLOADED, PacsDownloadJob::COMPRESSING, PacsDownloadJob::COMPRESSED, PacsDownloadJob::PREPARING, PacsDownloadJob::DONE], true) || $laterError;
                    if ($j->status === PacsDownloadJob::QUEUED) {
                        [$st, $tone] = ['в очереди', 'info'];
                    } elseif ($j->status === PacsDownloadJob::RUNNING) {
                        [$st, $tone] = ['загружается', 'primary'];
                    } elseif ($fetched) {
                        [$st, $tone] = ['загружено', 'success'];
                    } elseif ($j->status === PacsDownloadJob::ERROR) {
                        [$st, $tone] = ['ошибка', 'danger'];
                    } else {
                        [$st, $tone] = ['отменено до завершения', 'secondary'];
                    }
                    $rec = $j->receiver_id !== null && isset($receiverName[(int) $j->receiver_id]) ? 'приёмник ' . $receiverName[(int) $j->receiver_id] : null;
                    $detail = $j->status === PacsDownloadJob::RUNNING
                        ? sprintf('файлов %d из %s%s, попытка %d', $got, $exp ?? '?', $j->bytes ? ', ' . $size($j->bytes) : '', (int) $j->attempts)
                        : ($fetched && $j->bytes ? $size($j->bytes) . ', файлов ' . $got : 'попытка ' . (int) $j->attempts);

                    return WorkerOverview::item('#' . $j->id, WorkerOverview::studyTitle($j->study_iuid), $st, $tone, implode(', ', array_filter([$rec, $detail, $j->warning !== null && $j->warning !== '' ? 'без служебных объектов: ' . $j->warning : null])),
                        $j->started_at ?? $j->created_at, $j->finished_at, $j->status === PacsDownloadJob::RUNNING && $exp ? (int) min(100, floor(100 * $got / max(1, $exp))) : ($fetched ? 100 : null),
                        $j->status === PacsDownloadJob::ERROR ? $j->error : null, WorkerJobs::actions('pacs-download', (string) $j->status));
                }, true];

            case 'pacs-compress':
                return [PacsDownloadJob::find()->where(['or', ['is not', 'compress_started_at', null], ['status' => [PacsDownloadJob::DOWNLOADED, PacsDownloadJob::COMPRESSING]]]), [
                    'active' => ['status' => [PacsDownloadJob::DOWNLOADED, PacsDownloadJob::COMPRESSING]],
                    'error' => ['and', ['status' => PacsDownloadJob::ERROR], ['>', 'compress_attempts', 0], ['prepare_attempts' => 0]],
                ], static function ($j) use ($now, $size) {
                    $done = (int) $j->compress_done;
                    $total = $j->compress_total !== null ? (int) $j->compress_total : null;
                    $passed = $j->compress_finished_at !== null;
                    $failed = !$passed && $j->status === PacsDownloadJob::ERROR;
                    if ($passed) {
                        [$st, $tone] = ['сжато', 'success'];
                        $detail = $j->compress_before ? $size($j->compress_before) . ' → ' . $size($j->compress_after) . ($j->compress_after ? sprintf(' (в %.1f раза)', (int) $j->compress_before / max(1, (int) $j->compress_after)) : '') : 'готово';
                    } elseif ($j->status === PacsDownloadJob::COMPRESSING) {
                        [$st, $tone] = ['сжимается', 'primary'];
                        $detail = sprintf('файлов %d из %s, %s, попытка %d', $done, $total ?? '?', (string) $j->compress_engine, (int) $j->compress_attempts);
                    } elseif ($j->status === PacsDownloadJob::DOWNLOADED) {
                        [$st, $tone] = ['ждёт сжатия', 'info'];
                        $detail = $j->compress_retry_after !== null && (int) $j->compress_retry_after > $now ? 'повтор через ' . ((int) $j->compress_retry_after - $now) . ' с, попытка ' . ((int) $j->compress_attempts + 1) : 'ждёт воркера, скачано ' . ($j->bytes ? $size($j->bytes) : '—');
                    } elseif ($failed) {
                        [$st, $tone] = ['ошибка', 'danger'];
                        $detail = 'попытка ' . (int) $j->compress_attempts;
                    } else {
                        [$st, $tone] = $j->status === PacsDownloadJob::CANCELLED ? ['отменено', 'secondary'] : ['перервано', 'secondary'];
                        $detail = 'остановлено до завершения, попытка ' . (int) $j->compress_attempts;
                    }

                    return WorkerOverview::item('#' . $j->id, WorkerOverview::studyTitle($j->study_iuid), $st, $tone, $detail, $j->compress_started_at ?? $j->finished_at ?? $j->created_at, $j->compress_finished_at,
                        $j->status === PacsDownloadJob::COMPRESSING && $total ? (int) min(100, floor(100 * $done / max(1, $total))) : ($passed ? 100 : null), $failed ? $j->error : null,
                        $passed ? [] : WorkerJobs::actions('pacs-compress', (string) $j->status));
                }, true];

            case 'pacs-prepare':
                return [PacsDownloadJob::find()->where(['or', ['is not', 'prepare_started_at', null], ['status' => [PacsDownloadJob::COMPRESSED, PacsDownloadJob::PREPARING]]]), [
                    'active' => ['status' => [PacsDownloadJob::COMPRESSED, PacsDownloadJob::PREPARING]],
                    'error' => ['and', ['status' => PacsDownloadJob::ERROR], ['>', 'prepare_attempts', 0]],
                ], static function ($j) use ($now) {
                    $done = (int) $j->prepare_done;
                    $total = $j->prepare_total !== null ? (int) $j->prepare_total : null;
                    $passed = $j->prepare_finished_at !== null;
                    $failed = !$passed && $j->status === PacsDownloadJob::ERROR;
                    if ($passed) {
                        [$st, $tone, $detail] = ['подготовлено', 'success', 'готово, файлов ' . (int) $j->files_got];
                    } elseif ($j->status === PacsDownloadJob::PREPARING) {
                        [$st, $tone] = ['готовится', 'primary'];
                        $detail = $total ? sprintf('кадров %d из %d, попытка %d', $done, $total, (int) $j->prepare_attempts) : 'DICOMDIR и кадры, попытка ' . (int) $j->prepare_attempts;
                    } elseif ($j->status === PacsDownloadJob::COMPRESSED) {
                        [$st, $tone] = ['ждёт подготовки', 'info'];
                        $detail = $j->prepare_retry_after !== null && (int) $j->prepare_retry_after > $now ? 'повтор через ' . ((int) $j->prepare_retry_after - $now) . ' с, попытка ' . ((int) $j->prepare_attempts + 1) : 'ждёт воркера';
                    } elseif ($failed) {
                        [$st, $tone, $detail] = ['ошибка', 'danger', 'попытка ' . (int) $j->prepare_attempts];
                    } else {
                        [$st, $tone, $detail] = [$j->status === PacsDownloadJob::CANCELLED ? 'отменено' : 'перервано', 'secondary', 'остановлено до завершения, попытка ' . (int) $j->prepare_attempts];
                    }

                    return WorkerOverview::item('#' . $j->id, WorkerOverview::studyTitle($j->study_iuid), $st, $tone, $detail, $j->prepare_started_at ?? $j->created_at, $j->prepare_finished_at,
                        $j->status === PacsDownloadJob::PREPARING && $total ? (int) min(100, floor(100 * $done / max(1, $total))) : ($passed ? 100 : null), $failed ? $j->error : null,
                        $passed ? [] : WorkerJobs::actions('pacs-prepare', (string) $j->status));
                }, true];

            case 'archive-builder':
                return [StudyArchive::find(), [
                    'active' => ['status' => [StudyArchive::RUNNING, StudyArchive::QUEUED]],
                    'error' => ['status' => StudyArchive::ERROR],
                ], static function ($a) use ($size) {
                    return WorkerOverview::item('#' . $a->job_id, WorkerOverview::studyTitle($a->study_iuid, $a->name), StudyArchive::statusLabels()[$a->status] ?? $a->status,
                        ['error' => 'danger', 'running' => 'primary', 'queued' => 'info', 'ready' => 'success'][$a->status] ?? 'secondary',
                        $a->status === StudyArchive::READY && $a->size ? $size($a->size) : 'попытка ' . (int) $a->attempts,
                        $a->started_at ?? $a->created_at, $a->finished_at, $a->status === StudyArchive::READY ? 100 : ($a->status === StudyArchive::RUNNING && $a->progress !== null ? (int) $a->progress : null),
                        $a->error, WorkerJobs::actions('archive-builder', (string) $a->status), (int) $a->id);
                }, true];

            case 'archive-upload':
                return [StudyArchive::find()->where(['status' => StudyArchive::READY]), [
                    'active' => ['upload_status' => [StudyArchive::UP_RUNNING, StudyArchive::UP_PENDING]],
                    'error' => ['upload_status' => StudyArchive::UP_ERROR],
                ], static function ($a) use ($size) {
                    $done = $a->upload_status === StudyArchive::UP_DONE;

                    return WorkerOverview::item('#' . $a->job_id, WorkerOverview::studyTitle($a->study_iuid, $a->name), StudyArchive::uploadLabels()[$a->upload_status] ?? $a->upload_status,
                        ['error' => 'danger', 'uploading' => 'primary', 'pending' => 'info', 'uploaded' => 'success'][$a->upload_status] ?? 'secondary',
                        ($a->size ? $size($a->size) . ', ' : '') . ($done ? 'в хранилище' : 'попытка ' . (int) $a->upload_attempts),
                        $done ? ($a->uploaded_at !== null ? (int) $a->uploaded_at : null) : ($a->finished_at ?? $a->created_at), $done ? $a->uploaded_at : null,
                        $done ? 100 : ($a->upload_status === StudyArchive::UP_RUNNING && $a->upload_progress !== null ? (int) $a->upload_progress : null), $a->upload_error,
                        WorkerJobs::actions('archive-upload', $a->upload_status === StudyArchive::UP_ERROR ? 'error' : (string) $a->upload_status), (int) $a->id);
                }, true];

            case 'portal-sender':
                return [PortalOutbox::find(), [
                    'active' => ['status' => PortalOutbox::QUEUED],
                    'error' => ['status' => PortalOutbox::DEAD],
                ], static function ($o) {
                    [$no, $obj, $own] = WorkerOverview::numbered((int) $o->id, $o->type . ($o->entity_key ? ' · ' . $o->entity_key : ''), str_starts_with((string) $o->entity_key, 'study:') ? substr((string) $o->entity_key, 6) : null);

                    return WorkerOverview::item($no, $obj, PortalOutbox::statusLabels()[$o->status] ?? $o->status,
                        ['dead' => 'danger', 'queued' => 'info', 'sent' => 'success'][$o->status] ?? 'secondary', 'попыток ' . (int) $o->attempts, $o->created_at, $o->sent_at,
                        $o->status === PortalOutbox::SENT ? 100 : null, $o->error, WorkerJobs::actions('portal-sender', (string) $o->status, (string) $o->type), $own);
                }, true];

            case 'notification-sender':
                return [(new Query())->from('{{%notification}}'), [
                    'active' => ['status' => 'queued'],
                    'error' => ['status' => 'failed'],
                ], static function (array $m) {
                    $sms = $m['channel'] === 'sms';
                    $isDoc = str_starts_with((string) $m['kind'], 'document');
                    [$no, $obj, $own] = WorkerOverview::numbered((int) $m['id'], ($sms ? 'SMS' : 'Email') . ' · пациент ' . $m['patient_id'] . ($isDoc ? ' · документ' : ' · исследование'), $isDoc ? null : (string) $m['ref_uid']);

                    return WorkerOverview::item($no, $obj,
                        ['failed' => 'не удалось', 'queued' => 'в очереди', 'sent' => 'отправлено'][$m['status']] ?? $m['status'],
                        ['failed' => 'danger', 'queued' => 'info', 'sent' => 'success'][$m['status']] ?? 'secondary', 'попыток ' . (int) $m['attempts'], (int) $m['created_at'],
                        $m['sent_at'] !== null ? (int) $m['sent_at'] : null, $m['status'] === 'sent' ? 100 : null, $m['error'], WorkerJobs::actions('notification-sender', (string) $m['status']), $own);
                }, false];

            case 'staff-notifier':
                // история уведомлений сотрудникам: по строке на получателя; письмо — отдельный статус (null: письмо не требовалось, уведомление только в интерфейсе)
                return [(new Query())->from('{{%staff_notification}}'), [
                    'active' => ['email_status' => 'queued'],
                    'error' => ['email_status' => 'failed'],
                ], static function (array $m) {
                    static $users = null;
                    $users ??= \yii\helpers\ArrayHelper::map((new Query())->select(['id', 'username'])->from('{{%user}}')->all(), 'id', 'username');
                    $t = \common\components\notify\StaffNotice::render((string) $m['kind'], (array) (json_decode((string) $m['params'], true) ?: []));
                    $mail = ['queued' => 'письмо в очереди', 'sent' => 'письмо отправлено', 'failed' => 'письмо не отправлено'][(string) $m['email_status']] ?? 'только в интерфейсе';

                    [$no, $obj, $own] = WorkerOverview::numbered((int) $m['id'], $t['title'] . ' → ' . ($users[(int) $m['user_id']] ?? ('user ' . $m['user_id'])), $m['study_iuid'] ?? null);

                    return WorkerOverview::item($no, $obj,
                        $mail, ['queued' => 'info', 'sent' => 'success', 'failed' => 'danger'][(string) $m['email_status']] ?? 'secondary',
                        ($m['audience'] === 'it' ? 'IT' : 'мед.администратор') . ($m['read_at'] !== null ? ' · прочитано' : ' · не прочитано') . ((int) $m['email_attempts'] > 0 ? ' · попыток ' . (int) $m['email_attempts'] : ''),
                        (int) $m['created_at'], $m['email_sent_at'] !== null ? (int) $m['email_sent_at'] : null, $m['email_status'] === 'sent' ? 100 : null, $m['email_error'], [], $own);
                }, false];

            case 'retention':
                // у воркера сроков хранения нет очереди заданий: его работа — действия над архивами и документами, они пишутся в журнал событий пациента (без сотрудника)
                return [(new Query())->from('{{%patient_event}}')->where(['user_id' => null])->andWhere(['or', ['action' => ['retention_auto', 'retention_hide', 'retention_delete']], ['and', ['action' => 'archive_delete'], ['or', ...array_map(static fn (string $r): array => ['like', 'detail', $r], \common\models\HistoryWorkerArchive::retentionReasons())]]]), [
                    'active' => '0=1',
                    'error' => '0=1',
                ], static function (array $m) {
                    $doc = $m['entity'] === 'document';
                    [$status, $tone] = match ((string) $m['action']) {
                        'retention_auto' => ['продлено', 'info'],
                        'retention_hide' => ['скрыто', 'warning'],
                        default => ['удалено', 'secondary'],
                    };

                    [$no, $obj, $own] = WorkerOverview::numbered((int) $m['id'], 'пациент ' . $m['patient_id'] . ($doc ? ' · документ' : ' · исследование'), $doc ? null : (string) $m['entity_key']);

                    return WorkerOverview::item($no, $obj, $status, $tone,
                        \common\components\i18n\Tr::out((string) $m['detail']), (int) $m['created_at'], (int) $m['created_at'], 100, null, [], $own);
                }, false];

            case 'upload-intake':
                return [(new Query())->from('{{%patient_upload}}'), [
                    'active' => ['status' => ['uploaded', 'checking']],
                    'error' => ['or', ['status' => ['failed']], ['and', ['status' => ['uploaded', 'checking']], ['not', ['error' => null]]]],
                ], static function (array $m) {
                    $labels = \common\components\upload\UploadStatus::labelsRu();
                    $stuck = in_array($m['status'], ['uploaded', 'checking'], true) && (string) ($m['error'] ?? '') !== '';
                    $canRetry = $stuck || ($m['status'] === 'failed' && (string) $m['storage_key'] !== '');
                    $tone = ['failed' => 'danger', 'rejected' => 'danger', 'uploaded' => 'info', 'checking' => 'primary', 'review' => 'warning', 'accepted' => 'success', 'done' => 'success'][$m['status']] ?? 'secondary';

                    return WorkerOverview::item('#' . $m['id'], 'пациент ' . $m['patient_id'] . ($m['kind'] === 'document' ? ' · документ' : ' · исследование'),
                        ($labels[$m['status']] ?? $m['status']) . ($stuck ? ' · сбой, будет повтор' : '') . ((int) $m['result_sent'] === 0 && !in_array($m['status'], ['uploaded', 'checking'], true) ? ' · порталу не сообщено' : ''),
                        $stuck ? 'danger' : $tone, $m['filename'] . ' · попыток ' . (int) $m['attempts'] . ($stuck && (int) $m['retry_after'] > time() ? ' · повтор через ' . ((int) $m['retry_after'] - time()) . ' с' : ''), (int) $m['created_at'], null,
                        in_array($m['status'], ['review', 'accepted', 'done', 'rejected', 'duplicate'], true) ? 100 : null, $m['error'],
                        $canRetry ? WorkerJobs::actions('upload-intake', $stuck ? 'stuck' : 'failed') : []);
                }, false];
        }
        throw new \InvalidArgumentException('Нет истории заданий у воркера «' . $worker . '».');
    }
}
