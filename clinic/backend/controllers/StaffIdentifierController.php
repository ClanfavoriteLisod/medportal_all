<?php

namespace backend\controllers;

use common\models\Branch;
use common\models\StaffBranchId;
use Medportal\Core\Models\User;
use Yii;
use yii\helpers\ArrayHelper;
use yii\web\MethodNotAllowedHttpException;
use yii\web\NotFoundHttpException;
use Medportal\Core\Backend\SecuredController;

/**
 * Идентификаторы сотрудников в МИС подразделений (А-21): кто из пользователей системы — какой «ответственный
 * администратор» в МИС главной клиники и филиала. Нужны для сопоставления ответственного из МИС с учётной записью (А-20).
 * Доступ — право manageSystem (общие правила в SecuredController).
 */
class StaffIdentifierController extends SecuredController
{
    public function actionIndex()
    {
        $model = new StaffBranchId();
        if (Yii::$app->request->isPost && $model->load(Yii::$app->request->post())) {
            // «сохранить» заменяет идентификатор в том же подразделении, а не падает на дубле
            $existing = StaffBranchId::findOne(['user_id' => $model->user_id, 'branch_id' => $model->branch_id]);
            if ($existing !== null) {
                $existing->mis_staff_id = $model->mis_staff_id;
                $model = $existing;
            }
            if ($model->save()) {
                Yii::$app->session->setFlash('success', 'Идентификатор сохранён.');

                return $this->redirect(['index']);
            }
        }

        $rows = StaffBranchId::find()->with(['user.profile', 'branch'])->orderBy(['branch_id' => SORT_ASC, 'user_id' => SORT_ASC])->all();
        $users = ArrayHelper::map(User::find()->with('profile')->orderBy('username')->all(), 'id', fn (User $u) => $u->displayName . ' (' . $u->username . ')');
        $branches = ArrayHelper::map(Branch::find()->where(['active' => 1])->orderBy('id')->all(), 'id', 'name'); // и архивные МИС: пользователи старой МИС — тоже сотрудники

        return $this->render('index', ['model' => $model, 'rows' => $rows, 'users' => $users, 'branches' => $branches]);
    }

    public function actionDelete(int $id)
    {
        if (!Yii::$app->request->isPost) {
            throw new MethodNotAllowedHttpException('Только POST.');
        }
        $row = StaffBranchId::findOne($id) ?? throw new NotFoundHttpException('Не найдено.');
        $row->delete();
        Yii::$app->session->setFlash('success', 'Идентификатор удалён.');

        return $this->redirect(['index']);
    }
}
