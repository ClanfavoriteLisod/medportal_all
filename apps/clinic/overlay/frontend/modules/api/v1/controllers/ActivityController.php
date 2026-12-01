<?php
// namespace frontend\modules\api\v1\controllers

namespace frontend\modules\api\v1\controllers;

use common\components\patient\EventText;
use common\models\Patient;
use common\models\PatientEvent;
use common\models\PortalActivity;
use common\models\User;
use Yii;

/**
 * Журналы (только чтение; мед.администратор).
 *   GET /patients/{id}/events — журнал действий сотрудников и системы по пациенту (кабинет, исследования, документы), новые первыми;
 *   GET /patients/{id}/activity — действия пациента на портале (входы, скачивания, ссылки, настройки); ?group=logins|failures|files|account|share|views;
 *   GET /activity — то же по всем пациентам (последние 300), ?group=&patient=; только IT (manageSystem); в каждой записи patient {id, name}, в meta — patient_name.
 * Журнал сотрудников можно сузить до одного объекта: ?entity=study|document|cabinet|upload и ?key= (UID исследования, id документа); в ответе text — событие
 * с подписью исследования вместо UID, section — название раздела.
 * Постраничная подгрузка (курсор по id, новые первыми): ?limit= (до 100; для журналов пациента по умолчанию 30) и ?before=<id последней полученной записи>;
 * в meta: has_more и next_before — с ним клиент запрашивает следующую порцию, когда прокрутка дошла до конца.
 * Просмотры разделов портала (`page.view`) показываются только в группе views: иначе они забивают журнал.
 */
class ActivityController extends SecuredController
{
    private const LIMIT_PATIENT = 30;
    private const LIMIT_ALL = 300;
    private const LIMIT_MAX = 100;

    public function actionEvents(int $id)
    {
        $patient = $this->findPatient($id);
        [$limit, $before] = $this->cursor(self::LIMIT_PATIENT);
        $q = PatientEvent::find()->where(['patient_id' => $patient->id])->orderBy(['id' => SORT_DESC])->limit($limit + 1);
        $entity = (string) Yii::$app->request->get('entity', '');
        if ($entity !== '') {
            $q->andWhere(['entity' => $entity]);
            $key = (string) Yii::$app->request->get('key', '');
            if ($key !== '') {
                $q->andWhere(['entity_key' => $key]);
            }
        }
        if ($before > 0) {
            $q->andWhere(['<', 'id', $before]);
        }
        $rows = $q->all();
        $more = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        $labels = EventText::labels((int) $patient->id, array_map(static fn ($e) => (string) $e->detail, $rows));
        $users = User::find()->where(['id' => array_values(array_unique(array_filter(array_map(static fn ($e) => $e->user_id, $rows))))])->indexBy('id')->all();

        return $this->ok(array_map(static fn (PatientEvent $e): array => [
            'id' => (int) $e->id,
            'entity' => (string) $e->entity,
            'entity_key' => (string) $e->entity_key,
            'action' => (string) $e->action,
            'detail' => $e->detail,
            'text' => EventText::replace($e->detail, $labels),
            'section' => EventText::section((string) $e->entity),
            'user' => $e->user_id === null ? null : ['id' => (int) $e->user_id, 'name' => isset($users[$e->user_id]) ? $users[$e->user_id]->getDisplayName() : null],
            'created_at' => (int) $e->created_at,
        ], $rows), ['limit' => $limit] + $this->more($more, $rows));
    }

    public function actionPatient(int $id)
    {
        $patient = $this->findPatient($id);

        return $this->feed((int) $patient->id, self::LIMIT_PATIENT);
    }

    public function actionIndex()
    {
        return $this->feed((int) Yii::$app->request->get('patient'), self::LIMIT_ALL);
    }

    /** События портала по фильтру группы и пациента: тип, подпись для показа, признак предупреждения, пациент. */
    private function feed(int $patientId, int $default): array
    {
        [$limit, $before] = $this->cursor($default);
        $group = (string) Yii::$app->request->get('group', '');
        $q = PortalActivity::find()->orderBy(['id' => SORT_DESC])->limit($limit + 1);
        if ($before > 0) {
            $q->andWhere(['<', 'id', $before]);
        }
        if (isset(PortalActivity::GROUPS[$group])) {
            $q->andWhere(['type' => PortalActivity::GROUPS[$group]]);
        } else {
            $group = '';
            $q->andWhere(['<>', 'type', 'page.view']);
        }
        if ($patientId > 0) {
            $q->andWhere(['patient_id' => $patientId]);
        }
        $rows = $q->all();
        $more = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        $names = PortalActivity::names($rows);
        $ids = array_values(array_filter(array_unique(array_map(static fn (PortalActivity $a): int => (int) $a->patient_id, $rows))));
        $patients = $ids === [] ? [] : Patient::find()->where(['id' => $ids])->indexBy('id')->all();
        $one = $patientId > 0 ? Patient::findOne($patientId) : null;

        return $this->ok(array_map(static fn (PortalActivity $a): array => [
            'patient' => isset($patients[(int) $a->patient_id]) ? ['id' => (int) $a->patient_id, 'name' => $patients[(int) $a->patient_id]->fullname ?: $patients[(int) $a->patient_id]->moid] : null,
            'id' => (int) $a->id,
            'type' => (string) $a->type,
            'label' => $a->label($names),
            'warning' => $a->isWarning(),
            'patient_id' => $a->patient_id !== null ? (int) $a->patient_id : null,
            'uid' => $a->uid,
            'ip' => (string) ($a->info()['ip'] ?? ''),
            'created_at' => (int) $a->created_at,
        ], $rows), ['group' => $group, 'limit' => $limit, 'patient_name' => $one !== null ? ($one->fullname ?: $one->moid) : null] + $this->more($more, $rows));
    }

    /** Размер порции и курсор из запроса: limit (1…100, иначе значение по умолчанию) и before (id последней полученной записи). */
    private function cursor(int $default): array
    {
        $limit = (int) Yii::$app->request->get('limit', $default);
        $limit = $limit >= 1 ? min($limit, max(self::LIMIT_MAX, $default)) : $default;

        return [$limit, max(0, (int) Yii::$app->request->get('before'))];
    }

    /** Признак «есть ещё» и курсор следующей порции для meta ответа. */
    private function more(bool $more, array $rows): array
    {
        return ['has_more' => $more, 'next_before' => $more && $rows !== [] ? (int) end($rows)->id : null];
    }
}
