<?php
// namespace common\components\guide

declare(strict_types=1);

namespace common\components\guide;

use Medportal\Templates\Tpl\Tpl;
use Medportal\Templates\Tpl\TplDoc;
use Medportal\Templates\Tpl\TplPublisher;
use Medportal\Templates\Tpl\TplRenderer;
use Medportal\Templates\Tpl\TplSource;
use common\models\Patient;
use Yii;
use Medportal\Common\Guide\GuideCondition;
use Medportal\Common\Guide\Guide;

/**
 * Инструкция для пациента — документ конструктора (код `guide`): печать и письмо из карточки (GuideHandout), приложение к буклету входа, страница на портале.
 *
 * Портал конструктора не имеет: клиника собирает страницу сама (TplRenderer::web) и кладёт в настройки guide.web_<язык> (уходят порталу снимком настроек).
 * Блоки «только если модуль включён» (флаги video, upload… — точка guide.condition) портал решает сам по модулям клиники (Guide::web), поэтому при
 * включении модуля пересобирать не нужно. Пересборка — после каждого сохранения документа, типа блока или оформления (TplPublisher).
 */
final class GuideDoc implements TplSource, TplPublisher
{
    /** Предел страницы для портала в настройке (поле TEXT): больше — без встроенных картинок. */
    private const WEB_MAX = 60000;

    public function title(): string
    {
        return 'Инструкция для пациента';
    }

    public function description(): string
    {
        return 'Печать и письмо из карточки пациента, приложение к буклету входа, раздел «Інструкція» на портале (страница портала обновляется сама после сохранения).';
    }

    public function vars(): array
    {
        return ['portal' => 'адрес портала пациента', 'today' => 'сегодняшняя дата'];
    }

    public function flags(): array
    {
        return array_map(static fn (GuideCondition $c): string => $c->label(), Guide::conditions());
    }

    public function sample(): array
    {
        return self::data(null) + ['contacts' => ['phones' => \common\components\cabinet\LoginBookletDoc::phones(), 'admin' => ['name' => 'Петренко Олена', 'phone' => '+380 44 000 00 00']]];
    }

    /** По умолчанию — из текстов инструкции (texts/<язык>.md модуля): разделы, блоки по модулям, новые листы, блок помощи внизу листа. */
    public function defaultDocument(): array
    {
        $defs = Yii::$app->settings->definitions();
        $get = static fn (string $f): array => array_combine(array_keys(Tpl::LANGS), array_map(static fn ($l) => (string) ($defs['guide.' . $f . '_' . $l]['default'] ?? ''), array_keys(Tpl::LANGS)));

        return self::fromTexts($get('title'), $get('text'), $get('help'))['doc'];
    }

    /** Документ с данными: адрес портала, включённые модули клиники, контакты пациента (шапка). */
    public static function doc(?Patient $patient): TplDoc
    {
        return new TplDoc(Tpl::chosen('guide.doc', 'guide'), self::data($patient));
    }

    /** @return array{vars:array<string,string>,flags:array<string,bool>,contacts:array} */
    public static function data(?Patient $patient): array
    {
        return [
            'vars' => ['portal' => GuideHandout::portalUrl() !== '' ? GuideHandout::portalUrl() : 'https://portal.example/'],
            'flags' => array_map(static fn (GuideCondition $c): bool => $c->active(), Guide::conditions()),
            'contacts' => $patient !== null ? \common\components\cabinet\BookletSheet::contactsOf($patient) : [],
        ];
    }

    /** Страница портала на трёх языках → настройки guide.web_<язык> (JSON: title, html, css). */
    public function publish(): void
    {
        $doc = Tpl::document(Tpl::chosen('guide.doc', 'guide'));
        if ($doc === null) {
            return;
        }
        foreach (array_keys(Tpl::LANGS) as $lang) {
            $r = new TplRenderer($doc, $lang, self::data(null));
            $web = $r->web(array_keys(Guide::conditions()));
            $json = self::webJson($r->subject(), $web['html'], $web['css']);
            if ($json === null) {
                Yii::warning('Инструкция (' . $lang . '): страница портала больше ' . self::WEB_MAX . ' байт даже без картинок — на портале остаётся прежняя.', 'handout');
                continue;
            }
            if ((string) Yii::$app->settings->get('guide.web_' . $lang) !== $json) {
                Yii::$app->settings->set('guide.web_' . $lang, $json);
            }
        }
    }

