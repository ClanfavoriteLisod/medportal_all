<?php
// namespace common\components\handout

declare(strict_types=1);

namespace common\components\handout;

/**
 * Шаблон документа пациенту, который правят в backend (редактор шаблонов модуля «Печать и отправка»: handout-template/edit).
 * Точка `handout.template` (ModuleRegistry::extensions; ключ — код шаблона): буклет входа и буклет исследования (cabinet), инструкция (guide).
 * Текст хранится в настройках модуля-владельца (по языкам: uk, ru, en); шаблон описывает поля, панель разметки, подсказку и предпросмотр.
 */
interface HandoutTemplate
{
    public const POINT = 'handout.template';

    /** Название для списка и заголовка редактора. */
    public function title(): string;

    /** Где используется (подпись в списке). */
    public function description(): string;

    /**
     * Поля шаблона: ключ => [setting — имя настройки с {lang} вместо языка, label, type: line (строка) | text (основной текст с панелью разметки) | small].
     *
     * @return array<string,array{setting:string,label:string,type:string}>
     */
    public function fields(): array;

    /**
     * Панель разметки над основным текстом: [подпись (HTML), подсказка, действие, значение] или меню ['menu' => подпись, 'hint' => …, 'items' => [кнопки]].
     * Действия: line — приставка строк («## »), wrap — обрамить выделение («**»), insert — вставить текст, ownline — вставить отдельной строкой,
     * block — обрамить выделенные строки («открытие\nзакрытие»).
     *
     * @return list<array>
     */
    public function tools(): array;

    /** Подсказка «Как писать»: [[пример, пояснение], …]. @return list<array{0:string,1:string}> */
    public function syntax(): array;

    /** Переключатели предпросмотра: ключ => [подпись, включён по умолчанию]. @return array<string,array{0:string,1:bool}> */
    public function switches(): array;

    /**
     * Предпросмотр несохранённых значений полей.
     *
     * @param array<string,string> $values поле => текст
     * @param string $lang uk | ru | en
     * @param array<string,bool> $switches
     * @return array{html:string,info:string,warnings:list<string>} html — документ для фрейма
     */
    public function preview(array $values, string $lang, array $switches): array;
}
