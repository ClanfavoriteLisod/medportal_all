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

    /**
     * Приложение, в котором работает код (параметр `app.side`: например, `clinic` или `portal`); пусто — неизвестно (схема настроек до запуска Yii).
     * Модуль может быть в нескольких приложениях с разными таблицами, правами и экранами — их выбирает bySide().
     */
    public static function side(): string
    {
        return class_exists('Yii', false) && \Yii::$app !== null ? (string) (\Yii::$app->params['app.side'] ?? '') : '';
    }

    /**
     * Значение по приложению: ['*' => общее, 'clinic' => …, 'portal' => …] → общее + своё; приложение неизвестно — всё вместе.
     *
     * @param array<string,array> $map
     */
    protected static function bySide(array $map): array
    {
        $side = self::side();
        $out = $map['*'] ?? [];
        foreach ($map as $s => $list) {
            if ($s !== '*' && ($side === '' || $s === $side)) {
                $out = array_merge($out, $list);
            }
        }

        return $out;
    }

    /** @return array<string,string> права модуля: `<id>.<действие>` => подпись */
    public function permissions(): array
    {
        return [];
    }

    /**
     * Какое право нужно действию: [интерфейс => [маршрут => право]]. Интерфейс — набор контроллеров приложения
     * (например, кабинет `medadmin` или `api`), маршрут — `контроллер/действие` внутри него или `контроллер/*`.
     * Проверку делает SecuredController интерфейса (ModuleRegistry::actionPermission), кнопки во вьюхах — ModuleRegistry::canRoute.
     *
     * @return array<string,array<string,string>>
     */
    public function actions(): array
    {
        return [];
    }

    /**
     * Настройки модуля в формате settings-schema.php (ключ => описание). Ключи прежние: значения в БД не переносятся.
     * По умолчанию — файл settings.php рядом с классом модуля, если он есть, плюс одноимённый файл приложения
     * (@common/modules/<каталог модуля>/settings.php): так приложение дополняет настройки модуля основы, когда класс лежит в пакете.
     *
     * @return array<string,array>
     */
    public function settings(): array
    {
        $dir = dirname((new \ReflectionClass($this))->getFileName());
        $file = $dir . '/settings.php';
        $list = is_file($file) ? (array) require $file : [];
        $app = class_exists('Yii', false) ? \Yii::getAlias('@common/modules/' . basename($dir) . '/settings.php', false) : false;
        if (is_string($app) && is_file($app) && realpath($app) !== realpath($file)) {
            $list = array_merge($list, (array) require $app);
        }

        return $list;
    }

    /**
     * Настройки модуля для одного рабочего места (экземпляра кабинета): ключ => описание в формате settings.php (`type` bool|enum|int|string|text,
     * `default`, `label`, `options`, `help`). Показываются в карточке рабочего места, только если модуль там используется (у групп места есть право модуля).
     * Например, у «Видео» — кто публикует и частые названия процедур; у рабочих мест без видео этих полей нет.
     *
     * @return array<string,array>
     */
    public function workplaceSettings(): array
    {
        return [];
    }

    /**
     * Списки, которые нужны модулю (модуль «Списки»): слот => ['kind' => вид элементов (users, strings или вид из listKinds()),
     * 'label' => …, 'help' => …, 'scope' => 'workplace' (свой у каждого рабочего места, по умолчанию — общий) | 'global'].
     * Какой список стоит в слоте, выбирает IT: у рабочего места — в его карточке, общий — на странице модуля. Значения — Lists::ids()/strings().
     *
     * @return array<string,array>
     */
    public function lists(): array
    {
        return [];
    }

    /**
     * Свои виды элементов списков: вид => ['label' => …, 'options' => callable(): array<int,string> (id => подпись)].
     * Например, «Источники видео» или «Серверы PACS». Встроенные виды основы — users (сотрудники) и strings (строки с переводами).
     *
     * @return array<string,array>
     */
    public function listKinds(): array
    {
        return [];
    }

    /** Подпись области списков этого модуля (`workplace:5` → «рабочее место «Ендоскопія»»); не своя область — null. */
    public function listScopeLabel(string $scope): ?string
    {
        return null;
    }

    /**
     * Блоки экранов модуля: [экран => [ключ => [класс CardBlock, порядок]]]. Экран собирает блоки включённых модулей (ModuleRegistry::blocks).
     *
     * @return array<string,array<string,array{0:class-string<CardBlock>,1:int}>>
     */
    public function blocks(): array
    {
        return [];
    }

    /**
     * Разделы меню экранов модуля: [экран => [ключ => [подпись, маршрут внутри интерфейса, порядок]]]. Например, разделы рабочего места:
     * `'workplace' => ['patients' => ['Пациенты', 'patient/index', 10]]`. Подпись — уже переведённая (метод вызывается при показе).
     *
     * @return array<string,array<string,array{0:string,1:string,2:int}>>
     */
    public function sections(): array
    {
        return [];
    }

    /** @return string[] имена воркеров (console/config/workers.php), которые принадлежат модулю */
    public function workers(): array
    {
        return [];
    }

    /** @return string[] таблицы БД модуля в этом приложении (без префикса tablePrefix); у модуля нескольких приложений — через bySide() */
    public function tables(): array
    {
        return [];
    }

    /**
     * Таблицы модуля, записи которых лежат в хранилищах (модуль «Хранилища» считает по ним записи и не даёт удалить занятое хранилище).
     * Таблицы, которых в этом приложении нет, пропускаются.
     *
     * @return array<int,array{table:string,code:string,key:string,label:string,adopt?:bool}>
     *   table — таблица ('{{%x}}'), code — столбец с кодом хранилища, key — столбец с ключом объекта, label — подпись во множественном числе
     *   («архивов»), adopt — записи без кода (прежнее хранилище из файла) можно привязать к профилю кнопкой
     */
    public function storageRefs(): array
    {
        return [];
    }

    /**
     * Расширения других модулей (плагины): [точка => [ключ => класс]]. Точку объявляет и описывает модуль, который её читает
     * (ModuleRegistry::extensions), например «Документы» — `document.source` (обработчик источника документа по `source`).
     *
     * @return array<string,array<string,class-string>>
     */
    public function extensions(): array
    {
        return [];
    }

    /** У модуля есть раздел на портале пациента. */
    public function portal(): bool
    {
        return false;
    }
}
