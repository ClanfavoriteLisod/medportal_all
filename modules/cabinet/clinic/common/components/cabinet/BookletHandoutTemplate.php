<?php
// namespace common\components\cabinet

declare(strict_types=1);

namespace common\components\cabinet;

use common\components\handout\HandoutPage;
use common\components\handout\HandoutTemplate;
use common\components\handout\HandoutTemplates;
use yii\helpers\Html;

/**
 * Буклет в редакторе шаблонов (точка handout.template): текст — настройка cabinet.booklet_<вид>_<язык>, разметка — BookletTemplate.
 * Предпросмотр — лист как при печати или письмо, на примере данных; условия (выдана ли ссылка, есть ли пароль…) — переключателями.
 */
abstract class BookletHandoutTemplate implements HandoutTemplate
{
    /** Вид буклета: login | study (BookletSheet::KINDS). */
    abstract protected function kind(): string;

    /** Пример значений подстановок для предпросмотра. @return array<string,string> */
    abstract protected function sample(string $portal): array;

    public function fields(): array
    {
        return ['body' => ['setting' => 'cabinet.booklet_' . $this->kind() . '_{lang}', 'label' => 'Шаблон буклета', 'type' => 'text']];
    }

    public function tools(): array
    {
        $k = BookletSheet::KINDS[$this->kind()];
        $vars = [];
        foreach ($k['vars'] as $v => $label) {
            $vars[] = ['{' . $v . '}', $label, 'insert', '{' . $v . '}'];
        }
        $ifs = [];
        foreach ($k['flags'] as $f => $label) {
            $ifs[] = ['если: ' . Html::encode($label), '[[if ' . $f . ']] … [[/if]]', 'block', '[[if ' . $f . "]]\n[[/if]]"];
            $ifs[] = ['если нет: ' . Html::encode($label), '[[if !' . $f . ']] … [[/if]]', 'block', '[[if !' . $f . "]]\n[[/if]]"];
        }

        return array_merge([
            ['Заголовок', 'Заголовок листа «# » (первой строкой)', 'line', '# '],
            ['Блок', 'Блок в рамке: несколько — рядом, с номерами; один — по центру', 'block', "[[box Название блока]]\n[[/box]]"],
            ['QR-код', 'QR-код и ссылка текстом (внутри блока)', 'ownline', '[[qr {link}]]'],
            ['Поле', 'Строка «подпись — значение» (внутри блока)', 'ownline', '[[field Подпись | значение]]'],
        ], isset($k['vars']['password']) ? [['Пароль', 'Крупно моноширинным, в рамке (внутри блока)', 'ownline', '[[secret Пароль | {password}]]']] : [], [
            ['Предупреждение', 'Жёлтая плашка внизу листа', 'block', "[[warn]]\n[[/warn]]"],
            ['menu' => 'Подставить', 'hint' => 'Данные пациента', 'items' => $vars],
            ['menu' => 'Только если…', 'hint' => 'Выделенные строки — только при условии', 'items' => $ifs],
        ]);
    }

    public function syntax(): array
    {
        $k = BookletSheet::KINDS[$this->kind()];

        return [
            ['# Особистий кабінет пацієнта', 'заголовок листа (необязательно, первой строкой)'],
            ['Шановний(а) {name}!', 'первый абзац — приветствие (ФИО выделяется жирным); следующие абзацы до блоков — вступление'],
            ["[[box Вхід за посиланням]]\n…\n[[/box]]", 'блок в рамке; несколько блоков — рядом с номерами, один — по центру'],
            ['обычная строка внутри блока', 'примечание: до QR и полей — над ними, после — под ними'],
            ['[[qr {link}]]', 'QR-код и ссылка текстом'],
            ['[[field Логін | {login}]]', 'строка «подпись — значение»'],
            ['[[secret Пароль | {password}]]', 'значение крупно моноширинным в рамке'],
            ["[[warn]]\n…\n[[/warn]]", 'предупреждение внизу листа'],
            ["[[if link]]\n…\n[[/if]]", 'строки только при условии; [[if !link]] — если нет; [[if a | !b]] — любое из'],
            ['{' . implode('}, {', array_keys($k['vars'])) . '}', 'подстановки: ' . implode('; ', $k['vars'])],
            ['условия', implode('; ', array_map(static fn ($f, $l) => $f . ' — ' . $l, array_keys($k['flags']), $k['flags']))],
            ['каждая команда [[…]]', 'отдельной строкой; текст — без Markdown (как в письме)'],
        ];
    }

    public function switches(): array
    {
        $out = [];
        foreach (BookletSheet::KINDS[$this->kind()]['flags'] as $f => $label) {
            $out[$f] = [$label, true];
        }

        return $out + ['mail' => ['показать письмо', false]];
    }

    public function preview(array $values, string $lang, array $switches): array
    {
        $code = HandoutTemplates::CODES[$lang] ?? 'uk-UA';
        $portal = rtrim((string) (\common\models\PortalServer::current()?->url ?? ''), '/');
        $portal = ($portal !== '' ? $portal : 'https://portal.example') . '/';
        $vars = $this->sample($portal);
        $flags = [];
        foreach (array_keys(BookletSheet::KINDS[$this->kind()]['flags']) as $f) {
            $flags[$f] = (bool) ($switches[$f] ?? true);
            if (!$flags[$f]) {
                $vars[$f] = '';
            }
        }
        $phones = array_values(array_filter(array_map('trim', explode(',', (string) \Yii::$app->settings->get('portal.phones')))));
        $m = BookletSheet::fromTemplate($this->kind(), $code, $vars['name'], ['phones' => $phones, 'admin' => ['name' => 'Петренко Олена', 'phone' => '+380 44 000 00 00']], $vars, $flags, $values['body'] ?? '');
        $mail = (bool) ($switches['mail'] ?? false);

        return [
            'html' => $mail ? BookletMail::previewHtml($m, $code) : HandoutPage::draft([BookletSheet::sheet($m)], '', BookletSheet::STYLE, $code),
            'info' => $mail ? 'письмо' : 'лист A4' . ($m['title'] !== null ? ' · тема письма: «' . $m['title'] . '»' : ''),
            'warnings' => $m['warnings'],
        ];
    }
}
