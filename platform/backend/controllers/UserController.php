<?php

namespace backend\controllers;

use backend\models\search\UserSearch;
use backend\models\UserForm;
use common\models\User;
use Yii;
use yii\helpers\ArrayHelper;
use yii\web\NotFoundHttpException;

/**
 * Управление пользователями (учётки входа в Backend/Frontend) и их ролями RBAC.
 * Доступ — по правилам SecuredController (manageSystem).
 */
class UserController extends SecuredController
{
    public function actionIndex()
    {
        $searchModel = new UserSearch();
        $dataProvider = $searchModel->search(Yii::$app->request->queryParams);

        return $this->render('index', [
            'searchModel' => $searchModel,
            'dataProvider' => $dataProvider,
            'roleNames' => ArrayHelper::map(Yii::$app->authManager->getRoles(), 'name', 'name'),
        ]);
    }

    public function actionCreate()
    {
        $model = new UserForm();

        if ($model->load(Yii::$app->request->post()) && $model->save()) {
            Yii::$app->session->setFlash('success', 'Пользователь создан.');

            return $this->redirect(['index']);
        }

        return $this->render('create', [
            'model' => $model,
            'roleOptions' => $this->roleOptions(),
        ]);
    }

    public function actionUpdate(int $id)
    {
        $model = new UserForm($this->findModel($id));

        if ($model->load(Yii::$app->request->post()) && $model->save()) {
            Yii::$app->session->setFlash('success', 'Пользователь обновлён.');

            return $this->redirect(['index']);
        }

        return $this->render('update', [
            'model' => $model,
            'roleOptions' => $this->roleOptions(),
        ]);
    }

    public function actionDelete(int $id)
    {
        $user = $this->findModel($id);

        if ($user->id === (int) Yii::$app->user->id) {
            Yii::$app->session->setFlash('error', 'Нельзя удалить самого себя.');

            return $this->redirect(['index']);
        }

        $isActiveAdmin = $user->status === User::STATUS_ACTIVE
            && isset(Yii::$app->authManager->getRolesByUser($user->id)['admin']);
        if ($isActiveAdmin && User::countOtherActiveAdmins($user->id) === 0) {
            Yii::$app->session->setFlash('error', 'Это последний активный администратор — удалить нельзя.');

            return $this->redirect(['index']);
        }

        Yii::$app->authManager->revokeAll($user->id);
        $user->delete();
        Yii::$app->session->setFlash('success', 'Пользователь удалён.');

        return $this->redirect(['index']);
    }

    /** имя роли => "имя — описание" для чекбоксов в форме */
    private function roleOptions(): array
    {
        $options = [];
        foreach (Yii::$app->authManager->getRoles() as $role) {
            $options[$role->name] = $role->name . ($role->description ? " — {$role->description}" : '');
        }

        return $options;
    }

    protected function findModel(int $id): User
    {
        $model = User::findOne($id);
        if ($model === null) {
            throw new NotFoundHttpException('Пользователь не найден.');
        }

        return $model;
    }
}
