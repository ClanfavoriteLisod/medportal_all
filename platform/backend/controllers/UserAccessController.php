<?php

namespace backend\controllers;

use common\components\rbac\AccessGroups;
use common\models\AccessGroup;
use common\models\User;
use InvalidArgumentException;
use Yii;
use yii\web\MethodNotAllowedHttpException;
use yii\web\NotFoundHttpException;

/**
 * Права пользователей (spec/MODULES.md, раздел 3): в каких группах сотрудник и какие у него личные дополнительные права
 * сверх групп (например, одному врачу отделения — право другого раздела). Доступ — manageSystem (SecuredController).
 */
class UserAccessController extends SecuredController
{
    public function actionIndex()
    {
        $q = trim((string) Yii::$app->request->get('q', ''));
        $query = User::find()->orderBy(['username' => SORT_ASC])->limit(50);
        if ($q !== '') {
            $query->andWhere(['like', 'username', $q]);
        }
        $withGrants = (new \yii\db\Query())->select('user_id')->distinct()->from('{{%access_grant}}')->column();

        return $this->render('index', [
            'q' => $q,
            'users' => $q !== '' ? $query->all() : [],
            'granted' => $withGrants === [] ? [] : User::find()->where(['id' => $withGrants])->orderBy(['username' => SORT_ASC])->all(),
        ]);
    }

    public function actionView(int $id)
    {
        $user = $this->findUser($id);
        $auth = Yii::$app->authManager;
        $roles = array_keys($auth->getRolesByUser($id));
        $groups = AccessGroup::find()->where(['name' => $roles])->indexBy('name')->all();

        return $this->render('view', [
            'user' => $user,
            'roles' => $roles,
            'groups' => $groups,
            'grants' => AccessGroups::grants($id),
            'permissions' => AccessGroups::permissionsByModule(),
        ]);
    }

    public function actionGrant(int $id)
    {
        $this->requirePost();
        $this->findUser($id);
        try {
            AccessGroups::grant($id, (string) Yii::$app->request->post('permission'), (string) Yii::$app->request->post('note'), (int) Yii::$app->user->id);
            Yii::$app->session->setFlash('success', 'Право выдано.');
        } catch (InvalidArgumentException $e) {
            Yii::$app->session->setFlash('danger', $e->getMessage());
        }

        return $this->redirect(['view', 'id' => $id]);
    }

    public function actionRevoke(int $id)
    {
        $this->requirePost();
        $this->findUser($id);
        try {
            AccessGroups::revoke($id, (string) Yii::$app->request->post('permission'));
            Yii::$app->session->setFlash('success', 'Право снято.');
        } catch (InvalidArgumentException $e) {
            Yii::$app->session->setFlash('danger', $e->getMessage());
        }

        return $this->redirect(['view', 'id' => $id]);
    }

    private function findUser(int $id): User
    {
        return User::findOne($id) ?? throw new NotFoundHttpException('Нет такого пользователя.');
    }

    /** Действия меняют данные — только POST; общий VerbFilter в SecuredController знает лишь 'delete'. */
    private function requirePost(): void
    {
        if (!Yii::$app->request->isPost) {
            throw new MethodNotAllowedHttpException('Только POST.');
        }
    }
}
