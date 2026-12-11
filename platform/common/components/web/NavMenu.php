<?php
// namespace common\components\web

declare(strict_types=1);

namespace common\components\web;

use common\modules\ModuleRegistry;
use Yii;

/**
 * Боковое меню backend и frontend: разделы основы (`<app>/config/menu.php`) + дополнения приложения (`<app>/config/app-menu.php`)
 * + правки из редактора (модуль «Меню», MenuConfig).
 *
 * Формат обоих файлов — разделы по ключу:
 *   'system' => ['title' => 'Система', 'order' => 20, 'items' => [
 *       'setting' => ['label' => 'Настройки системы', 'route' => 'setting/index'],
 *   ]],
 * Приложение под тем же ключом дополняет или меняет раздел и пункт (новые пункты — в конец раздела, `'before' => '<ключ пункта>'` —
 * перед указанным), новым ключом — добавляет раздел. Разделы идут по `order` (по умолчанию 50), при равном — в порядке файлов.
 * У пункта: `label` — строка или функция (подпись со счётчиком), `route` — маршрут без «/», `visible` — false скрывает пункт,
 * `module` — id модуля: пункт виден, только пока модуль включён (backend → Модули), `permission` — права/роли через запятую (любое).
 * Ключи пунктов уникальны в пределах меню (по ним редактор переносит пункт между разделами).
 *
 * Редактор (`<app>/config/menu-catalog.php`, если есть, заменяет app-menu.php для списка в редакторе — там все возможные пункты
 * без отбора по пользователю): порядок разделов и пунктов, перенос пункта в другой раздел, подпись, скрытие, права на показ,
 * свои разделы и ссылки. Пункт, добавленный в файлы позже, стоит в конце своего раздела, пока его не передвинут.
 */
final class NavMenu
{
    /**
     * Меню для текущего пользователя.
     *
     * @param string $configDir каталог конфигурации (`@backend/config`, `@frontend/config`)
     * @return list<array{title:string,items:list<array{label:string,route:string,url?:string|array,external?:bool}>}>
     */
    public static function sections(string $configDir): array
    {
        $out = [];
        foreach (self::build(self::files($configDir, false), MenuConfig::get(MenuConfig::idForDir($configDir))) as $sec) {
            if ($sec['hidden'] || !self::allowed($sec['permission'])) {
                continue;
            }
            $items = [];
            foreach ($sec['items'] as $it) {
                if ($it['hidden'] || !$it['visible'] || !self::allowed($it['permission'])
                    || ($it['module'] !== '' && !ModuleRegistry::isEnabled($it['module']))
                    || ($it['route'] === '' && $it['url'] === null)) {
                    continue;
                }
                $row = ['label' => self::label($it['label']), 'route' => $it['route']];
                if ($it['url'] !== null) {
                    $row['url'] = $it['url'];
                    $row['external'] = is_string($it['url']);
                }
                $items[] = $row;
            }
            if ($items !== []) {
                $out[] = ['title' => $sec['title'], 'items' => $items];
            }
        }

        return $out;
    }

    /**
     * Всё меню для редактора: разделы и пункты в текущем порядке, со скрытыми, подписями по умолчанию и правками.
     *
     * @return list<array> разделы: key, title, default_title, hidden, permission, custom, items[key, label, default_label, route, url_text, section, default_section, hidden, permission, custom, module]
     */
    public static function catalog(string $configDir): array
    {
        $out = [];
        foreach (self::build(self::files($configDir, true), MenuConfig::get(MenuConfig::idForDir($configDir), true)) as $sec) {
            foreach ($sec['items'] as &$it) {
                $it['label'] = self::label($it['label']);
                $it['default_label'] = self::label($it['default_label']);
                unset($it['url'], $it['visible']);
            }
            unset($it);
            $out[] = $sec;
        }

        return $out;
    }

    /** Подписи по умолчанию (из файлов) — для проверки при сохранении. @return array{sections: array<string,string>, items: array<string,string>} */
    public static function defaults(string $configDir): array
    {
        $s = [];
        $i = [];
        foreach (self::build(self::files($configDir, true), []) as $sec) {
            $s[$sec['key']] = $sec['title'];
            foreach ($sec['items'] as $it) {
                $i[$it['key']] = $it['section'];
            }
        }

        return ['sections' => $s, 'items' => $i];
    }

