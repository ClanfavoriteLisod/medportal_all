<?php
// namespace common\components\handout\tpl

declare(strict_types=1);

namespace common\components\handout\tpl;

/**
 * Документ конструктора, который даёт модуль (точка `handout.document`, ключ — код документа): какие данные пациента в нём есть,
 * пример данных для предпросмотра и документ по умолчанию (блоки). Сам документ правят в backend (Tpl::document()).
 */
interface TplSource
{
    public const POINT = 'handout.document';

    /** Название (список документов, заголовок конструктора). */
    public function title(): string;

    /** Где используется. */
    public function description(): string;

    /** Подстановки {имя}: имя => что это. @return array<string,string> */
    public function vars(): array;

    /** Условия блоков («показывать, если…»): имя => что значит. @return array<string,string> */
    public function flags(): array;

    /**
     * Пример данных для предпросмотра: vars, flags (по умолчанию), contacts (телефоны клиники и администратор).
     *
     * @return array{vars:array<string,string>,flags:array<string,bool>,contacts:array}
     */
    public function sample(): array;

    /** Документ по умолчанию: ['subject' => тема/заголовок по языкам, 'blocks' => […]] (обычно — JSON-файл рядом с классом). */
    public function defaultDocument(): array;
}
