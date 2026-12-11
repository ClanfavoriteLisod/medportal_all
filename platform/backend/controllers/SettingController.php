<?php

namespace backend\controllers;

use common\modules\ModuleRegistry;
use InvalidArgumentException;
use Yii;
use yii\web\MethodNotAllowedHttpException;
use yii\web\NotFoundHttpException;

/**
 * Системные настройки (раздел 12 ТЗ): здесь — настройки модуля «Система» и ссылки на модули; настройки модуля — на его странице
 * (backend «Модули», ModuleController). Сохранение и возврат умолчания — общие (save/reset).
 * Доступ — право manageSystem (общие правила в SecuredController).
 */
class SettingController extends SecuredController
{
    /** Настройки модуля «Система» и список модулей с их настройками (настройки модуля — на его странице, backend «Модули»). */
    public function actionIndex()
    {
        $settings = Yii::$app->settings;
        $modules = [];
        foreach (ModuleRegistry::all() as $id => $m) {
            $names = self::namesOf($id);
            if ($id === 'system' || $names === []) {
                continue;
            }
            $changed = count(array_filter($names, static fn (string $n): bool => $settings->isCustomized($n)));
            $modules[$id] = ['title' => $m->title(), 'total' => count($names), 'changed' => $changed, 'enabled' => ModuleRegistry::isEnabled($id)];
        }

        return $this->render('index', ['groups' => self::groups('system'), 'modules' => $modules]);
    }

    /**
     * Настройки модуля по группам (settings-groups.php основы, затем app-settings-groups.php приложения): группа => title, rows, advanced.
     * Строка: name, def, value, customized. Настройка без известной группы — в «Прочее».
     */
    public static function groups(string $module): array
    {
        $settings = Yii::$app->settings;
        $titles = [];
        foreach (['@core-pkg/common/config/settings-groups.php', '@common/config/app-settings-groups.php'] as $file) {
            $file = Yii::getAlias($file);
            foreach (is_file($file) ? (array) require $file : [] as $id => $t) {
                // плоский список id => название или вкладка ['title' => …, 'groups' => [id => название]]
                $titles += is_array($t) ? (array) ($t['groups'] ?? []) : [$id => (string) $t];
            }
        }
        $groups = [];
        foreach (array_keys($titles) as $gid) {
            $groups[$gid] = ['title' => $titles[$gid], 'rows' => [], 'advanced' => []];
        }
        foreach (self::namesOf($module) as $name) {
            $def = $settings->definitions()[$name];
            $gid = (string) ($def['group'] ?? '');
            if (!isset($groups[$gid])) {
                $gid = 'other';
                $groups[$gid] ??= ['title' => 'Прочее', 'rows' => [], 'advanced' => []];
            }
            if (!empty($def['editor'])) { // настройку правят на своей странице модуля (редактор): в списке — только кнопка на неё
                $label = (string) ($def['editor']['label'] ?? 'Открыть редактор');
                $groups[$gid]['editors'][$label] = (array) $def['editor']['route']; // маршрут: '/x/y' или ['/x/y', 'param' => …]
                continue;
            }
            $groups[$gid][empty($def['advanced']) ? 'rows' : 'advanced'][] = ['name' => $name, 'def' => $def, 'value' => $settings->get($name), 'customized' => $settings->isCustomized($name)];
        }

        return array_filter($groups, static fn (array $g): bool => $g['rows'] !== [] || $g['advanced'] !== [] || !empty($g['editors']));
    }

    /** @return string[] ключи настроек модуля */
    private static function namesOf(string $module): array
    {
        return array_keys(array_filter(Yii::$app->settings->definitions(), static fn (array $d): bool => ($d['module'] ?? 'system') === $module));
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
        if (($def['options_from'] ?? null) === 'mail_account' && !array_key_exists((string) $value, \common\components\mail\MailAccounts::options())) {
            Yii::$app->session->setFlash('danger', "{$name}: нет такого почтового ящика.");

            return $this->back();
        }
        if (($def['options_from'] ?? null) === 'netshare' && (string) $value !== '' && !array_key_exists((int) $value, \common\models\NetShare::options())) {
            Yii::$app->session->setFlash('danger', "{$name}: нет такого сетевого диска (или он выключен).");

            return $this->back();
        }
        if (is_string($def['options_from'] ?? null) && str_contains($def['options_from'], '::') && is_callable($def['options_from'])
            && !array_key_exists((string) $value, (array) call_user_func($def['options_from'], $def['options_arg'] ?? null))) {
            Yii::$app->session->setFlash('danger', "{$name}: нет такого варианта.");

            return $this->back();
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

    /** Вернуться туда, откуда сохраняли: на страницу модуля или в «Настройки системы», к той же группе. */
    private function back()
    {
        $module = (string) Yii::$app->request->post('module');
        $group = preg_replace('/[^a-z_]/', '', (string) Yii::$app->request->post('group'));
        $anchor = $group !== '' ? 'g-' . $group : null;
        if ($module !== '' && $module !== 'system' && ModuleRegistry::get($module) !== null) {
            return $this->redirect(['/module/view', 'id' => $module, '#' => $anchor]);
        }

        return $this->redirect(['index', '#' => $anchor]);
    }

    /** Действия меняют данные — только POST; общий VerbFilter в SecuredController (behaviors() не переопределяем) знает лишь 'delete'. */
    private function requirePost(): void
    {
        if (!Yii::$app->request->isPost) {
            throw new MethodNotAllowedHttpException('Только POST.');
        }
    }
}
