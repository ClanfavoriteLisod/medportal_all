<?php

namespace backend\controllers;

use common\models\MedadminPersonal;
use common\models\User;
use Yii;
use yii\web\MethodNotAllowedHttpException;

/**
 * Личные учётки мед.администраторов: в группе каталога (роль medadmin) бывают и общие учётки (отделение, кабинет).
 * Помеченные как личные попадают в список «Администратор» фильтра пациентов. Доступ — право manageSystem (SecuredController).
 */
class MedadminPersonalController extends SecuredController
{
    /** Отметка помощников среди учёток группы medadmin (вручную: в каталоге отдельной группы для них нет). */
    public function actionHelpers()
    {
        if (!Yii::$app->request->isPost) {
            throw new MethodNotAllowedHttpException('POST');
        }
        \common\models\MedadminAssistant::replaceHelpers(array_map('intval', (array) Yii::$app->request->post('helpers', [])));
        Yii::$app->session->setFlash('success', 'Помощники сохранены.');

        return $this->redirect(['index']);
    }

    /** Закрепление помощников за личными мед.администраторами. */
    public function actionAssistants()
    {
        if (!Yii::$app->request->isPost) {
            throw new MethodNotAllowedHttpException('POST');
        }
        \common\models\MedadminAssistant::replaceLinks((array) Yii::$app->request->post('links', []));
        Yii::$app->session->setFlash('success', 'Закрепление помощников сохранено.');

        return $this->redirect(['index']);
    }

    public function actionIndex()
    {
        if (Yii::$app->request->isPost) {
            $candidates = array_map('intval', Yii::$app->authManager->getUserIdsByRole('medadmin'));
            MedadminPersonal::replace($candidates, array_map('intval', (array) Yii::$app->request->post('personal', [])));
            \common\models\MedadminAssistant::prune(); // ставший личным перестаёт быть помощником
            Yii::$app->session->setFlash('success', 'Пометки сохранены.');

            return $this->redirect(['index']);
        }

        $admins = [];
        foreach (User::find()->where(['id' => Yii::$app->authManager->getUserIdsByRole('medadmin'), 'status' => User::STATUS_ACTIVE])->with('profile')->all() as $u) {
            $admins[(int) $u->id] = $u->displayName . ' (' . $u->username . ')';
        }
        asort($admins);

        return $this->render('index', [
            'admins' => $admins, 'personal' => MedadminPersonal::userIds(),
            'candidates' => \common\models\MedadminAssistant::candidates(), 'helpers' => \common\models\MedadminAssistant::markedIds(),
            'helperNames' => \common\models\MedadminAssistant::helperNames(), 'personalNames' => MedadminPersonal::adminNames(), 'links' => \common\models\MedadminAssistant::linksByAdmin(),
        ]);
    }
}
