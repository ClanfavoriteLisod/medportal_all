<?php

namespace backend\controllers;

use common\modules\ModuleRegistry;
use InvalidArgumentException;
use Yii;
use yii\web\MethodNotAllowedHttpException;
use yii\web\NotFoundHttpException;

/**
 * Модули системы (spec/MODULES.md): список, включение/выключение, страница модуля с его настройками.
 * Выключенный модуль: его права — false для всех, воркеры простаивают; данные не удаляются.
 * Доступ — право manageSystem (общие правила в SecuredController).
 */
class ModuleController extends SecuredController
{
    public function actionIndex()
    {
        $settings = Yii::$app->settings->definitions();
        $count = [];
        foreach ($settings as $def) {
            $id = (string) ($def['module'] ?? 'system');
            $count[$id] = ($count[$id] ?? 0) + 1;
        }

        return $this->render('index', ['modules' => ModuleRegistry::all(), 'settingsCount' => $count]);
    }

    public function actionView(string $id)
    {
        $module = ModuleRegistry::get($id) ?? throw new NotFoundHttpException('Нет такого модуля.');
        if ($id === 'system') {
            return $this->redirect(['/setting/index']);
        }

        // свой блок модуля на его странице (например, у «AD / LDAP» — пароль служебной учётки и проверка): views/module/_<id>.php
        // приложения или основы (тема видов: сначала приложение, затем основа)
        $extra = $this->getViewPath() . '/_' . $id . '.php';
        $theme = $this->getView()->theme;
        $extra = $theme !== null ? $theme->applyTo($extra) : $extra;

        return $this->render('view', [
            'module' => $module,
            'enabled' => ModuleRegistry::isEnabled($id),
            'groups' => SettingController::groups($id),
            'dependents' => ModuleRegistry::enabledDependents($id),
            'missing' => ModuleRegistry::disabledRequirements($id),
            'extra' => is_file($extra) ? '_' . $id : null,
        ]);
    }

    public function actionToggle(string $id)
    {
        if (!Yii::$app->request->isPost) {
            throw new MethodNotAllowedHttpException('Только POST.');
        }
        $module = ModuleRegistry::get($id) ?? throw new NotFoundHttpException('Нет такого модуля.');
        $enable = Yii::$app->request->post('enabled') === '1';
        try {
            ModuleRegistry::setEnabled($id, $enable, (int) Yii::$app->user->id);
            Yii::$app->session->setFlash('success', ($enable ? 'Модуль включён: ' : 'Модуль выключен: ') . $module->title()
                . ($module->workers() !== [] ? '. Воркеры подхватят на следующем проходе.' : '.'));
        } catch (InvalidArgumentException $e) {
            Yii::$app->session->setFlash('danger', $e->getMessage());
        }

        return $this->redirect(Yii::$app->request->post('back') === 'view' ? ['view', 'id' => $id] : ['index']);
    }
}
