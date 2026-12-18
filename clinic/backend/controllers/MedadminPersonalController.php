<?php

namespace backend\controllers;

use common\models\MedadminPersonal;
use Medportal\Core\Models\User;
use Yii;
use yii\web\MethodNotAllowedHttpException;
use Medportal\Core\Backend\SecuredController;

/**
 * Личные мед.администраторы и помощники — списки модуля «Списки» (выбор здесь), закрепление помощников за администраторами — здесь. Доступ — право manageSystem (SecuredController).
 */
class MedadminPersonalController extends SecuredController
{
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
        \common\models\MedadminAssistant::prune(); // списки могли измениться: закрепления вне списков убираются
        $admins = [];
        foreach (User::find()->where(['id' => MedadminPersonal::medadminIds(), 'status' => User::STATUS_ACTIVE])->with('profile')->all() as $u) {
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
