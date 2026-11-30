<?php
// namespace frontend\modules\api\v1\controllers

namespace frontend\modules\api\v1\controllers;

use common\components\action\ActionException;
use common\components\retention\RetentionAdmin;
use common\models\Patient;
use frontend\modules\api\v1\resources\RetentionResource;
use Yii;

/**
 * Сроки хранения (только мед.администратор); код — общий `RetentionAdmin`, тот же, что у страницы «Терміни зберігання».
 *   GET /retention?filter=soon|overdue|hidden|requests — архивы исследований и документы по сроку, либо (requests) заявки пациентов «Підготувати образ»;
 *     meta: counts по фильтрам, политики сроков (archive_policy, document_policy и их подписи *_label), soon_days;
 *   POST /retention/expiry {kind: archive|document, id, mode: extend|date|unlimited|restore, value} — продлить на N дней (extend), задать дату РРРР-ММ-ДД (date),
 *     закрепить бессрочно (unlimited) или вернуть скрытое пациенту (restore). Заявки пациентов только читаются: отклонить их нельзя.
 */
class RetentionController extends SecuredController
{
    public function actionIndex()
    {
        $filter = (string) Yii::$app->request->get('filter', 'soon');
        $filter = isset(RetentionAdmin::FILTERS[$filter]) ? $filter : 'soon';
        $now = time();
        $rows = $filter === 'requests' ? [] : RetentionAdmin::items($filter, $now);
        $requests = $filter === 'requests' ? RetentionAdmin::requests() : [];
        $ids = array_values(array_unique(array_merge(array_column($rows, 'patient_id'), array_map(static fn ($r) => (int) $r->patient_id, $requests))));
        $names = $ids === [] ? [] : Patient::namesOf($ids);
        $data = $filter === 'requests'
            ? array_map(static fn ($r): array => RetentionResource::request($r, $names[$r->patient_id] ?? null), $requests)
            : array_map(static fn (array $r): array => RetentionResource::item($r, $names[$r['patient_id']] ?? null), $rows);

        return $this->ok($data, [
            'filter' => $filter,
            'counts' => RetentionAdmin::counts($now),
            'soon_days' => RetentionAdmin::SOON_DAYS,
            'extend_days' => (int) Yii::$app->settings->get('storage.extend_days'),
            'archive_policy' => (string) Yii::$app->settings->get('storage.expiry_policy'),
            'document_policy' => (string) Yii::$app->settings->get('document.expiry_policy'),
            // подписи политик — как в описании страницы на портале («удалить, а пациенту дать кнопку «Підготувати образ»» и т. п.)
            'archive_policy_label' => (string) (Yii::$app->settings->definitions()['storage.expiry_policy']['options'][(string) Yii::$app->settings->get('storage.expiry_policy')] ?? Yii::$app->settings->get('storage.expiry_policy')),
            'document_policy_label' => (string) (Yii::$app->settings->definitions()['document.expiry_policy']['options'][(string) Yii::$app->settings->get('document.expiry_policy')] ?? Yii::$app->settings->get('document.expiry_policy')),
        ]);
    }

    public function actionExpiry()
    {
        $body = $this->body();
        $mode = (string) ($body['mode'] ?? '');
        if (!in_array($mode, ['extend', 'date', 'unlimited', 'restore'], true)) {
            return $this->fail(422, 'invalid', Yii::t('medadmin', 'Неизвестное действие.'), ['mode' => 'extend | date | unlimited | restore']);
        }
        try {
            $item = RetentionAdmin::find((string) ($body['kind'] ?? ''), (int) ($body['id'] ?? 0));
            $message = RetentionAdmin::setExpiry($item, $mode, isset($body['value']) ? (string) $body['value'] : null);
        } catch (ActionException $e) {
            return $this->actionError($e);
        }
        $item->refresh();

        return $this->ok(['message' => $message, 'expires_at' => $item->expires_at !== null ? (int) $item->expires_at : null, 'state' => $item->retention_state]);
    }
}