    private static function webJson(string $title, string $html, string $css): ?string
    {
        $enc = static fn (string $h): string => (string) json_encode(['v' => 1, 'title' => $title, 'html' => $h, 'css' => $css], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $json = $enc($html);
        if (strlen($json) > self::WEB_MAX) {
            $json = $enc((string) preg_replace('/<img\b[^>]*src="data:[^"]*"[^>]*>/i', '', $html)); // встроенные картинки не влезают в настройку
        }

        return strlen($json) > self::WEB_MAX ? null : $json;
    }

    /**
     * Документ из прежнего текста инструкции (заголовок, Markdown с «===» и [[метками]], блок помощи) по языкам: шапка, заголовок, текстовые блоки
     * (разделы «## » нумеруются), «Новый лист», блок помощи — внизу каждого листа. Структура берётся из украинского текста; язык с другой
     * структурой (иначе разбит на листы или блоки) получает украинский текст — в warnings.
     *
     * @param array<string,string> $title язык => текст
     * @return array{doc:array,warnings:list<string>}
     */
    public static function fromTexts(array $title, array $text, array $help): array
    {
        $seg = [];
        foreach (array_keys(Tpl::LANGS) as $l) {
            $seg[$l] = self::segments((string) ($text[$l] ?? ''));
        }
        $base = $seg['uk'];
        $sig = static fn (array $s): string => implode('|', array_map(static fn ($x) => $x[0] . ':' . $x[1], $s));
        $warnings = [];
        foreach ($seg as $l => $s) {
            if ($sig($s) !== $sig($base)) {
                $warnings[] = 'Текст инструкции (' . $l . ') разбит на листы и блоки иначе, чем украинский: в конструкторе у этого языка — украинский текст, переведите заново.';
                $seg[$l] = $base;
            }
        }
        $tr = static fn (array $by): array => array_map('trim', $by);
        $blocks = [
            ['type' => 'header', 'if' => '!web', 'set' => [], 'children' => []],
            ['type' => 'heading', 'if' => '!web', 'set' => ['text' => $tr($title), 'level' => '2'], 'children' => []],
        ];
        foreach ($base as $i => [$kind, $if]) {
            if ($kind === 'break') {
                $blocks[] = ['type' => 'page-break', 'if' => '', 'set' => [], 'children' => []];
                continue;
            }
            $md = [];
            foreach (array_keys(Tpl::LANGS) as $l) {
                $md[$l] = $seg[$l][$i][2];
            }
            $blocks[] = ['type' => 'text', 'if' => $if, 'set' => ['text' => $md, 'numbered' => true], 'children' => []];
        }
        if (implode('', $help) !== '') {
            $blocks[] = ['type' => 'page-footer', 'if' => '', 'set' => ['in_mail' => true], 'children' => [
                ['type' => 'box', 'if' => '', 'set' => ['numbered' => 'none', 'align' => 'left', 'border' => '#0f9d78'], 'children' => [
                    ['type' => 'text', 'if' => '', 'set' => ['text' => $tr($help)], 'children' => []],
                ]],
            ]];
        }

        return ['doc' => ['subject' => $tr($title), 'blocks' => $blocks], 'warnings' => $warnings];
    }

    /** @return list<array{0:string,1:string,2:string}> [text|break, условие, Markdown] */
    private static function segments(string $md): array
    {
        $out = [];
        $buf = [];
        $if = '';
        $flush = static function () use (&$out, &$buf, &$if): void {
            $t = trim(implode("\n", $buf));
            if ($t !== '') {
                $out[] = ['text', $if, $t];
            }
            $buf = [];
        };
        foreach (explode("\n", str_replace("\r\n", "\n", $md)) as $line) {
            $t = trim($line);
            if (preg_match('/^={3,}$/', $t) === 1) {
                $flush();
                $out[] = ['break', '', ''];
            } elseif (preg_match('/^\[\[([a-z][a-z0-9_-]*)\]\]$/', $t, $m) === 1) {
                $flush();
                $if = $m[1];
            } elseif (preg_match('/^\[\[\/[a-z][a-z0-9_-]*\]\]$/', $t) === 1) {
                $flush();
                $if = '';
            } else {
                $buf[] = $line;
            }
        }
        $flush();

        return $out;
    }
}
