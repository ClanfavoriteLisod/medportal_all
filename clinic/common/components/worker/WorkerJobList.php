<?php

declare(strict_types=1);

namespace common\components\worker;

use common\models\PortalOutbox;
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
        return in_array($worker, ['portal-sender', 'notification-sender', 'portal-intake', 'staff-notifier', 'retention'], true);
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
        $rows = $query->orderBy(['id' => SORT_DESC])->offset($offset)->limit($limit)->all();
        $items = [];
        foreach ($rows as $r) {
            $items[] = $map($r);
        }

        return ['items' => $items, 'total' => $total];
    }

    /** @return array{0:object,1:array<string,mixed>,2:callable,3:bool} запрос, условия фильтров, преобразование строки в запись страницы */
    private static function spec(string $worker, int $now): array
    {
        $size = static fn ($b): string => Yii::$app->formatter->asShortSize((int) $b, 1);
        switch ($worker) {
            case 'portal-sender':
                return [PortalOutbox::find(), [
                    'active' => ['status' => PortalOutbox::QUEUED],
                    'error' => ['status' => PortalOutbox::DEAD],
                ], static function ($o) {
                    [$no, $obj, $own] = WorkerOverview::numbered((int) $o->id, $o->type . ($o->entity_key ? ' · ' . WorkerOverview::outboxKey((string) $o->entity_key) : ''), str_starts_with((string) $o->entity_key, 'study:') ? substr((string) $o->entity_key, 6) : null);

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

                    [$no, $obj, $own] = WorkerOverview::numbered((int) $m['id'], 'пациент ' . \common\components\patient\PatientMoid::of((int) $m['patient_id']) . ($doc ? ' · документ' : ' · исследование'), $doc ? null : (string) $m['entity_key']);

                    return WorkerOverview::item($no, $obj, $status, $tone,
                        \common\components\i18n\Tr::out((string) $m['detail']), (int) $m['created_at'], (int) $m['created_at'], 100, null, [], $own);
                }, false];

            case 'portal-intake':
                return [(new Query())->from('{{%portal_intake_file}}'), [
                    'active' => ['status' => ['uploaded', 'checking']],
                    'error' => ['or', ['status' => ['failed']], ['and', ['status' => ['uploaded', 'checking']], ['not', ['error' => null]]]],
                ], static function (array $m) {
                    $labels = \common\components\upload\UploadStatus::labelsRu();
                    $stuck = in_array($m['status'], ['uploaded', 'checking'], true) && (string) ($m['error'] ?? '') !== '';
                    $canRetry = $stuck || ($m['status'] === 'failed' && (string) $m['storage_key'] !== '');
                    $tone = ['failed' => 'danger', 'rejected' => 'danger', 'uploaded' => 'info', 'checking' => 'primary', 'review' => 'warning', 'accepted' => 'success', 'done' => 'success'][$m['status']] ?? 'secondary';

                    return WorkerOverview::item('#' . $m['id'], 'пациент ' . \common\components\patient\PatientMoid::of((int) $m['patient_id']) . ($m['kind'] === 'document' ? ' · документ' : ' · исследование'),
                        ($labels[$m['status']] ?? $m['status']) . ($stuck ? ' · сбой, будет повтор' : '') . ((int) $m['result_sent'] === 0 && !in_array($m['status'], ['uploaded', 'checking'], true) ? ' · порталу не сообщено' : ''),
                        $stuck ? 'danger' : $tone, $m['filename'] . ' · попыток ' . (int) $m['attempts'] . ($stuck && (int) $m['retry_after'] > time() ? ' · повтор через ' . ((int) $m['retry_after'] - time()) . ' с' : ''), (int) $m['created_at'], null,
                        in_array($m['status'], ['review', 'accepted', 'done', 'rejected', 'duplicate'], true) ? 100 : null, $m['error'],
                        $canRetry ? WorkerJobs::actions('portal-intake', $stuck ? 'stuck' : 'failed') : []);
                }, false];
        }
        throw new \InvalidArgumentException('Нет истории заданий у воркера «' . $worker . '».');
    }
}
