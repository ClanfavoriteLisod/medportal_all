<?php

namespace backend\controllers;

use common\models\AccessGroup;
use common\models\AuditLog;
use common\models\Workplace;
use common\modules\ModuleRegistry;
use Yii;
use yii\web\MethodNotAllowedHttpException;
use yii\web\NotFoundHttpException;

/**
 * Рабочие места (spec/MODULES.md, раздел 5): список, создание, правка, удаление. Доступ к экземпляру — право `workplace.<код>`,
 * которое отмечается здесь у групп доступа (то же видно в карточке группы). Доступ к странице — правила SecuredController (manageSystem).
 */
class WorkplaceController extends SecuredController
{
    public function actionIndex()
    {
        return $this->render('index', [
            'items' => Workplace::find()->orderBy(['title' => SORT_ASC])->all(),
            'moduleOn' => ModuleRegistry::isEnabled('workplace'),
        ]);
    }

    public function actionCreate()
    {
        return $this->form(new Workplace(['enabled' => true]));
    }

    public function actionUpdate(int $id)
    {
        return $this->form($this->find($id));
    }

    public function actionDelete(int $id)
    {
        if (!Yii::$app->request->isPost) {
            throw new MethodNotAllowedHttpException('Только POST.');
        }
        $w = $this->find($id);
        $auth = Yii::$app->authManager;
        $p = $auth->getPermission($w->permission());
        if ($p !== null) {
            $auth->remove($p);
        }
        $w->delete();
        AuditLog::log('workplace', (string) $w->code, AuditLog::ACTION_DELETE, ['title' => $w->title]);
        Yii::$app->session->setFlash('success', 'Рабочее место «' . $w->title . '» удалено, право ' . $w->permission() . ' снято со всех групп.');

        return $this->redirect(['index']);
    }

    private function form(Workplace $w)
    {
        $request = Yii::$app->request;
        $auth = Yii::$app->authManager;
        $groups = AccessGroup::find()->orderBy(['title' => SORT_ASC])->all();
        $schema = Workplace::optionSchema();
        $isNew = $w->isNewRecord;
        $granted = [];
        if (!$isNew && ($p = $auth->getPermission($w->permission())) !== null) {
            foreach ($groups as $g) {
                $role = $auth->getRole($g->name);
                if ($role !== null && $auth->hasChild($role, $p)) {
                    $granted[] = $g->name;
                }
            }
        }

        if ($request->isPost) {
            $post = (array) $request->post('Workplace', []);
            $oldCode = $w->code;
            $w->setAttributes([
                'code' => $isNew ? trim((string) ($post['code'] ?? '')) : $w->code, // код = адрес и имя права: после создания не меняется
                'title' => trim((string) ($post['title'] ?? '')),
                'enabled' => (bool) ($post['enabled'] ?? false),
            ]);
            // настройки модулей: только описанные модулями (AppModule::workplaceSettings()); прочие ключи прежних значений сохраняются
            $values = $w->optionValues();
            foreach ((array) $request->post('options', []) as $key => $value) {
                $def = $schema[$key] ?? null;
                if ($def === null) {
                    continue;
                }
                $values[$key] = match ($def['type'] ?? 'string') {
                    'bool' => (bool) $value,
                    'int' => (int) $value,
                    'enum' => array_key_exists((string) $value, (array) ($def['options'] ?? [])) ? (string) $value : ($def['default'] ?? null),
                    'groups' => array_values(array_intersect((array) $value, array_map(static fn ($g) => $g->name, $groups))),
                    default => trim((string) $value),
                };
            }
            $w->options = $values === [] ? null : json_encode($values, JSON_UNESCAPED_UNICODE);
            $want = array_values(array_intersect((array) $request->post('groups', []), array_map(static fn ($g) => $g->name, $groups)));
            if ($w->validate()) {
                $tx = Yii::$app->db->beginTransaction();
                try {
                    $w->save(false);
                    $perm = $auth->getPermission($w->permission());
                    if ($perm === null) {
                        $perm = $auth->createPermission($w->permission());
                        $perm->description = 'Рабочее место «' . $w->title . '»';
                        $auth->add($perm);
                    } elseif ($perm->description !== 'Рабочее место «' . $w->title . '»') {
                        $perm->description = 'Рабочее место «' . $w->title . '»';
                        $auth->update($perm->name, $perm);
                    }
                    foreach ($groups as $g) {
                        $role = $auth->getRole($g->name);
                        if ($role === null) {
                            continue;
                        }
                        $has = $auth->hasChild($role, $perm);
                        if (in_array($g->name, $want, true) && !$has) {
                            $auth->addChild($role, $perm);
                        } elseif (!in_array($g->name, $want, true) && $has) {
                            $auth->removeChild($role, $perm);
                        }
                    }
                    AuditLog::log('workplace', (string) $w->code, $isNew ? AuditLog::ACTION_CREATE : AuditLog::ACTION_UPDATE, ['title' => $w->title, 'groups' => implode(', ', $want)]);
                    if (!$isNew && \common\components\lists\Lists::enabled()) {
                        \backend\controllers\ListsController::saveBindings((array) $request->post('lists', []), $w->listScope());
                    }
                    $tx->commit();
                } catch (\Throwable $e) {
                    $tx->rollBack();
                    throw $e;
                }
                Yii::$app->session->setFlash('success', $isNew ? 'Рабочее место создано: адрес /' . $w->code . ', право ' . $w->permission() . '.' : 'Сохранено.');

                return $this->redirect(['update', 'id' => $w->id]);
            }
            $w->code = $isNew ? $w->code : $oldCode;
            $granted = $want;
        }

        return $this->render('form', ['w' => $w, 'groups' => $groups, 'granted' => $granted, 'schema' => $schema, 'preview' => $isNew ? null : self::preview($w)]);
    }

    /**
     * Что будет на месте по правам его групп: разделы меню и вкладки карточки (подпись => группы, которым видно).
     *
     * @return array{sections: array<string,string[]>, blocks: array<string,string[]>}
     */
    private static function preview(Workplace $w): array
    {
        $auth = Yii::$app->authManager;
        $perms = [];
        foreach ($w->groupNames() as $name) {
            $perms[$name] = $auth->getPermissionsByRole($name);
        }
        $who = static function (?string $perm) use ($perms): array {
            $out = [];
            foreach ($perms as $name => $list) {
                if ($perm === null || isset($list[$perm])) {
                    $out[] = $name;
                }
            }

            return $out;
        };
        $out = ['sections' => [], 'blocks' => []];
        foreach (ModuleRegistry::sections('workplace') as $s) {
            $out['sections'][$s['label']] = $who(ModuleRegistry::actionPermission('medadmin', $s['route']));
        }
        foreach (ModuleRegistry::blocks('medadmin.patient') as $b) {
            $route = $b->route();
            $out['blocks'][$b->label()] = $who($route === null ? null : ModuleRegistry::actionPermission('medadmin', $route));
        }

        return $out;
    }

    private function find(int $id): Workplace
    {
        $w = Workplace::findOne($id);
        if ($w === null) {
            throw new NotFoundHttpException('Рабочее место не найдено.');
        }

        return $w;
    }
}
