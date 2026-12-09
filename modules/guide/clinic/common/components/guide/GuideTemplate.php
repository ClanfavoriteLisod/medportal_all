<?php
// namespace common\components\guide

declare(strict_types=1);

namespace common\components\guide;

use common\components\handout\HandoutPage;
use common\components\handout\HandoutTemplate;
use common\components\handout\HandoutTemplates;
use yii\helpers\Html;

/**
 * Инструкция для пациента в редакторе шаблонов (точка handout.template, код `guide`): заголовок, текст (Markdown) и блок помощи — настройки guide.*.
 * Предпросмотр — листы как при печати; блоки модулей в рамке с состоянием (выключенный — «пациент этого не увидит»).
 */
final class GuideTemplate implements HandoutTemplate
{
    public function title(): string
    {
        return 'Инструкция для пациента';
    }

    public function description(): string
    {
        return 'Печать и письмо из карточки пациента, приложение к буклету входа, раздел «Інструкція» на портале (текст уходит порталу сам).';
    }

    public function fields(): array
    {
        return [
            'title' => ['setting' => 'guide.title_{lang}', 'label' => 'Заголовок (вверху первой страницы, тема письма)', 'type' => 'line'],
            'text' => ['setting' => 'guide.text_{lang}', 'label' => 'Текст', 'type' => 'text'],
            'help' => ['setting' => 'guide.help_{lang}', 'label' => 'Блок «Если что-то не получается» (внизу каждого листа, в конце письма и страницы портала)', 'type' => 'small'],
        ];
    }

    public function tools(): array
    {
        $cond = [];
        foreach (Guide::conditions() as $tag => $c) {
            $cond[] = [Html::encode($c->label()) . ' <span class="badge ' . ($c->active() ? 'text-bg-success">сейчас да' : 'text-bg-warning">сейчас нет') . '</span>', '[[' . $tag . ']] … [[/' . $tag . ']]', 'block', '[[' . $tag . "]]\n[[/" . $tag . ']]'];
        }

        return [
            ['Раздел', 'Заголовок раздела «## » — номер ставится сам', 'line', '## '],
            ['Подраздел', 'Подзаголовок «### »', 'line', '### '],
            ['1. Шаг', 'Нумерованный шаг (строки подряд — один список)', 'line', '1. '],
            ['• Пункт', 'Пункт списка без номера', 'line', '- '],
            ['<b>Ж</b>', 'Жирный (Ctrl+B)', 'wrap', '**'],
            ['<span class="text-secondary">Примечание</span>', 'Примечание — серым (Ctrl+I)', 'wrap', '*'],
            ['{portal}', 'Адрес портала пациента', 'insert', '{portal}'],
            ['Новая страница', 'Строка «===» — дальше печатается с нового листа', 'ownline', '==='],
            ['menu' => 'Только если…', 'hint' => 'Выделенные строки показываются, только когда включён модуль', 'items' => $cond],
        ];
    }

    public function syntax(): array
    {
        return [
            ['## Вхід на портал', 'раздел; номер («1.», «2.») ставится сам по порядку'],
            ['### Вхід за посиланням', 'подраздел'],
            ["1. Відкрийте…\n2. Натисніть…", 'шаги: строки подряд, цифры можно любые — нумерация сама'],
            ['- пункт', 'список без номеров'],
            ['**«Завантажити»**', 'жирный'],
            ['*Фото має бути чітким.*', 'примечание — серым'],
            ['{portal}', 'адрес портала пациента'],
            ['===', 'новая печатная страница (одна на строке)'],
            ["[[video]]\n…\n[[/video]]", 'блок только при включённом модуле; метки — каждая на своей строке'],
            ['пустая строка', 'новый абзац (между списком и текстом — обязательно)'],
        ];
    }

    public function switches(): array
    {
        return ['all' => ['показывать блоки выключенных модулей', true]];
    }

    public function preview(array $values, string $lang, array $switches): array
    {
        $portal = GuideHandout::portalUrl() !== '' ? GuideHandout::portalUrl() : 'https://portal.example/';
        $p = Guide::preview($values['text'] ?? '', $portal, $switches['all'] ?? true);
        $title = trim($values['title'] ?? '');
        $pages = [];
        foreach ($p['pages'] as $i => $html) {
            $pages[] = '<div class="gd">' . ($i === 0 && $title !== '' ? '<h1>' . Html::encode($title) . '</h1>' : '') . $html . '</div>';
        }
        $help = Guide::helpHtml($values['help'] ?? '', $portal);
        $warnings = $p['warnings'];
        if (Guide::checkTags($values['help'] ?? '') !== [] || str_contains($values['help'] ?? '', '[[')) {
            $warnings[] = 'В блоке «Если что-то не получается» метки блоков не работают.';
        }

        return [
            'html' => HandoutPage::draft($pages, $help === '' ? '' : '<div class="gd-help">' . $help . '</div>', (new GuideHandout())->style(), HandoutTemplates::CODES[$lang] ?? 'uk-UA'),
            'info' => 'листов: ' . count($pages),
            'warnings' => array_values(array_unique($warnings)),
        ];
    }
}
