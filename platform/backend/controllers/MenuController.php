<?php

namespace backend\controllers;

use common\components\web\MenuConfig;
use common\components\web\NavMenu;
use common\models\AuditLog;
use common\modules\ModuleRegistry;
use Yii;
use yii\web\BadRequestHttpException;
use yii\web\MethodNotAllowedHttpException;

/**
 * Редактор меню (модуль «Меню», «Система → Меню»): backend и frontend. Состав по умолчанию — файлы (NavMenu), здесь — правки поверх
 * (MenuConfig): порядок разделов и пунктов, перенос в другой раздел, подписи, скрытие, права на показ, свои разделы и ссылки.
 * Доступ — manageSystem (SecuredController).
 */
class MenuController extends SecuredController
{
    /** Пункты, которые нельзя скрыть или закрыть правом: без них в редактор не попасть. */
    private const LOCKED = ['backend' => ['menu', 'module']];

    public function actionIndex(string $menu = 'backend')
    {
        $menu = $this->menuId($menu);

        return $this->render('index', [
            'menu' => $menu,
            'sections' => NavMenu::catalog('@' . $menu . '/config'),
            'permissions' => $this->authItems(),
            'meta' => MenuConfig::meta($menu),
            'enabled' => ModuleRegistry::isEnabled('menu'),
            'locked' => self::LOCKED[$menu] ?? [],
        ]);
    }

    public function actionSave(string $menu)
    {
        $this->requirePost();
        $menu = $this->menuId($menu);
        $state = json_decode((string) Yii::$app->request->post('state', ''), true);
        if (!is_array($state) || !isset($state['sections']) || !is_array($state['sections'])) {
            throw new BadRequestHttpException('Нет данных меню.');
        }
        [$data, $errors] = $this->normalize($menu, $state);
        if ($errors !== []) {
            Yii::$app->session->setFlash('danger', 'Меню не сохранено: ' . implode(' ', array_unique($errors)));

            return $this->redirect(['index', 'menu' => $menu]);
        }
        MenuConfig::save($menu, $data, (int) Yii::$app->user->id);
        AuditLog::log('menu_config', $menu, AuditLog::ACTION_UPDATE, ['menu' => [null, 'разделов ' . count($data['sections']) . ', пунктов ' . count($data['items'])]]);
        Yii::$app->session->setFlash('success', 'Меню сохранено.');

        return $this->redirect(['index', 'menu' => $menu]);
    }

    public function actionReset(string $menu)
    {
        $this->requirePost();
        $menu = $this->menuId($menu);
        MenuConfig::reset($menu);
        AuditLog::log('menu_config', $menu, AuditLog::ACTION_DELETE);
        Yii::$app->session->setFlash('success', 'Меню возвращено к виду из файлов (правки и свои ссылки удалены).');

        return $this->redirect(['index', 'menu' => $menu]);
    }

    /**
     * Состояние из редактора (разделы по порядку, у каждого — пункты по порядку) → правки MenuConfig.
     *
     * @return array{0: array, 1: list<string>}
     */
    private function normalize(string $menu, array $state): array
    {
        $defaults = NavMenu::defaults('@' . $menu . '/config');
        $known = array_flip($this->authItems());
        $locked = self::LOCKED[$menu] ?? [];
        $errors = [];
        $out = ['sections' => [], 'items' => []];
        $seen = [];
        $checkPerm = function (string $perm, string $where) use ($known, &$errors): string {
            $names = preg_split('/\s*,\s*/', trim($perm), -1, PREG_SPLIT_NO_EMPTY);
            foreach ($names as $n) {
                if (!isset($known[$n])) {
                    $errors[] = $where . ': нет права или роли «' . $n . '».';
                }
            }

            return implode(', ', $names);
        };
        foreach (array_values($state['sections']) as $si => $s) {
            $key = (string) ($s['key'] ?? '');
            $custom = !empty($s['custom']);
            if (!preg_match('/^[A-Za-z0-9_.-]{1,64}$/', $key) || isset($out['sections'][$key]) || (!$custom && !isset($defaults['sections'][$key])) || ($custom && !str_starts_with($key, 'c-'))) {
                continue;
            }
            $title = mb_substr(trim((string) ($s['title'] ?? '')), 0, 128);
            if ($custom && $title === '') {
                $errors[] = 'У своего раздела нужно название.';
            }
            $row = ['order' => ($si + 1) * 10];
            if ($title !== '' && ($custom || $title !== $defaults['sections'][$key])) {
                $row['title'] = $title;
            }
            if (!empty($s['hidden'])) {
                $row['hidden'] = true;
            }
            $perm = $checkPerm((string) ($s['permission'] ?? ''), 'Раздел «' . ($title ?: $key) . '»');
            if ($perm !== '') {
                $row['permission'] = $perm;
            }
            if ($custom) {
                $row['custom'] = true;
            }
            $out['sections'][$key] = $row;
            foreach (array_values((array) ($s['items'] ?? [])) as $ii => $it) {
                $ikey = (string) ($it['key'] ?? '');
                $icustom = !empty($it['custom']);
                if (!preg_match('/^[A-Za-z0-9_.-]{1,64}$/', $ikey) || isset($seen[$ikey]) || (!$icustom && !isset($defaults['items'][$ikey])) || ($icustom && !str_starts_with($ikey, 'c-'))) {
                    continue;
                }
                $seen[$ikey] = true;
                $label = mb_substr(trim((string) ($it['label'] ?? '')), 0, 128);
                $irow = ['sort' => ($ii + 1) * 10];
                if ($icustom || $key !== $defaults['items'][$ikey]) {
                    $irow['section'] = $key;
                }
                if ($label !== '') {
                    $irow['label'] = $label;
                }
                $what = 'Пункт «' . ($label ?: $ikey) . '»';
                if (!empty($it['hidden'])) {
                    if (in_array($ikey, $locked, true)) {
                        $errors[] = $what . ' нельзя скрыть: без него не открыть редактор.';
                    }
                    $irow['hidden'] = true;
                }
                $perm = $checkPerm((string) ($it['permission'] ?? ''), $what);
                if ($perm !== '') {
                    if (in_array($ikey, $locked, true)) {
                        $errors[] = $what . ' нельзя закрыть правом: без него не открыть редактор.';
                    }
                    $irow['permission'] = $perm;
                }
                if ($icustom) {
                    $url = trim((string) ($it['url'] ?? ''));
                    if ($label === '') {
                        $errors[] = 'У своей ссылки нужна подпись.';
                    }
                    if (!preg_match('#^https?://[^\s"<>]+$#i', $url) && !preg_match('#^/?[a-z0-9][a-z0-9/_-]*(\?[A-Za-z0-9_=&%.\-]*)?$#', $url)) {
                        $errors[] = $what . ': адрес — маршрут (netshare/index, /module/view?id=menu) или https://…';
                    }
                    $irow['url'] = $url;
                    $irow['custom'] = true;
                }
                $out['items'][$ikey] = $irow;
            }
        }

        return [$out, $errors];
    }

    /** @return list<string> права и роли RBAC */
    private function authItems(): array
    {
        $am = Yii::$app->authManager;
        $names = array_merge(array_keys($am->getPermissions()), array_keys($am->getRoles()));
        sort($names);

        return $names;
    }

    private function menuId(string $menu): string
    {
        if (!isset(MenuConfig::MENUS[$menu])) {
            throw new BadRequestHttpException('Нет такого меню.');
        }

        return $menu;
    }

    private function requirePost(): void
    {
        if (!Yii::$app->request->isPost) {
            throw new MethodNotAllowedHttpException('Только POST.');
        }
    }
}
