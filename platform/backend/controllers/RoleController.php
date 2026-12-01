<?php

namespace backend\controllers;

use backend\models\AuthItemForm;
use common\models\AuditLog;
use Yii;
use yii\rbac\Item;
use yii\web\NotFoundHttpException;

/**
 * Управление ролями RBAC и набором прав в каждой роли.
 * Встроенные роли (admin, user) нельзя переименовать/удалить.
 */
class RoleController extends SecuredController
{
    public function actionIndex()
    {
        $auth = Yii::$app->authManager;
        $roles = $auth->getRoles();
        ksort($roles);

        $rows = [];
        foreach ($roles as $role) {
            $rows[] = [
                'role' => $role,
                'permissions' => array_keys(array_filter(
                    $auth->getChildren($role->name),
                    static fn(Item $child) => $child->type === Item::TYPE_PERMISSION
                )),
                'usersCount' => count($auth->getUserIdsByRole($role->name)),
                'protected' => in_array($role->name, AuthItemForm::PROTECTED[Item::TYPE_ROLE], true),
            ];
        }

        return $this->render('index', ['rows' => $rows]);
    }

    public function actionCreate()
    {
        $model = new AuthItemForm(Item::TYPE_ROLE);

        if ($model->load(Yii::$app->request->post()) && $model->save()) {
            Yii::$app->session->setFlash('success', 'Роль создана.');

            return $this->redirect(['index']);
        }

        return $this->render('create', ['model' => $model, 'permissionOptions' => $this->permissionOptions()]);
    }

    public function actionUpdate(string $name)
    {
        $model = new AuthItemForm(Item::TYPE_ROLE, $this->findRole($name));

        if ($model->load(Yii::$app->request->post()) && $model->save()) {
            Yii::$app->session->setFlash('success', 'Роль обновлена.');

            return $this->redirect(['index']);
        }

        return $this->render('update', ['model' => $model, 'permissionOptions' => $this->permissionOptions()]);
    }

    public function actionDelete(string $name)
    {
        $auth = Yii::$app->authManager;
        $role = $this->findRole($name);

        if (in_array($role->name, AuthItemForm::PROTECTED[Item::TYPE_ROLE], true)) {
            Yii::$app->session->setFlash('error', 'Встроенную роль удалить нельзя.');

            return $this->redirect(['index']);
        }

        $usersCount = count($auth->getUserIdsByRole($role->name));
        if ($usersCount > 0) {
            Yii::$app->session->setFlash('error', "Роль назначена пользователям ({$usersCount}) — сначала снимите её с них.");

            return $this->redirect(['index']);
        }

        $auth->remove($role);
        AuditLog::log('rbac_role', $role->name, AuditLog::ACTION_DELETE);
        Yii::$app->session->setFlash('success', 'Роль удалена.');

        return $this->redirect(['index']);
    }

    /** имя права => "имя — описание" для чекбоксов */
    private function permissionOptions(): array
    {
        $options = [];
        foreach (Yii::$app->authManager->getPermissions() as $permission) {
            $options[$permission->name] = $permission->name . ($permission->description ? " — {$permission->description}" : '');
        }

        return $options;
    }

    protected function findRole(string $name): Item
    {
        $role = Yii::$app->authManager->getRole($name);
        if ($role === null) {
            throw new NotFoundHttpException('Роль не найдена.');
        }

        return $role;
    }
}
