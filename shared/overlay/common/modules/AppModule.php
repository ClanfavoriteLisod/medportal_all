<?php
// namespace common\modules

declare(strict_types=1);

namespace common\modules;

/**
 * Описание модуля системы (spec/MODULES.md, раздел 2): что модуль объявляет о себе — название, зависимости, права,
 * настройки, воркеры, таблицы БД. Сам код модуля (модели, сервисы, экраны) переносится в common/modules/<id>/ постепенно (этап 4);
 * пока это только описание поверх существующего кода.
 *
 * Класс намеренно не зависит от Yii: схему настроек собирают и до запуска приложения (settings-schema.php).
 */
abstract class AppModule
{
    /** Функциональный модуль: данные, сервисы, экраны. */
    public const KIND_FUNCTION = 'function';
    /** Интеграция с внешней системой: PACS, МИС, AD, хранилища, SMS, почта, портал. */
    public const KIND_INTEGRATION = 'integration';

    /** Идентификатор: латиница, он же префикс прав (`video.add`) и таблиц (`video_source`). */
    abstract public function id(): string;

    /** Название в backend. */
    abstract public function title(): string;

    /** Одной строкой: за что отвечает модуль. */
    public function description(): string
    {
        return '';
    }

    public function kind(): string
    {
        return self::KIND_FUNCTION;
    }

    /** Модуль можно выключить (системные — нельзя). */
    public function canDisable(): bool
    {
        return true;
    }

    /** @return string[] id модулей, без которых этот не работает */
    public function requires(): array
    {
        return [];
    }

    /** @return array<string,string> права модуля: `<id>.<действие>` => подпись */
    public function permissions(): array
    {
        return [];
    }

    /**
     * Настройки модуля в формате settings-schema.php (ключ => описание). Ключи прежние: значения в БД не переносятся.
     * По умолчанию — файл settings.php рядом с классом модуля, если он есть.
     *
     * @return array<string,array>
     */
    public function settings(): array
    {
        $file = dirname((new \ReflectionClass($this))->getFileName()) . '/settings.php';

        return is_file($file) ? (array) require $file : [];
    }

    /** @return string[] имена воркеров (console/config/workers.php), которые принадлежат модулю */
    public function workers(): array
    {
        return [];
    }

    /** @return string[] таблицы БД модуля (без префикса tablePrefix) */
    public function tables(): array
    {
        return [];
    }

    /** У модуля есть раздел на портале пациента. */
    public function portal(): bool
    {
        return false;
    }
}
