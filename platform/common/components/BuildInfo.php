<?php
// namespace common\components

declare(strict_types=1);

namespace common\components;

/**
 * Какая сборка установлена: ветка, коммит, время сборки. Файл common/config/build.php пишет build.sh в набор установки
 * (в git его нет); при обновлении установщик переносит его вместе с остальными файлами. Нет файла — сборка неизвестна
 * (код запущен прямо из репозитория или поставлен до появления этой отметки).
 */
final class BuildInfo
{
    /** @var array<string,mixed>|null */
    private static $data;

    /**
     * @return array{branch:string,commit:string,short:string,commit_date:string,built_at:string,dirty:int}|null
     */
    public static function get(): ?array
    {
        if (self::$data === null) {
            $file = \Yii::getAlias('@common/config/build.php'); // пишет build.sh в приложение
            $d = is_file($file) ? require $file : null;
            self::$data = is_array($d) && !empty($d['commit']) ? $d + ['branch' => '', 'short' => substr((string) $d['commit'], 0, 7), 'commit_date' => '', 'built_at' => '', 'dirty' => 0] : [];
        }

        return self::$data === [] ? null : self::$data;
    }

    /** Коротко для шапки: «dev · 3e68d24» (+ «*», если собрано с незакоммиченными правками). */
    public static function label(): string
    {
        $b = self::get();
        if ($b === null) {
            return 'сборка неизвестна';
        }

        return ($b['branch'] !== '' ? $b['branch'] . ' · ' : '') . $b['short'] . ((int) $b['dirty'] > 0 ? '*' : '');
    }

    /** Подробно (подсказка, консоль). */
    public static function details(): string
    {
        $b = self::get();
        if ($b === null) {
            return 'Нет common/config/build.php: сборка неизвестна (код из репозитория или установлен до появления отметки).';
        }
        $out = 'Ветка: ' . ($b['branch'] !== '' ? $b['branch'] : '—') . "\nКоммит: " . $b['commit']
            . ($b['commit_date'] !== '' ? "\nДата коммита: " . $b['commit_date'] : '')
            . ($b['built_at'] !== '' ? "\nСобрано: " . $b['built_at'] : '');
        if ((int) $b['dirty'] > 0) {
            $out .= "\nВНИМАНИЕ: собрано с незакоммиченными правками (файлов: " . (int) $b['dirty'] . ') — такого кода нет в git.';
        }

        return $out;
    }

    /** Тон отметки: main — обычный, другая ветка — заметный, с правками или неизвестна — тревожный. */
    public static function tone(): string
    {
        $b = self::get();
        if ($b === null || (int) $b['dirty'] > 0) {
            return 'danger';
        }

        return $b['branch'] === 'main' ? 'success' : 'warning';
    }
}
