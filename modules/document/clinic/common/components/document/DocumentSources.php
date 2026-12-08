<?php

declare(strict_types=1);

namespace common\components\document;

use common\models\PatientDocument;

/**
 * Обработчики документов из внешних источников (DocumentSourceHandler): по `PatientDocument::source` — класс
 * `common\components\document\source\<Source>Source`, если его положил модуль-источник (так модуль «Документы пациента» не знает о МИС).
 */
final class DocumentSources
{
    /** @var array<string, DocumentSourceHandler|false> */
    private static array $cache = [];

    public static function for(PatientDocument|string|null $source): ?DocumentSourceHandler
    {
        $source = $source instanceof PatientDocument ? (string) $source->source : (string) $source;
        if ($source === '' || preg_match('/^[a-z][a-z0-9]*$/', $source) !== 1) {
            return null;
        }
        if (!isset(self::$cache[$source])) {
            $class = 'common\\components\\document\\source\\' . ucfirst($source) . 'Source';
            self::$cache[$source] = class_exists($class) && is_subclass_of($class, DocumentSourceHandler::class) ? new $class() : false;
        }

        return self::$cache[$source] ?: null;
    }

    /** Для проверок: подставить обработчик. */
    public static function set(string $source, ?DocumentSourceHandler $h): void
    {
        self::$cache[$source] = $h ?? false;
    }
}
