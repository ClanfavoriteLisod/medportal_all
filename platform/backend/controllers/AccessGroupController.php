<?php

namespace backend\controllers;

use common\components\rbac\AccessGroups;
use common\models\AccessGroup;
use InvalidArgumentException;
use Yii;
use yii\web\MethodNotAllowedHttpException;
use yii\web\NotFoundHttpException;

/**
 * Группы доступа (spec/MODULES.md, раздел 3): группа = роль RBAC + группы каталога (access_group_dn). Права — галочками по модулям.
 * Участники группы каталога получают и теряют роль сами при входе и в ldap-sync (Core, по ldap.groupRoleMap).
 * Доступ — право manageSystem (общие правила в SecuredController).
 */
class AccessGroupController extends SecuredController
{
    public function actionIndex()
    {
        $auth = Yii::$app->authManager;
        $groups = AccessGroup::find()->orderBy(['title' => SORT_ASC])->all();
        $taken = array_map(static fn (AccessGroup $g): string => $g->name, $groups);
        $loose = array_diff_key($auth->getRoles(), array_flip($taken)); // роли без группы: можно оформить группой
        ksort($loose);
        $counts = [];
        foreach ($groups as $g) {
            $counts[$g->name] = [count($auth->getUserIdsByRole($g->name)), count(AccessGroups::rolePermissions($g->name))];
        }

        return $this->render('index', ['groups' => $groups, 'counts' => $counts, 'loose' => $loose]);
    }

    public function actionCreate()
    {
        $model = new AccessGroup();
        $request = Yii::$app->request;
        if ($model->load($request->post()) && $model->validate()) {
            $tx = Yii::$app->db->beginTransaction();
            try {
                $model->save(false);
                AccessGroups::ensureRole($model);
                $tx->commit();
            } catch (\Throwable $e) {
                $tx->rollBack();
                throw $e;
            }
            Yii::$app->session->setFlash('success', 'Группа создана. Отметьте её права.');

            return $this->redirect(['update', 'id' => $model->id]);
        }
        if (!$request->isPost) {
            // из «Выбрать» в поиске по каталогу или из «Сделать группой» у роли без группы
            $model->name = (string) $request->get('name', '');
            $model->title = (string) $request->get('title', '');
            $model->dnText = (string) $request->get('dn', '');
        }
        $q = trim((string) $request->get('q', ''));
        $found = [];
        $searchError = null;
        if ($q !== '') {
            try {
                $found = AccessGroups::searchDirectory($q);
            } catch (\Throwable $e) {
                $searchError = $e->getMessage();
            }
        }

        return $this->render('create', ['model' => $model, 'q' => $q, 'found' => $found, 'searchError' => $searchError]);
    }

    public function actionUpdate(int $id)
    {
        $model = $this->find($id);
        $request = Yii::$app->request;
        if ($request->isPost) {
            $model->title = (string) $request->post('title', $model->title);
            $model->description = (string) $request->post('description', '');
            $model->dnText = (string) $request->post('dns', '');
            if ($model->validate(['title', 'description', 'dnText'])) {
                $tx = Yii::$app->db->beginTransaction();
                try {
                    $model->save(false);
                    AccessGroups::setPermissions($model, (array) $request->post('permissions', []));
                    $tx->commit();
                } catch (\Throwable $e) {
                    $tx->rollBack();
                    throw $e;
                }
                Yii::$app->session->setFlash('success', 'Группа сохранена.');

                return $this->redirect(['update', 'id' => $model->id]);
            }
        }

        $q = trim((string) $request->get('q', ''));
        $found = [];
        $searchError = null;
        if ($q !== '') {
            try {
                $found = AccessGroups::searchDirectory($q);
            } catch (\Throwable $e) {
                $searchError = $e->getMessage();
            }
        }

        return $this->render('update', [
            'model' => $model,
            'q' => $q,
            'found' => $found,
            'searchError' => $searchError,
            'permissions' => AccessGroups::permissionsByModule(),
            'checked' => AccessGroups::rolePermissions($model->name),
            'members' => AccessGroups::members($model->name),
        ]);
    }

    /** Добавить группе группу каталога из поиска. */
    public function actionAddDn(int $id)
    {
        if (!Yii::$app->request->isPost) {
            throw new MethodNotAllowedHttpException('Только POST.');
        }
        $model = $this->find($id);
        $dn = trim((string) Yii::$app->request->post('dn'));
        $model->dnText = implode("\n", array_merge($model->dns(), [$dn]));
        if ($model->validate(['dnText']) && $model->save(false)) {
            Yii::$app->session->setFlash('success', 'Группа каталога добавлена: ' . $dn);
        } else {
            Yii::$app->session->setFlash('danger', implode(' ', $model->getErrorSummary(true)));
        }

        return $this->redirect(['update', 'id' => $id]);
    }

    /** Переименовать группу и её роль (имя как у группы AD). */
    public function actionRename(int $id)
    {
        if (!Yii::$app->request->isPost) {
            throw new MethodNotAllowedHttpException('Только POST.');
        }
        $model = $this->find($id);
        $old = $model->name;
        try {
            AccessGroups::rename($model, (string) Yii::$app->request->post('name', ''));
            if ($model->name !== $old) {
                Yii::$app->session->setFlash('success', 'Роль переименована: ' . $old . ' → ' . $model->name . '. Права, участники и группы каталога сохранены.');
            }
        } catch (InvalidArgumentException $e) {
            Yii::$app->session->setFlash('danger', $e->getMessage());
        }

        return $this->redirect(['update', 'id' => $id]);
    }

    public function actionDelete(int $id)
    {
        if (!Yii::$app->request->isPost) {
            throw new MethodNotAllowedHttpException('Только POST.');
        }
        $model = $this->find($id);
        try {
            AccessGroups::delete($model);
            Yii::$app->session->setFlash('success', 'Группа удалена: ' . $model->title);

            return $this->redirect(['index']);
        } catch (InvalidArgumentException $e) {
            Yii::$app->session->setFlash('danger', $e->getMessage());

            return $this->redirect(['update', 'id' => $id]);
        }
    }

    private function find(int $id): AccessGroup
    {
        return AccessGroup::findOne($id) ?? throw new NotFoundHttpException('Нет такой группы.');
    }
}