    /** Меню из файлов: menu.php основы + app-menu.php (или menu-catalog.php для редактора). */
    private static function files(string $configDir, bool $catalog): array
    {
        $dir = Yii::getAlias($configDir);
        // menu.php — меню основы (лежит в основе: @backend/config → @core-pkg/backend/config), app-menu.php — приложения
        $core = Yii::getAlias(preg_replace('~^@(backend|frontend)/~', '@core-pkg/$1/', $configDir));
        $menu = is_file($core . '/menu.php') ? (array) require $core . '/menu.php' : [];
        $app = $catalog && is_file($dir . '/menu-catalog.php') ? $dir . '/menu-catalog.php' : $dir . '/app-menu.php';
        if (is_file($app)) {
            $menu = self::merge($menu, (array) require $app);
        }

        return $menu;
    }

    /** Файлы + правки → разделы по порядку, у каждого пункты по порядку (скрытые и недоступные — с пометками, отбор — у вызывающего). */
    private static function build(array $menu, array $cfg): array
    {
        $secCfg = (array) ($cfg['sections'] ?? []);
        $itemCfg = (array) ($cfg['items'] ?? []);
        $sections = [];
        $items = [];
        $pos = 0;
        foreach ($menu as $skey => $section) {
            if (!is_array($section)) {
                continue;
            }
            $skey = (string) $skey;
            $c = (array) ($secCfg[$skey] ?? []);
            $title = (string) ($section['title'] ?? '');
            $sections[$skey] = [
                'key' => $skey, 'title' => self::nonEmpty($c['title'] ?? null) ?? $title, 'default_title' => $title,
                'order' => isset($c['order']) ? (int) $c['order'] : (int) ($section['order'] ?? 50) * 1000, 'pos' => $pos++,
                'hidden' => !empty($c['hidden']), 'permission' => (string) ($c['permission'] ?? ''), 'custom' => false, 'items' => [],
            ];
            $i = 0;
            foreach (self::ordered((array) ($section['items'] ?? [])) as $ikey => $item) {
                if (!is_array($item)) {
                    continue;
                }
                $ikey = (string) $ikey;
                $ic = (array) ($itemCfg[$ikey] ?? []);
                $label = $item['label'] ?? '';
                $items[$ikey] = [
                    'key' => $ikey, 'label' => self::nonEmpty($ic['label'] ?? null) ?? $label, 'default_label' => $label,
                    'route' => ltrim((string) ($item['route'] ?? ''), '/'), 'url' => null, 'url_text' => '',
                    'section' => (string) ($ic['section'] ?? $skey), 'default_section' => $skey,
                    // без правки — после тех, кого уже расставили в редакторе (их sort — позиция × 10)
                    'sort' => isset($ic['sort']) ? (int) $ic['sort'] : ($itemCfg === [] ? $i : 100000 + $i),
                    'hidden' => !empty($ic['hidden']),
                    'permission' => trim((string) ($ic['permission'] ?? '') !== '' ? $ic['permission'] : ($item['permission'] ?? ''), ' ,'),
                    'custom' => false, 'visible' => ($item['visible'] ?? true) !== false, 'module' => (string) ($item['module'] ?? ''),
                ];
                $i++;
            }
        }
        foreach ($secCfg as $skey => $c) {
            if (!empty($c['custom']) && !isset($sections[$skey]) && is_array($c)) {
                $sections[(string) $skey] = [
                    'key' => (string) $skey, 'title' => (string) ($c['title'] ?? ''), 'default_title' => '', 'order' => (int) ($c['order'] ?? 50000),
                    'pos' => $pos++, 'hidden' => !empty($c['hidden']), 'permission' => (string) ($c['permission'] ?? ''), 'custom' => true, 'items' => [],
                ];
            }
        }
        foreach ($itemCfg as $ikey => $c) {
            if (!is_array($c) || empty($c['custom']) || isset($items[$ikey])) {
                continue;
            }
            $urlText = (string) ($c['url'] ?? '');
            [$route, $url] = self::customTarget($urlText);
            $items[(string) $ikey] = [
                'key' => (string) $ikey, 'label' => (string) ($c['label'] ?? ''), 'default_label' => '', 'route' => $route, 'url' => $url, 'url_text' => $urlText,
                'section' => (string) ($c['section'] ?? ''), 'default_section' => '', 'sort' => (int) ($c['sort'] ?? 100000),
                'hidden' => !empty($c['hidden']), 'permission' => (string) ($c['permission'] ?? ''), 'custom' => true, 'visible' => true, 'module' => '',
            ];
        }
        foreach ($items as $key => $it) {
            $target = isset($sections[$it['section']]) ? $it['section'] : $it['default_section'];
            if (!isset($sections[$target])) {
                continue; // свой пункт без раздела (раздел удалён)
            }
            $it['section'] = $target;
            $sections[$target]['items'][$key] = $it;
        }
        foreach ($sections as &$s) {
            uasort($s['items'], static fn (array $a, array $b): int => $a['sort'] <=> $b['sort']);
            $s['items'] = array_values($s['items']);
        }
        unset($s);
        uasort($sections, static fn (array $a, array $b): int => [$a['order'], $a['pos']] <=> [$b['order'], $b['pos']]);

        return array_values($sections);
    }

