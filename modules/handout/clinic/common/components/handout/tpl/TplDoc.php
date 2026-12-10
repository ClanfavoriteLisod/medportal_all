<?php
// namespace common\components\handout\tpl

declare(strict_types=1);

namespace common\components\handout\tpl;

use common\components\handout\HandoutException;

/**
 * Документ конструктора с данными пациента — для окна «Печать и отправка», PDF и писем: листы, низ листа, CSS, тема, письмо и его текст.
 * Язык — код портала (uk-UA, ru-RU, en-US).
 */
final class TplDoc
{
    /** @var array<string,array{pages:list<string>,foot:string,css:string}> */
    private array $printed = [];

    /** @param array{vars:array<string,string>,flags:array<string,bool>,contacts:array} $data */
    public function __construct(private string $code, private array $data)
    {
    }

    /** uk-UA → uk. */
    public static function lang(string $lang): string
    {
        return (string) (array_search($lang, Tpl::CODES, true) ?: (isset(Tpl::CODES[$lang]) ? $lang : 'uk'));
    }

    /** @throws HandoutException документа нет (модуль выключен) */
    public function renderer(string $lang, array $opt = []): TplRenderer
    {
        $doc = Tpl::document($this->code) ?? throw new HandoutException('Документ «' . $this->code . '» недоступен: его модуль выключен.');

        return new TplRenderer($doc, self::lang($lang), $this->data, $opt);
    }

    public function title(string $lang): string
    {
        return $this->renderer($lang)->subject();
    }

    /** @return list<string> */
    public function pages(string $lang): array
    {
        return $this->print($lang)['pages'];
    }

    public function foot(string $lang): string
    {
        return $this->print($lang)['foot'];
    }

    /** CSS всех типов блоков (окно печати рисует документ на трёх языках — набор блоков может отличаться). */
    public static function css(): string
    {
        return (new TplRenderer(['subject' => '', 'blocks' => []], 'uk', []))->cssAll();
    }

    /**
     * Письмо для HandoutMail: html — функция (вложить картинку → адрес) → HTML письма целиком; text — текст письма; log — текст для истории (пароль точками).
     *
     * @return array{html:\Closure,view:string,params:array,text:string,title:string,warn:string,footer:string,log:string,ref:string}
     */
    public function mail(string $lang, string $ref): array
    {
        return [
            'html' => fn (callable $embed): string => $this->renderer($lang, ['embed' => $embed])->mail(),
            'view' => '', 'params' => [], 'warn' => '', 'footer' => '',
            'text' => $this->renderer($lang)->text(), 'title' => $this->title($lang), 'log' => $this->renderer($lang, ['mask' => true])->text(), 'ref' => $ref,
        ];
    }

    private function print(string $lang): array
    {
        return $this->printed[$lang] ??= $this->renderer($lang)->print();
    }
}
