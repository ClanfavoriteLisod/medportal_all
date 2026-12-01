<?php

namespace backend\controllers;

use backend\models\AuthItemForm;
use common\models\AuditLog;
use Yii;
use yii\rbac\Item;
use yii\web\NotFoundHttpException;

/**
 * Управление правами RBAC (permissions). Право начинает что-то
 * ограничивать только тогда, когда на него ссылается код — `roles` в
 * AccessControl или `Yii::$app->user->can()`. Встроенные права
 * (manageSystem, accessFrontend) нельзя переименовать/удалить.
 */
class PermissionController extends SecuredController
{
    public function actionIndex()
    {
        $auth = Yii::$app->authManager;
        $permissions = $auth->getPermissions();
        ksort($permissions);
        $roles = $auth->getRoles();

        $rows = [];
        foreach ($permissions as $permission) {
            $inRoles = [];
            foreach ($roles as $role) {
                if ($auth->hasChild($role, $permission)) {
                    $inRoles[] = $role->name;
                }
            }

            $rows[] = [
                'permission' => $permission,
                'roles' => $inRoles,
                'protected' => in_array($permission->name, AuthItemForm::PROTECTED[Item::TYPE_PERMISSION], true),
            ];
        }

        return $this->render('index', ['rows' => $rows]);
    }

    public function actionCreate()
    {
        $model = new AuthItemForm(Item::TYPE_PERMISSION);

        if ($model->load(Yii::$app->request->post()) && $model->save()) {
            Yii::$app->session->setFlash('success', 'Право создано.');

            return $this->redirect(['index']);
        }

        return $this->render('create', ['model' => $model]);
    }

    public function actionUpdate(string $name)
    {
        $model = new AuthItemForm(Item::TYPE_PERMISSION, $this->findPermission($name));

        if ($model->load(Yii::$app->request->post()) && $model->save()) {
            Yii::$app->session->setFlash('success', 'Право обновлено.');

            return $this->redirect(['index']);
        }

        return $this->render('update', ['model' => $model]);
    }

    public function actionDelete(string $name)
    {
        $permission = $this->findPermission($name);

        if (in_array($permission->name, AuthItemForm::PROTECTED[Item::TYPE_PERMISSION], true)) {
            Yii::$app->session->setFlash('error', 'Встроенное право удалить нельзя.');

            return $this->redirect(['index']);
        }

        Yii::$app->authManager->remove($permission);
        AuditLog::log('rbac_permission', $permission->name, AuditLog::ACTION_DELETE);
        Yii::$app->session->setFlash('success', 'Право удалено (и убрано из всех ролей).');

        return $this->redirect(['index']);
    }

    protected function findPermission(string $name): Item
    {
        $permission = Yii::$app->authManager->getPermission($name);
        if ($permission === null) {
            throw new NotFoundHttpException('Право не найдено.');
        }

        return $permission;
    }
}