    /**
     * Адрес своей ссылки: `https://…` — внешняя (новая вкладка), иначе маршрут backend/frontend: `netshare/index`, `/module/view?id=menu`.
     *
     * @return array{0: string, 1: string|array|null} [маршрут для подсветки, url для ссылки]
     */
    public static function customTarget(string $text): array
    {
        $text = trim($text);
        if ($text === '') {
            return ['', null];
        }
        if (preg_match('#^https?://#i', $text)) {
            return ['', $text];
        }
        $path = ltrim((string) parse_url($text, PHP_URL_PATH), '/');
        parse_str((string) parse_url($text, PHP_URL_QUERY), $params);

        return [$path, ['/' . $path] + $params];
    }

    private static function allowed(string $permission): bool
    {
        if ($permission === '') {
            return true;
        }
        $user = Yii::$app->has('user') ? Yii::$app->user : null;
        if ($user === null || $user->isGuest) {
            return false;
        }
        foreach (preg_split('/\s*,\s*/', $permission, -1, PREG_SPLIT_NO_EMPTY) as $p) {
            if ($user->can($p)) {
                return true;
            }
        }

        return false;
    }

    private static function label($label): string
    {
        return (string) (is_callable($label) ? $label() : $label);
    }

    private static function nonEmpty($v): ?string
    {
        $v = trim((string) $v);

        return $v === '' ? null : $v;
    }

    /** Раздел и пункт с тем же ключом дополняются (поля заменяются), новые — добавляются в конец. */
    private static function merge(array $base, array $app): array
    {
        foreach ($app as $key => $section) {
            if (!isset($base[$key]) || !is_array($base[$key]) || !is_array($section)) {
                $base[$key] = $section;
                continue;
            }
            $items = (array) ($base[$key]['items'] ?? []);
            foreach ((array) ($section['items'] ?? []) as $ik => $item) {
                $items[$ik] = isset($items[$ik]) && is_array($items[$ik]) && is_array($item) ? array_replace($items[$ik], $item) : $item;
            }
            $base[$key] = array_replace($base[$key], $section, ['items' => $items]);
        }

        return $base;
    }

    /** Пункты с `before` переставляются перед указанным пунктом (ключи сохраняются). */
    private static function ordered(array $items): array
    {
        $out = [];
        $moved = [];
        foreach ($items as $key => $item) {
            if (is_array($item) && isset($item['before'], $items[$item['before']]) && $item['before'] !== $key) {
                $moved[$item['before']][$key] = $item;
            } else {
                $out[$key] = $item;
            }
        }
        $result = [];
        foreach ($out as $key => $item) {
            foreach ($moved[$key] ?? [] as $mk => $m) {
                $result[$mk] = $m;
            }
            $result[$key] = $item;
        }
        foreach ($moved as $target => $group) {
            if (!isset($out[$target])) { // цель сама переставлена — такие пункты в конец
                $result += $group;
            }
        }

        return $result;
    }
}
