<?php

namespace backend\controllers;

use InvalidArgumentException;
use Yii;
use yii\web\MethodNotAllowedHttpException;
use yii\web\NotFoundHttpException;

/**
 * Системные настройки (раздел 12 ТЗ): две вкладки («Портал пациента» и «Система клиники»), группы настроек, правка значения, возврат умолчания.
 * Доступ — право manageSystem (общие правила в SecuredController).
 */
class SettingController extends SecuredController
{
    public function actionIndex()
    {
        $settings = Yii::$app->settings;
        $layout = (array) require Yii::getAlias('@common/config/settings-groups.php');
        $tab = self::tab((string) Yii::$app->request->get('tab'), $layout);
        // вкладки -> группы -> строки (обычные и «Дополнительно»); настройка без известной группы попадает в «Прочее» вкладки клиники, чтобы не потеряться
        $tabs = [];
        foreach ($layout as $tabId => $t) {
            $tabs[$tabId] = ['title' => $t['title'], 'total' => 0, 'changed' => 0, 'groups' => []];
            foreach ($t['groups'] as $gid => $gtitle) {
                $tabs[$tabId]['groups'][$gid] = ['title' => $gtitle, 'rows' => [], 'advanced' => []];
            }
        }
        $tabOf = [];
        foreach ($layout as $tabId => $t) {
            foreach (array_keys($t['groups']) as $gid) {
                $tabOf[$gid] = $tabId;
            }
        }
        foreach ($settings->definitions() as $name => $def) {
            $gid = (string) ($def['group'] ?? '');
            $tabId = $tabOf[$gid] ?? 'clinic';
            if (!isset($tabOf[$gid])) {
                $gid = 'other';
                $tabs[$tabId]['groups'][$gid] ??= ['title' => 'Прочее', 'rows' => [], 'advanced' => []];
            }
            $row = ['name' => $name, 'def' => $def, 'value' => $settings->get($name), 'customized' => $settings->isCustomized($name)];
            $tabs[$tabId]['groups'][$gid][empty($def['advanced']) ? 'rows' : 'advanced'][] = $row;
            $tabs[$tabId]['total']++;
            $tabs[$tabId]['changed'] += $row['customized'] ? 1 : 0;
        }

        return $this->render('index', ['tabs' => $tabs, 'tab' => $tab]);
    }

    public function actionSave()
    {
        $this->requirePost();
        $name = (string) Yii::$app->request->post('name');
        $value = Yii::$app->request->post('value');
        $settings = Yii::$app->settings;
        if (!$settings->has($name)) {
            throw new NotFoundHttpException('Нет такой настройки.');
        }
        $def = $settings->definitions()[$name];
        if ($def['type'] === 'bool') {
            $value = $value === '1';
        }
        try {
            $settings->set($name, $value);
            Yii::$app->session->setFlash('success', "Сохранено: {$name}");
        } catch (InvalidArgumentException $e) {
            Yii::$app->session->setFlash('danger', "{$name}: " . $e->getMessage());
        }

        return $this->back();
    }

    public function actionReset()
    {
        $this->requirePost();
        $name = (string) Yii::$app->request->post('name');
        if (!Yii::$app->settings->has($name)) {
            throw new NotFoundHttpException('Нет такой настройки.');
        }
        Yii::$app->settings->reset($name);
        Yii::$app->session->setFlash('success', "Возвращено значение по умолчанию: {$name}");

        return $this->back();
    }

    /** Вернуться на ту же вкладку (и к той же группе), с которой сохраняли. */
    private function back()
    {
        $layout = (array) require Yii::getAlias('@common/config/settings-groups.php');
        $tab = self::tab((string) Yii::$app->request->post('tab'), $layout);
        $group = preg_replace('/[^a-z_]/', '', (string) Yii::$app->request->post('group'));

        return $this->redirect(['index', 'tab' => $tab, '#' => $group !== '' ? 'g-' . $group : null]);
    }

    /** Допустимая вкладка; по умолчанию — «Система клиники». */
    private static function tab(string $tab, array $layout): string
    {
        return isset($layout[$tab]) ? $tab : 'clinic';
    }

    /** Действия меняют данные — только POST; общий VerbFilter в SecuredController (behaviors() не переопределяем) знает лишь 'delete'. */
    private function requirePost(): void
    {
        if (!Yii::$app->request->isPost) {
            throw new MethodNotAllowedHttpException('Только POST.');
        }
    }
}
