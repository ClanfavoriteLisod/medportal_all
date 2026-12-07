<?php
// namespace common\components\web

declare(strict_types=1);

namespace common\components\web;

use common\modules\ModuleRegistry;
use Yii;

/**
 * Правки меню из редактора (модуль «Меню», таблица `menu_config`): одна запись JSON на меню (`backend`, `frontend`).
 *   sections: {ключ: {title, order, hidden, permission, custom}}
 *   items:    {ключ: {section, label, sort, hidden, permission, custom, url}}
 * Пустые title/label — подпись из файла; permission — права/роли RBAC через запятую (любое из них), пусто — как в файле.
 * Модуль выключен или таблицы нет (до миграции) — правок нет.
 */
final class MenuConfig
{
    public const MENUS = ['backend' => 'Backend (админка IT)', 'frontend' => 'Frontend (кабинеты сотрудников)'];

    /** @var array<string, array> */
    private static array $cache = [];

    /** `@backend/config` → backend. */
    public static function idForDir(string $configDir): string
    {
        return preg_match('#^@([a-z]+)#', $configDir, $m) ? $m[1] : $configDir;
    }

    public static function get(string $menu, bool $evenIfOff = false): array
    {
        if (!$evenIfOff && !ModuleRegistry::isEnabled('menu')) {
            return [];
        }
        if (!array_key_exists($menu, self::$cache)) {
            try {
                $raw = (new \yii\db\Query())->select('data')->from('{{%menu_config}}')->where(['menu' => $menu])->scalar();
                $data = is_string($raw) ? json_decode($raw, true) : null;
                self::$cache[$menu] = is_array($data) ? $data : [];
            } catch (\Throwable $e) {
                self::$cache[$menu] = [];
            }
        }

        return self::$cache[$menu];
    }

    public static function save(string $menu, array $data, ?int $userId): void
    {
        $db = Yii::$app->db;
        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $db->createCommand()->upsert('{{%menu_config}}', ['menu' => $menu, 'data' => $json, 'updated_at' => time(), 'updated_by' => $userId],
            ['data' => $json, 'updated_at' => time(), 'updated_by' => $userId])->execute();
        self::$cache[$menu] = $data;
    }

    public static function reset(string $menu): void
    {
        Yii::$app->db->createCommand()->delete('{{%menu_config}}', ['menu' => $menu])->execute();
        self::$cache[$menu] = [];
    }

    /** @return array{updated_at:int, updated_by:?int}|null */
    public static function meta(string $menu): ?array
    {
        try {
            $r = (new \yii\db\Query())->select(['updated_at', 'updated_by'])->from('{{%menu_config}}')->where(['menu' => $menu])->one();
        } catch (\Throwable $e) {
            return null;
        }

        return $r ? ['updated_at' => (int) $r['updated_at'], 'updated_by' => $r['updated_by'] !== null ? (int) $r['updated_by'] : null] : null;
    }
}
