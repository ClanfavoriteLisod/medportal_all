<?php

declare(strict_types=1);

namespace common\components\document;

use common\models\PatientDocument;
use common\modules\ModuleRegistry;

/**
 * Обработчики документов из внешних источников (DocumentSourceHandler) — расширения модулей-плагинов, точка `document.source`:
 * модуль объявляет `extensions()` → `['document.source' => ['<source>' => Класс::class]]` (так «Документы» не знают о МИС).
 * Модуль-источник выключен — его документам отвечает UnavailableSource (открываются только из копии для пациента, менять нельзя).
 */
final class DocumentSources
{
    public const POINT = 'document.source';

    /** @var array<string, DocumentSourceHandler|false> */
    private static array $cache = [];

    /** Обработчик источника документа; null — обычный документ (файл на сервере клиники). */
    public static function for(PatientDocument|string|null $source): ?DocumentSourceHandler
    {
        $source = $source instanceof PatientDocument ? (string) $source->source : (string) $source;
        if ($source === '') {
            return null;
        }
        if (!isset(self::$cache[$source])) {
            $ext = ModuleRegistry::extensions(self::POINT)[$source] ?? null;
            if ($ext === null) {
                self::$cache[$source] = false;
            } elseif (!$ext['enabled'] || !is_subclass_of($ext['class'], DocumentSourceHandler::class)) {
                self::$cache[$source] = new UnavailableSource(ModuleRegistry::get($ext['module'])?->title() ?? $ext['module']);
            } else {
                self::$cache[$source] = new $ext['class']();
            }
        }

        return self::$cache[$source] ?: null;
    }

    /** Обработчик, через который можно создавать документы (модуль-источник включён). */
    public static function active(string $source): ?DocumentSourceHandler
    {
        $h = self::for($source);

        return $h instanceof UnavailableSource ? null : $h;
    }

    /**
     * Список документов будет показан: обработчики источников могут загрузить свои данные сразу для всех (а не по запросу на документ).
     *
     * @param PatientDocument[] $docs
     */
    public static function prime(array $docs): void
    {
        $by = [];
        foreach ($docs as $d) {
            if ((string) $d->source !== '') {
                $by[(string) $d->source][] = $d;
            }
        }
        foreach ($by as $source => $list) {
            self::for($source)?->prime($list);
        }
    }

    /** Для проверок: подставить обработчик (null — сбросить к расширениям модулей). */
    public static function set(string $source, ?DocumentSourceHandler $h): void
    {
        if ($h === null) {
            unset(self::$cache[$source]);
        } else {
            self::$cache[$source] = $h;
        }
    }

    public static function reset(): void
    {
        self::$cache = [];
    }
}
