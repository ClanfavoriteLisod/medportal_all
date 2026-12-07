<?php

declare(strict_types=1);

namespace common\components\misdoc;

use common\models\MisdocTemplate;

/**
 * Как МИС собирает документ для почты (spec/MIS-DOCS.md, «Как МИС собирает документ для почты»): страница, поля, колонтитулы, номера.
 * Из настроек версии шаблона Doctor Eleks (DocumentTemplateVersionSettingXML) и шаблона (DocumentTemplateSettingXML); поверх — переопределения
 * шаблона в модуле (MisdocTemplate).
 */
final class DocLayout
{
    /** mail — колонтитулы для надсилання поштою; print — задано «Представлення для відправки»: как при печати (шапка в начале, подвал после текста). */
    public string $mode = 'mail';
    public string $paper = 'A4';
    public string $orientation = 'portrait';
    /** Ширина вёрстки МИС, px (уменьшается до ширины страницы). */
    public int $width = 800;
    /** Поля МИС [слева, сверху, справа, снизу] мм. */
    public array $margins = [10, 10, 10, 10];
    public ?int $header = null;
    public ?int $footer = null;
    /** Имена колонтитулов в настройках МИС (для журнала, если колонтитула уже нет в МИС). */
    public string $headerName = '';
    public string $footerName = '';
    /** Шапка вверху каждой страницы (иначе — вверху первой). */
    public bool $headerEvery = true;
    /** Подвал внизу каждой страницы (иначе — после текста). */
    public bool $footerEvery = true;
    public bool $pageNumbers = true;
    /** Номер, левые тексты и колонтитулы на первой странице. */
    public bool $firstPage = true;
    public string $leftHeader = '';
    public string $leftFooter = '';
    public ?string $presentation = null;
    /** «Відправляти при затвердженні»: null — нет в настройках. */
    public ?bool $sendAfterApproved = null;

    public static function fromXml(string $ver, string $tpl): self
    {
        $l = new self();
        $get = static function (string $tag) use ($ver, $tpl): ?string {
            foreach ([$ver, $tpl] as $x) {
                if (preg_match('#<' . $tag . '>([^<]*)</' . $tag . '>#', $x, $m)) {
                    return html_entity_decode($m[1], ENT_QUOTES | ENT_XML1, 'UTF-8');
                }
            }

            return null;
        };
        $l->paper = in_array(strtoupper((string) $get('PaperFormat')), ['A4', 'A5', 'A3', 'LETTER'], true) ? strtoupper((string) $get('PaperFormat')) : 'A4';
        $l->orientation = stripos((string) $get('PageOrientation'), 'land') !== false ? 'landscape' : 'portrait';
        $w = (int) ($get('CustomPageWidth') ?? 800);
        $l->width = $w >= 300 && $w <= 3000 ? $w : 800;
        if ($get('OverridePageMargins') === 'true') {
            $l->margins = array_map(static fn ($t) => max(0, min(60, (int) ($get($t) ?? 10))), ['LeftMargin', 'TopMargin', 'RightMargin', 'BottomMargin']);
        }
        $l->pageNumbers = $get('PageNumbers') !== 'false';
        $l->firstPage = $get('AddHeaderOnFirstPage') !== 'false';
        $l->leftHeader = trim((string) $get('LeftHeader'));
        $l->leftFooter = trim((string) $get('LeftFooter'));
        $sa = $get('SendAfterApproved');
        $l->sendAfterApproved = $sa === null ? null : $sa === 'true';
        $p = trim((string) $get('MailPresentation'));
        $l->presentation = $p !== '' ? $p : null;
        if ($l->presentation !== null) {
            // задано представление для отправки — МИС собирает как при печати: выбор окна печати сверху, подвал сразу после текста
            $l->mode = 'print';
            [$l->header, $l->headerName] = self::partRef($get('PrintedHeader'));
            [$l->footer, $l->footerName] = self::partRef($get('PrintedFooter'));
            $l->headerEvery = false;
            $l->footerEvery = false;
        } else {
            [$l->header, $l->headerName] = self::partRef($get('RepeatableMailHeaderPath'));
            [$l->footer, $l->footerName] = self::partRef($get('RepeatableMailFooterPath'));
            $l->headerEvery = $get('AddMailHeaderOnEveryPage') !== 'false';
            $l->footerEvery = $get('AddMailFooterOnEveryPage') !== 'false';
        }

        return $l;
    }

    /**
     * Колонтитул в настройках МИС — имя файла «<имя>_<ИД>.html» (up_6.html, LISOD down__23.html, footer_lab_9_11.html): ИД — число после последнего «_».
     * none / empty / пусто — без колонтитула.
     *
     * @return array{0: ?int, 1: string}
     */
    public static function partRef(?string $v): array
    {
        $v = trim((string) $v);
        if ($v === '' || in_array(strtolower($v), ['none', 'empty'], true)) {
            return [null, ''];
        }

        return preg_match('/_(\d+)\.html?$/i', $v, $m) ? [(int) $m[1], $v] : [null, $v];
    }

    /** Переопределения шаблона в модуле (по умолчанию — «как в МИС»). */
    public function apply(?MisdocTemplate $t): self
    {
        if ($t === null) {
            return $this;
        }
        foreach (['header', 'footer'] as $k) {
            $mode = (string) $t->{$k . '_mode'};
            if ($mode === 'none') {
                $this->{$k} = null;
            } elseif ($mode === 'part' && (int) $t->{$k . '_id'} > 0) {
                $this->{$k} = (int) $t->{$k . '_id'};
            }
        }
        if ($t->page_numbers === 'on' || $t->page_numbers === 'off') {
            $this->pageNumbers = $t->page_numbers === 'on';
        }
        if ($t->first_page === 'on' || $t->first_page === 'off') {
            $this->firstPage = $t->first_page === 'on';
        }

        return $this;
    }

    /** Подпись для страницы шаблонов: что МИС ставит в письмо. */
    public function summary(array $parts): string
    {
        $name = static fn (?int $id, string $raw, array $list) => $id === null ? ($raw !== '' ? $raw . ' (нет ИД)' : 'нет') : ($list[$id] ?? ('№ ' . $id . ' — нет в МИС'));
        $s = 'шапка: ' . $name($this->header, $this->headerName, $parts['header'] ?? []) . ($this->header !== null ? ($this->headerEvery ? ' (каждая стр.)' : ' (1-я стр.)') : '')
            . '; подвал: ' . $name($this->footer, $this->footerName, $parts['footer'] ?? []) . ($this->footer !== null ? ($this->footerEvery ? ' (каждая стр.)' : ' (после текста)') : '')
            . '; номера: ' . ($this->pageNumbers ? 'да' : 'нет');
        if ($this->presentation !== null) {
            $s .= '; представление для отправки: «' . $this->presentation . '» (как при печати)';
        }

        return $s;
    }
}
