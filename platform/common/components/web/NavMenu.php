<?php
// namespace common\components\web

declare(strict_types=1);

namespace common\components\web;

use Yii;

/**
 * Боковое меню backend и frontend: разделы основы (`<app>/config/menu.php`) + дополнения приложения (`<app>/config/app-menu.php`).
 *
 * Формат обоих файлов — разделы по ключу:
 *   'system' => ['title' => 'Система', 'order' => 20, 'items' => [
 *       'setting' => ['label' => 'Настройки системы', 'route' => 'setting/index'],
 *   ]],
 * Приложение под тем же ключом дополняет или меняет раздел и пункт (новые пункты — в конец раздела, `'before' => '<ключ пункта>'` —
 * перед указанным), новым ключом — добавляет раздел. Разделы идут по `order` (по умолчанию 50), при равном — в порядке файлов.
 * У пункта: `label` — строка или функция (подпись со счётчиком), `route` — маршрут без «/», `visible` — false скрывает пункт,
 * `module` — id модуля: пункт виден, только пока модуль включён (backend → Модули).
 * Раздел без видимых пунктов не выводится.
 */
final class NavMenu
{
    /**
     * @param string $configDir каталог конфигурации (`@backend/config`, `@frontend/config`)
     * @return list<array{title:string,items:list<array{label:string,route:string}>}>
     */
    public static function sections(string $configDir): array
    {
        $dir = Yii::getAlias($configDir);
        $menu = is_file($dir . '/menu.php') ? (array) require $dir . '/menu.php' : [];
        if (is_file($dir . '/app-menu.php')) {
            $menu = self::merge($menu, (array) require $dir . '/app-menu.php');
        }

        $pos = 0;
        $rows = [];
        foreach ($menu as $section) {
            $items = [];
            foreach (self::ordered((array) ($section['items'] ?? [])) as $item) {
                if (($item['visible'] ?? true) === false || !isset($item['route'])
                    || (isset($item['module']) && !\common\modules\ModuleRegistry::isEnabled((string) $item['module']))) {
                    continue;
                }
                $label = $item['label'] ?? '';
                $items[] = ['label' => (string) (is_callable($label) ? $label() : $label), 'route' => ltrim((string) $item['route'], '/')];
            }
            if ($items !== []) {
                $rows[] = [(int) ($section['order'] ?? 50), $pos++, ['title' => (string) ($section['title'] ?? ''), 'items' => $items]];
            }
        }
        usort($rows, static fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

        return array_map(static fn (array $r): array => $r[2], $rows);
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

    /** Пункты с `before` переставляются перед указанным пунктом. */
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

        return array_values($result);
    }
}
