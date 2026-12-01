<?php
// namespace frontend\modules\api\v1\controllers

namespace frontend\modules\api\v1\controllers;

use common\components\notify\StaffContacts;
use common\components\notify\StaffPrefs;
use common\components\notify\StaffNotice;
use common\models\StaffNotification;
use Yii;

/**
 * Уведомления сотрудника (колокольчик и страница «Сповіщення»): только свои, чужие не видны.
 *   GET /inbox?filter=all|unread&page=&per_page= — уведомления, новые первыми; meta: unread, total, email (адрес для писем), email_global (письма включены в системе);
 *   GET /inbox/count — {unread}: для значка на колокольчике (дёшево, опрашивать раз в минуту);
 *   POST /inbox/read {ids:[…]} — отметить прочитанными; POST /inbox/read-all — все;
 *   GET /inbox/prefs — куда присылать (везде | только на портале | только на почту | никуда): по умолчанию и по видам уведомлений; PUT /inbox/prefs {default, kinds:{вид: канал|''}} — сохранить.
 * Текст собирается на языке сотрудника (StaffNotice); ФИО пациента отдаётся только здесь, в письмах его нет.
 */
class InboxController extends SecuredController
{
    public function actionIndex()
    {
        $uid = (int) Yii::$app->user->id;
        [$page, $per] = $this->paging();
        $q = StaffNotification::inbox($uid);
        if ((string) Yii::$app->request->get('filter', 'all') === 'unread') {
            $q->andWhere(['read_at' => null]);
        }
        $total = (int) (clone $q)->count();
        $rows = $q->orderBy(['id' => SORT_DESC])->offset(($page - 1) * $per)->limit($per)->all();
        $names = StaffNotice::patientNames(array_map(static fn (StaffNotification $r) => (int) $r->patient_id, $rows));

        return $this->ok(array_map(fn (StaffNotification $r): array => $this->row($r, $names), $rows), [
            'total' => $total, 'page' => $page, 'per_page' => $per, 'unread' => StaffNotification::unreadCount($uid),
            'email' => StaffContacts::email($uid), 'email_global' => (bool) Yii::$app->settings->get('notify.staff_email'),
        ]);
    }

    public function actionCount()
    {
        return $this->ok(['unread' => StaffNotification::unreadCount((int) Yii::$app->user->id)]);
    }

    public function actionRead()
    {
        $ids = array_values(array_filter(array_map('intval', (array) ($this->body()['ids'] ?? []))));
        if ($ids !== []) {
            StaffNotification::updateAll(['read_at' => time()], ['and', ['user_id' => (int) Yii::$app->user->id, 'read_at' => null], ['id' => $ids]]);
        }

        return $this->ok(['unread' => StaffNotification::unreadCount((int) Yii::$app->user->id)]);
    }

    public function actionReadAll()
    {
        StaffNotification::updateAll(['read_at' => time()], ['user_id' => (int) Yii::$app->user->id, 'read_at' => null]);

        return $this->ok(['unread' => 0]);
    }

    /** GET — настройки: куда присылать по умолчанию и по видам; PUT {default, kinds:{вид: канал|''}} — сохранить. */
    public function actionPrefs()
    {
        $uid = (int) Yii::$app->user->id;
        if (Yii::$app->request->isPut) {
            $b = $this->body();
            StaffPrefs::save($uid, (string) ($b['default'] ?? StaffPrefs::PORTAL), (array) ($b['kinds'] ?? []));
        }

        return $this->ok(StaffPrefs::form($uid));
    }

    /** @param array<int,string> $names */
    private function row(StaffNotification $r, array $names): array
    {
        $t = StaffNotice::render($r->kind, $r->paramsArray());

        return [
            'id' => (int) $r->id, 'kind' => $r->kind, 'audience' => $r->audience, 'severity' => $r->severity, 'title' => $t['title'], 'text' => $t['text'],
            'patient' => $r->patient_id ? ['id' => (int) $r->patient_id, 'name' => $names[(int) $r->patient_id] ?? null] : null,
            'study_iuid' => $r->study_iuid, 'created_at' => (int) $r->created_at, 'read_at' => $r->read_at !== null ? (int) $r->read_at : null,
        ];
    }
}
