<?php

declare(strict_types=1);

namespace common\components\cabinet;

use common\models\Patient;

/**
 * Приложение модуля-плагина к буклету входа (точка `cabinet.booklet-attach`, ModuleRegistry::extensions), например инструкция для пациента.
 * На странице буклета — переключатель рядом с «Печать»: включён — листы приложения печатаются после буклета (каждый с новой страницы)
 * и уходят файлом (PDF) в письме с буклетом. Показываются только расширения включённых модулей.
 */
interface BookletAttachment
{
    public const POINT = 'cabinet.booklet-attach';

    /** Подпись переключателя на странице буклета (язык сотрудника). */
    public function label(): string;

    /** Стили листов приложения (добавляются к стилям буклета; классы — со своим префиксом). */
    public function style(): string;

    /** @return string[] HTML листов (содержимое; обёртку листа рисует буклет) на языке uk-UA, ru-RU или en-US */
    public function pages(Patient $patient, string $lang): array;

    /** @return array{data:string,name:string,mime:string} файл приложения для письма (PDF) */
    public function file(Patient $patient, string $lang): array;
}
