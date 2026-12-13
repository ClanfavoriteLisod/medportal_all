<?php

namespace frontend\controllers;

use common\components\notify\StaffPrefs;
use common\components\notify\StaffNotice;
use common\models\StaffNotification;
use Yii;
use yii\web\Response;

/**
 * Уведомления сотрудника («колокольчик» в шапке и страница «Уведомления»): только свои.
 * Отметки «прочитано» и личный выключатель писем — POST (SecuredController).
 */
class InboxController extends StaffController
{
    public function actions(): array
    {
        return ['live-ticket' => \frontend\components\LiveTicketAction::class]; // живые обновления страницы (docs/LIVE.md)
    }

    private const PER_PAGE = 30;

    public function actionIndex(string $filter = 'all', int $page = 1)
    {
        $uid = (int) Yii::$app->user->id;
        $filter = $filter === 'unread' ? 'unread' : 'all';
        $q = StaffNotification::inbox($uid);
        if ($filter === 'unread') {
            $q->andWhere(['read_at' => null]);
        }
        $total = (int) (clone $q)->count();
        $page = max(1, min($page, (int) max(1, ceil($total / self::PER_PAGE))));
        $rows = $q->orderBy(['id' => SORT_DESC])->offset(($page - 1) * self::PER_PAGE)->limit(self::PER_PAGE)->all();

        return $this->render('index', [
            'rows' => $rows, 'names' => StaffNotice::patientNames(array_map(static fn (StaffNotification $r) => (int) $r->patient_id, $rows)),
            'filter' => $filter, 'page' => $page, 'pages' => (int) max(1, ceil($total / self::PER_PAGE)), 'total' => $total,
            'unread' => StaffNotification::unreadCount($uid), 'prefs' => StaffPrefs::form($uid),
        ]);
    }

    /** Число непрочитанных для значка на колокольчике (опрашивает bell.js). */
    public function actionCount()
    {
        Yii::$app->response->format = Response::FORMAT_JSON;

        return ['unread' => StaffNotification::unreadCount((int) Yii::$app->user->id)];
    }

    /** Отметить одно уведомление прочитанным и перейти к пациенту (или назад в список). */
    public function actionRead()
    {
        $id = (int) Yii::$app->request->post('id');
        StaffNotification::updateAll(['read_at' => time()], ['id' => $id, 'user_id' => (int) Yii::$app->user->id, 'read_at' => null]);
        $n = StaffNotification::findOne(['id' => $id, 'user_id' => (int) Yii::$app->user->id]);
        if ($n !== null && $n->patient_id) {
            return $this->redirect(['patient/view', 'id' => (int) $n->patient_id]);
        }

        return $this->redirect(['index']);
    }

    public function actionReadAll()
    {
        StaffNotification::updateAll(['read_at' => time()], ['user_id' => (int) Yii::$app->user->id, 'read_at' => null]);

        return $this->redirect(['index']);
    }

    /** Куда присылать уведомления: по умолчанию и по видам. */
    public function actionPrefs()
    {
        $req = Yii::$app->request;
        StaffPrefs::save((int) Yii::$app->user->id, (string) $req->post('default', StaffPrefs::PORTAL), (array) $req->post('kinds', []));
        Yii::$app->session->setFlash('success', Yii::t('medadmin', 'Настройка сохранена.'));

        return $this->redirect(['index']);
    }
}
