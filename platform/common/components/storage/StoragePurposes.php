<?php

declare(strict_types=1);

namespace common\components\storage;

use Yii;

/**
 * Назначения хранилищ приложения: common/config/storage-purposes.php (файл приложения перекрывает файл основы).
 *
 *   'код' => [
 *       'label' => 'Архивы исследований',  // подпись
 *       'hint' => '…',                      // пояснение (необязательно)
 *       'mode' => 'write' | 'read',         // какой доступ нужен (по умолчанию write)
 *       'for' => 'self' | 'other',          // self — пишет само приложение (выбирается хранилище, доступ — основной);
 *                                           // other — для другой стороны (выбираются хранилище и доступ; пусто — права роли сервера той стороны)
 *       'list' => true,                     // несколько хранилищ (например, портал читает и старые)
 *       'follows' => ['study', …],          // для list: хранилища этих назначений добавляются в список сами
 *       'same_as' => 'upload',              // хранилище — как у этого назначения, выбирается только доступ
 *   ]
 */
final class StoragePurposes
{
    /** @var array<string,array>|null */
    private static $all;

    /** @return array<string,array{label:string,hint:string,mode:string,for:string,list:bool,follows:string[],same_as:?string}> */
    public static function all(): array
    {
        if (self::$all !== null) {
            return self::$all;
        }
        $file = Yii::getAlias('@common/config/storage-purposes.php');   // приложения
        if (!is_file($file)) {
            $file = Yii::getAlias('@core-pkg/common/config/storage-purposes.php'); // основы
        }
        $raw = is_file($file) ? (array) require $file : ['main' => ['label' => 'Основное хранилище']];
        $out = [];
        foreach ($raw as $code => $p) {
            $out[(string) $code] = [
                'label' => (string) ($p['label'] ?? $code),
                'hint' => (string) ($p['hint'] ?? ''),
                'mode' => ($p['mode'] ?? 'write') === 'read' ? 'read' : 'write',
                'for' => ($p['for'] ?? 'self') === 'other' ? 'other' : 'self',
                'list' => !empty($p['list']),
                'follows' => array_values(array_map('strval', (array) ($p['follows'] ?? []))),
                'same_as' => isset($p['same_as']) ? (string) $p['same_as'] : null,
            ];
        }

        return self::$all = $out;
    }

    public static function get(string $code): ?array
    {
        return self::all()[$code] ?? null;
    }

    public static function has(string $code): bool
    {
        return isset(self::all()[$code]);
    }

    /** Назначения, в которые пишет само приложение. @return string[] */
    public static function own(): array
    {
        return array_keys(array_filter(self::all(), static fn (array $p): bool => $p['for'] === 'self'));
    }

    /** Сброс (тесты). */
    public static function reset(): void
    {
        self::$all = null;
    }
}
