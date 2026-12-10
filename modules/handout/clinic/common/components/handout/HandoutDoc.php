<?php
// namespace common\components\handout

declare(strict_types=1);

namespace common\components\handout;

use common\models\Patient;

/**
 * Документ для пациента в окне «Печать и отправка» (точка `handout.doc`, ModuleRegistry::extensions; ключ — тип в адресе `handout/view?type=…`):
 * буклет входа, инструкция, буклет исследования… Модуль «Печать и отправка» рисует окно, страницу печати (шапка с логотипом и контактами,
 * переключение языков, «Печать»), PDF/JPG выбранным движком, письмо в общей оболочке, выбор адресов и историю; плагин даёт только содержимое.
 *
 * Листы — простая разметка (заголовки, абзацы, списки, таблицы; без flex и grid): её одинаково понимают браузер, Chromium и dompdf.
 * Языки листов — uk-UA, ru-RU, en-US; подписи окна — на языке сотрудника.
 */
interface HandoutDoc
{
    public const POINT = 'handout.doc';
    public const ATTACH_PRINT = 'print';
    public const ATTACH_SEND = 'send';
    public const ATTACH_AUTO = 'auto';

    /** Право RBAC на просмотр, печать и отправку (например `cabinet.login`). */
    public function permission(): string;

    /**
     * Подписи окна (язык сотрудника): title — заголовок окна, toPatient / toMe — заголовок панели отправки, hint — подсказка к формату,
     * attach — подпись переключателя «приложить» (для attachable()).
     *
     * @return array{title:string,toPatient:string,toMe:string,hint:string,attach?:string}
     */
    public function labels(): array;

    /**
     * Проверить параметры (свои, из `p[…]` адреса) и собрать данные документа для пациента.
     *
     * @param array<string,string> $params
     * @return array<string,mixed> данные для остальных методов
     * @throws HandoutException нечего печатать, чужие данные (сообщение — сотруднику)
     */
    public function context(Patient $patient, array $params): array;

    /** Заголовок документа на языке листа: тема письма, имя файла. */
    public function title(array $ctx, string $lang): string;

    /** @return string[] HTML листов (содержимое; шапку с логотипом и контактами первого листа рисует модуль) */
    public function pages(array $ctx, string $lang): array;

    /** HTML внизу каждого листа (например, «Если что-то не получается» или «Распечатано …»); '' — ничего. */
    public function foot(array $ctx, string $lang): string;

    /** CSS листов (селекторы — со своим префиксом класса; без flex и grid). */
    public function style(): string;

    /**
     * Письмо: view — шаблон письма (common/mail), params — его данные (шаблону доступен $message для встроенных картинок), text — текст без разметки,
     * title — заголовок в оболочке письма, warn — жёлтая плашка ('' — нет), footer — подпись внизу (null — общая «автоматическое сообщение…», '' — без подписи),
     * log — текст для истории уведомлений (без паролей), ref — ref_uid истории. html (необязательно) — функция (вложить картинку → адрес) → письмо целиком
     * без общей оболочки (документ конструктора, TplDoc::mail); тогда view и params не нужны.
     *
     * @return array{view:string,params:array,text:string,title:string,warn:string,footer:?string,log:string,ref:string,html?:\Closure}
     */
    public function mail(array $ctx, string $lang): array;

    /** Можно ли приложить этот документ к другим (переключатель на странице печати, PDF во вложении письма); тогда context() не требует параметров. */
    public function attachable(): bool;

    /**
     * Приложение включено по умолчанию («автоматически вкладывать»; настройки модуля-владельца, у каждого места своя). Только для attachable().
     * Места: ATTACH_PRINT — галочка на странице печати (листы приложения идут после листов документа); ATTACH_SEND — галочка панели отправки на почту
     * в окне «Печать и отправка» (сотрудник может её снять); ATTACH_AUTO — письма без окна (воркер «исследование готово», автоматический буклет входа,
     * API): приложение прикладывается само.
     */
    public function attachDefault(string $place): bool;

    /** Записать в журнал пациента: $what — print (страница печати открыта) или mail (отправлено пациенту). */
    public function logged(Patient $patient, array $ctx, string $what): void;
}
