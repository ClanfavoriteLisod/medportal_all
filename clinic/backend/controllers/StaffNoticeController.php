<?php

namespace backend\controllers;

use common\components\notify\StaffPrefs;
use common\models\StaffNotification;
use Medportal\Core\Models\User;
use Yii;
use yii\web\MethodNotAllowedHttpException;
use yii\web\NotFoundHttpException;
use Medportal\Core\Backend\SecuredController;

/**
 * Уведомления для IT: воркер завершил проход с ошибкой или молчит, нет связи с PACS, хранилищем, порталом, МИС и LDAP, мало места на диске,
 * просрочены сроки хранения (проверки делает воркер staff-notifier), а также письма о них. Каждый видит свои уведомления.
 * Доступ — право manageSystem (общие правила в SecuredController); изменяющие действия — только POST.
 */
class StaffNoticeController extends SecuredController
{
    private const PER_PAGE = 50;

    /** Список уведомлений пользователя (все или непрочитанные). Настройки — отдельная страница (actionSettings). */
    public function actionIndex(string $filter = 'all', int $page = 1)
    {
        $uid = (int) Yii::$app->user->id;
        $filter = $filter === 'unread' ? 'unread' : 'all';
        $q = StaffNotification::inbox($uid);
        if ($filter === 'unread') {
            $q->andWhere(['read_at' => null]);
        }
        $total = (int) (clone $q)->count();
        $pages = (int) max(1, ceil($total / self::PER_PAGE));
        $page = max(1, min($page, $pages));
        $rows = $q->orderBy(['id' => SORT_DESC])->offset(($page - 1) * self::PER_PAGE)->limit(self::PER_PAGE)->all();

        return $this->render('index', [
            'rows' => $rows, 'filter' => $filter, 'page' => $page, 'pages' => $pages, 'unread' => StaffNotification::unreadCount($uid),
        ]);
    }

    /** Отметить одно прочитанным. */
    public function actionRead()
    {
        $this->post();
        StaffNotification::updateAll(['read_at' => time()], ['id' => (int) Yii::$app->request->post('id'), 'user_id' => (int) Yii::$app->user->id, 'read_at' => null]);

        return $this->redirect(Yii::$app->request->referrer ?: ['index']);
    }

    /** Отметить все прочитанными. */
    public function actionReadAll()
    {
        $this->post();
        StaffNotification::updateAll(['read_at' => time()], ['user_id' => (int) Yii::$app->user->id, 'read_at' => null]);

        return $this->redirect(['index']);
    }

    /** Настройки уведомлений всех сотрудников, которым они положены (мед.администраторы и IT): сводка и переход к правке каждого. */
    public function actionSettings()
    {
        $unread = StaffNotification::unreadCount((int) Yii::$app->user->id);
        $rows = [];
        foreach (User::find()->where(['status' => User::STATUS_ACTIVE])->with('profile')->all() as $u) {
            $kinds = StaffPrefs::kindsFor((int) $u->id);
            if ($kinds === []) {
                continue;
            }
            $f = StaffPrefs::form((int) $u->id);
            $own = 0;
            foreach ($f['kinds'] as $k) {
                $own += $k['channel'] !== '' ? 1 : 0;
            }
            $rows[] = [
                'id' => (int) $u->id, 'name' => (string) $u->displayName, 'username' => (string) $u->username,
                'audiences' => array_values(array_unique(array_column($kinds, 'audience'))),
                'default' => $f['default'], 'own' => $own, 'total' => count($kinds), 'email' => $f['email'],
            ];
        }
        usort($rows, static fn (array $a, array $b): int => strcmp(mb_strtolower($a['name']), mb_strtolower($b['name'])));

        return $this->render('settings', ['rows' => $rows, 'channels' => StaffPrefs::channels(), 'unread' => $unread, 'me' => (int) Yii::$app->user->id, 'emailGlobal' => (bool) Yii::$app->settings->get('notify.staff_email')]);
    }

    /** Настройки одного сотрудника: куда присылать — по умолчанию и по видам. */
    public function actionUser(int $id)
    {
        $user = User::findOne(['id' => $id, 'status' => User::STATUS_ACTIVE]) ?? throw new NotFoundHttpException('Пользователь не найден.');
        if (StaffPrefs::kindsFor($id) === []) {
            throw new NotFoundHttpException('Этому пользователю уведомления не положены: нет прав мед.администратора или администратора системы.');
        }
        $req = Yii::$app->request;
        if ($req->isPost) {
            StaffPrefs::save($id, (string) $req->post('default', StaffPrefs::PORTAL), (array) $req->post('kinds', []));
            Yii::info('Настройки уведомлений пользователя #' . $id . ' (' . $user->username . ') изменил #' . (int) Yii::$app->user->id, 'staff-notice');
            Yii::$app->session->setFlash('success', 'Настройки сохранены: ' . $user->displayName . '.');

            return $this->redirect(['settings']);
        }

        return $this->render('user', ['user' => $user, 'prefs' => StaffPrefs::form($id), 'unread' => StaffNotification::unreadCount((int) Yii::$app->user->id), 'self' => $id === (int) Yii::$app->user->id]);
    }

    /** Одно значение «по умолчанию» сразу нескольким отмеченным сотрудникам (личные переопределения по видам остаются). */
    public function actionBulk()
    {
        $this->post();
        $req = Yii::$app->request;
        $channel = (string) $req->post('channel', '');
        $ids = array_map('intval', (array) $req->post('ids', []));
        if (!isset(StaffPrefs::channels()[$channel]) || $ids === []) {
            Yii::$app->session->setFlash('danger', 'Отметьте сотрудников и выберите, куда присылать.');

            return $this->redirect(['settings']);
        }
        $n = StaffPrefs::saveDefaultFor($ids, $channel);
        Yii::info('Канал по умолчанию «' . $channel . '» установлен пользователям: ' . implode(',', $ids) . '; изменил #' . (int) Yii::$app->user->id, 'staff-notice');
        Yii::$app->session->setFlash('success', 'Канал по умолчанию изменён у сотрудников: ' . $n . '.');

        return $this->redirect(['settings']);
    }

    private function post(): void
    {
        if (!Yii::$app->request->isPost) {
            throw new MethodNotAllowedHttpException('Только POST.');
        }
    }
}
