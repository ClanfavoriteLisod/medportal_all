<?php
// namespace common\components\handout\tpl

declare(strict_types=1);

namespace common\components\handout\tpl;

use common\components\i18n\PortalLang;
use common\components\portal\Branding;
use common\components\qr\QrCode;
use Twig\Environment;
use Twig\Extension\SandboxExtension;
use Twig\Loader\ArrayLoader;
use Twig\Markup;
use Twig\Sandbox\SecurityPolicy;
use Twig\TwigFilter;
use Twig\TwigFunction;
use yii\helpers\Html;
use yii\helpers\HtmlPurifier;
use yii\helpers\Markdown;

/**
 * Сборка документа конструктора из блоков: печать (листы, низ листа, CSS), письмо (HTML целиком), текст письма.
 *
 * Каждый блок рисует шаблон своего типа (Twig в режиме песочницы: только разрешённые теги, фильтры и функции — см. описание в backend,
 * «Шаблоны документов → Как устроены блоки»). Ошибка в шаблоне блока не роняет документ: на месте блока — красная пометка, текст ошибки — в warnings().
 * Особые типы: `frame` — общая рамка (CSS листа, оболочка письма и текста), `page-break` — новый лист, `page-footer` — низ каждого листа.
 */
final class TplRenderer
{
    private Environment $twig;
    private string $target = 'print';
    /** @var list<string> */
    private array $warnings = [];
    /** @var array<string,true> типы, попавшие в документ (их CSS) */
    private array $used = [];
    private int $sections = 0;
    private array $theme;
    private array $vars;
    private array $flags;
    /** @var list<string> флаги, которые решает портал (web()) */
    private array $deferred = [];

    /**
     * @param array{subject:mixed,blocks:list<array>} $doc
     * @param string $lang uk | ru | en
     * @param array{vars?:array<string,string>,flags?:array<string,bool>,contacts?:array{phones?:list<string>,admin?:?array{name:string,phone:string}}} $data
     * @param array{showHidden?:bool,trace?:bool,mask?:bool,embed?:callable(string,string,string):string,theme?:array} $opt
     *   showHidden — показать и скрытые условием блоки (предпросмотр); trace — пометить блоки data-tpl-path (выбор блока щелчком в предпросмотре);
     *   mask — в тексте письма пароли точками (история уведомлений); embed — вложить картинку в письмо (данные, mime, имя) → адрес cid:…; без него — картинка data:
     */
    public function __construct(private array $doc, private string $lang, private array $data, private array $opt = [])
    {
        $this->theme = $opt['theme'] ?? Tpl::theme();
        $this->vars = ['today' => date('d.m.Y')] + (array) ($data['vars'] ?? []);
        $this->flags = (array) ($data['flags'] ?? []);
        $this->twig = self::environment($this);
    }

    /** Тема письма / заголовок документа (имя файла PDF). */
    public function subject(): string
    {
        $w = [];

        return trim(TplFields::sub((string) TplFields::lang($this->doc['subject'] ?? '', $this->lang), $this->vars, $this->flags, $w));
    }

    /** @return array{pages:list<string>,foot:string,css:string} листы (без шапки страницы — она тоже блок), низ каждого листа, CSS */
    public function print(): array
    {
        $this->target('print');
        $pages = [''];
        $foot = '';
        foreach ($this->visible($this->doc['blocks'], '') as [$b, $pos, $count, $path, $hidden]) {
            $code = $b['type'];
            $sys = Tpl::type($code)['system'] ?? '';
            if ($sys === 'page-break') {
                if (!$hidden) {
                    $pages[] = '';
                }
                continue;
            }
            $html = $this->block($b, $pos, $count, $path, $hidden);
            if ($sys === 'page-footer') {
                $foot .= $html;
            } else {
                $pages[count($pages) - 1] .= $html;
            }
        }
        $pages = array_values(array_filter($pages, static fn (string $p): bool => trim(strip_tags($p, '<img>')) !== ''));

        return ['pages' => $pages, 'foot' => $foot, 'css' => $this->css()];
    }

    /** Письмо целиком (рамка `frame` → mail, внутри — блоки). */
    public function mail(): string
    {
        $this->target('mail');
        $content = '';
        foreach ($this->visible($this->doc['blocks'], '') as [$b, $pos, $count, $path, $hidden]) {
            $type = Tpl::type($b['type']);
            if (($type['system'] ?? '') === 'page-break' || $hidden) {
                continue;
            }
            $content .= $this->block($b, $pos, $count, $path, false);
        }

        return $this->frame('mail', $content);
    }

    /** Текст письма без разметки. */
    public function text(): string
    {
        $this->target('text');
        $out = '';
        foreach ($this->visible($this->doc['blocks'], '') as [$b, $pos, $count, $path, $hidden]) {
            if (!$hidden && (Tpl::type($b['type'])['system'] ?? '') !== 'page-break') {
                $out .= $this->block($b, $pos, $count, $path, false) . "\n";
            }
        }
        $out = $this->frame('text', $out);

        return trim((string) preg_replace("/\n{3,}/", "\n\n", (string) preg_replace('/[ \t]+\n/', "\n", html_entity_decode($out, ENT_QUOTES | ENT_HTML5, 'UTF-8'))));
    }

    /**
     * Страница на портале: блоки подряд (новый лист — ничего, низ листа — в конце), без рамки документа. Условия по модулям клиники не решаются здесь,
     * а остаются атрибутом data-tpl-if (портал решает сам, по своему знанию модулей клиники — Guide::web()); условия, которые от модулей не зависят
     * (web, print, mail), решаются сразу. Нумерация разделов «## » — счётчиком CSS (скрытый портала раздел не оставляет дыры).
     *
     * @param list<string> $deferred флаги, которые решает портал
     * @return array{html:string,css:string}
     */
    public function web(array $deferred = []): array
    {
        $this->target('web');
        $this->deferred = array_values(array_intersect($deferred, array_keys($this->flags)));
        $html = '';
        $foot = '';
        foreach ($this->visible($this->doc['blocks'], '') as [$b, $pos, $count, $path, $hidden]) {
            $sys = Tpl::type($b['type'])['system'] ?? '';
            if ($sys === 'page-break' || $hidden) {
                continue;
            }
            $out = $this->block($b, $pos, $count, $path, false);
            $sys === 'page-footer' ? $foot .= $out : $html .= $out;
        }
        $this->deferred = [];
        $css = '';
        foreach (array_keys($this->used) as $code) {
            if ($code !== 'frame') {
                $css .= "\n" . $this->renderCss($code);
            }
        }

        return ['html' => '<div class="tpl-web">' . $html . $foot . '</div>', 'css' => ".tpl-web { counter-reset: tplsec; }\n.tpl-web h2.tpl-num::before { counter-increment: tplsec; content: counter(tplsec) '. '; }\n" . $css . "\n" . $this->theme['css']];
    }

    /** @return list<string> замечания: ошибки шаблонов, неизвестные подстановки и условия */
    public function warnings(): array
    {
        return array_values(array_unique($this->warnings));
    }

    /** Что собирается: print | mail | text | web — и условия-цели (print, mail, web: «показывать только в письме» и т. п.). */
    private function target(string $t): void
    {
        $this->target = $t;
        $this->flags['print'] = $t === 'print';
        $this->flags['mail'] = $t === 'mail' || $t === 'text';
        $this->flags['web'] = $t === 'web';
    }

    /** CSS листов: рамка, типы блоков документа, свой CSS из оформления. */
    public function css(): string
    {
        $css = $this->renderCss('frame');
        foreach (array_keys($this->used) as $code) {
            if ($code !== 'frame') {
                $css .= "\n" . $this->renderCss($code);
            }
        }

        return $css . "\n" . $this->theme['css'];
    }

    /** CSS рамки и всех типов блоков (не только попавших в документ). */
    public function cssAll(): string
    {
        foreach (array_keys(Tpl::types()) as $code) {
            $this->used[$code] = true;
        }

        return $this->css();
    }

    // ---- блоки ----

    /** @return list<array{0:array,1:int,2:int,3:string,4:bool}> блок, позиция и число видимых соседей, путь, скрыт ли (показан в предпросмотре) */
    private function visible(array $blocks, string $prefix): array
    {
        $out = [];
        $shown = [];
        foreach ($blocks as $i => $b) {
            $unknown = [];
            if ($this->deferred !== [] && ($v = self::partial((string) $b['if'], $this->flags, $this->deferred)) === null) {
                $out[] = [$b + ['defer' => true], 0, 0, $prefix . $i, false]; // решит портал: блок есть, номер — как у видимого
                $shown[] = count($out) - 1;
                continue;
            }
            $ok = TplExpr::test((string) $b['if'], $this->flags, $unknown);
            foreach ($unknown as $u) {
                $this->warnings[] = 'Неизвестное условие «' . $u . '» у блока «' . (Tpl::type($b['type'])['title'] ?? $b['type']) . '». Есть: ' . implode(', ', array_keys($this->flags)) . '.';
            }
            if ($ok || !empty($this->opt['showHidden'])) {
                $out[] = [$b, 0, 0, $prefix . $i, !$ok];
                if ($ok) {
                    $shown[] = count($out) - 1;
                }
            }
        }
        foreach ($shown as $n => $k) {
            $out[$k][1] = $n + 1;
            $out[$k][2] = count($shown);
        }

        return $out;
    }

    /** Условие при всех сочетаниях отложенных флагов: true / false — всегда так, null — зависит от них (решит портал). */
    private static function partial(string $expr, array $flags, array $deferred): ?bool
    {
        if (trim($expr) === '') {
            return true;
        }
        $seen = [];
        $n = min(count($deferred), 8);
        for ($m = 0; $m < (1 << $n); $m++) {
            $f = $flags;
            foreach (array_slice($deferred, 0, $n) as $k => $name) {
                $f[$name] = (bool) ($m & (1 << $k));
            }
            $seen[TplExpr::test($expr, $f) ? 1 : 0] = true;
            if (count($seen) === 2) {
                return null;
            }
        }

        return isset($seen[1]);
    }

    private function block(array $b, int $pos, int $count, string $path, bool $hidden): string
    {
        $type = Tpl::type($b['type']);
        if ($type === null) {
            $this->warnings[] = 'Нет типа блока «' . $b['type'] . '» (удалён?) — блок не выводится.';

            return $this->target === 'text' ? '' : $this->error('нет типа блока «' . $b['type'] . '»');
        }
        $this->used[$type['code']] = true;
        $set = TplFields::resolve($type['fields'], $b['set'], $this->lang, $this->vars, $this->flags, $this->warnings);
        $items = [];
        if ($type['container']) {
            foreach ($this->visible($b['children'], $path . '.') as [$c, $cp, $cc, $cpath, $ch]) {
                if ($ch && $this->target !== 'print') {
                    continue;
                }
                $items[] = new Markup($this->block($c, $cp, $cc, $cpath, $ch), 'UTF-8');
            }
        }
        $out = $this->renderType($type, $this->target, [
            'b' => $set, 'children' => new Markup(implode('', array_map('strval', $items)), 'UTF-8'), 'items' => $items,
            'pos' => $pos, 'count' => $count,
        ]);
        if (!empty($b['defer'])) {
            return '<div data-tpl-if="' . Html::encode($b['if']) . '">' . $out . '</div>';
        }
        if ($this->target !== 'print') {
            return $out;
        }
        if ($hidden) {
            $out = '<div class="tpl-hidden"><div class="tpl-hidden-label">' . Html::encode('Скрыт: «' . $b['if'] . '» — не выполнено. Пациент этого не увидит.') . '</div>' . $out . '</div>';
        }

        return !empty($this->opt['trace']) ? '<div class="tpl-b" data-tpl-path="' . Html::encode($path) . '">' . $out . '</div>' : $out;
    }

    private function frame(string $target, string $content): string
    {
        $type = Tpl::type('frame');
        if ($type === null || trim($type[$target]) === '') {
            return $content;
        }
        $this->target = $target;

        return $this->renderType($type, $target, ['b' => [], 'content' => new Markup($content, 'UTF-8'), 'subject' => $this->subject(), 'children' => new Markup($content, 'UTF-8'), 'items' => [], 'pos' => 1, 'count' => 1]);
    }

    private function renderType(array $type, string $target, array $ctx): string
    {
        $src = $target === 'web' ? $type['print'] : ($type[$target] !== '' ? $type[$target] : ($target === 'mail' ? $type['print'] : '')); // портал — как печать
        if (trim($src) === '') {
            return '';
        }
        $name = 'b/' . $type['code'] . '/' . $target;
        try {
            $this->loader()->setTemplate($name, $src);

            return $this->twig->render($name, $ctx + $this->globals());
        } catch (\Throwable $e) {
            $this->warnings[] = 'Шаблон блока «' . $type['title'] . '» (' . $target . '): ' . self::errorText($e);

            return $target === 'text' ? '' : $this->error('«' . $type['title'] . '»: ' . self::errorText($e));
        }
    }

    private function renderCss(string $code): string
    {
        $type = Tpl::type($code);
        if ($type === null || trim($type['css']) === '') {
            return '';
        }
        $name = 'b/' . $code . '/css';
        try {
            $this->loader()->setTemplate($name, $type['css']);

            return $this->twig->render($name, $this->globals());
        } catch (\Throwable $e) {
            $this->warnings[] = 'CSS блока «' . $type['title'] . '»: ' . self::errorText($e);

            return '';
        }
    }

    private function globals(): array
    {
        return ['theme' => $this->theme, 'lang' => $this->lang, 'target' => $this->target, 'data' => $this->vars, 'flags' => $this->flags, 'mask' => !empty($this->opt['mask'])];
    }

    private function loader(): ArrayLoader
    {
        /** @var ArrayLoader $l */
        $l = $this->twig->getLoader();

        return $l;
    }

    private function error(string $text): string
    {
        return '<div style="border:2px solid #d9534f;color:#b52b27;padding:4px 8px;margin:4px 0;font:12px Arial,sans-serif">' . Html::encode('Ошибка шаблона: ' . $text) . '</div>';
    }

    private static function errorText(\Throwable $e): string
    {
        $msg = $e instanceof \Twig\Error\Error ? $e->getRawMessage() . ($e->getTemplateLine() > 0 ? ' (строка ' . $e->getTemplateLine() . ')' : '') : $e->getMessage();

        return mb_strimwidth($msg, 0, 300, '…');
    }

    // ---- функции шаблонов ----

    /** Картинка: в письме — вложением (cid), иначе — data:. */
    private function src(string $data, string $mime, string $name): string
    {
        if ($this->target === 'mail' && isset($this->opt['embed'])) {
            return (string) ($this->opt['embed'])($data, $mime, $name);
        }

        return 'data:' . $mime . ';base64,' . base64_encode($data);
    }

    public function fnQr(string $text, int $scale = 0): string
    {
        $text = trim($text);
        if ($text === '') {
            return '';
        }
        $png = QrCode::png($text, $scale > 0 ? $scale : ($this->target === 'mail' ? 5 : 6), $this->target === 'mail' ? 3 : 2);

        return $png === null ? '' : $this->src($png, 'image/png', 'qr' . substr(md5($text), 0, 6) . '.png');
    }

    public function fnLogo(): string
    {
        $logo = Branding::logo();
        $ok = $this->target === 'mail' ? ['image/png', 'image/jpeg'] : ['image/png', 'image/jpeg', 'image/gif'];
        if ($logo === null || !in_array($logo['mime'], $ok, true)) {
            return '';
        }

        return $this->src((string) file_get_contents($logo['path']), $logo['mime'], 'logo.' . ($logo['mime'] === 'image/png' ? 'png' : 'jpg'));
    }

    public function fnImage(mixed $id): string
    {
        $a = is_numeric($id) ? Tpl::asset((int) $id) : null;

        return $a === null ? '' : $this->src($a['data'], $a['mime'], $a['name']);
    }

    /** @return list<array{label:string,value:string}> телефоны клиники и личный администратор пациента */
    public function fnContacts(bool $phones = true, bool $admin = true): array
    {
        $c = (array) ($this->data['contacts'] ?? []);
        $out = [];
        if ($phones && ($c['phones'] ?? []) !== []) {
            $out[] = ['label' => $this->fnT('Телефоны клиники'), 'value' => implode(', ', $c['phones'])];
        }
        if ($admin && ($c['admin'] ?? null) !== null) {
            $out[] = ['label' => $this->fnT('Личный администратор') . ': ' . $c['admin']['name'], 'value' => (string) $c['admin']['phone']];
        }

        return $out;
    }

    public function fnT(string $ru, array $params = []): string
    {
        return PortalLang::t($ru, $params, Tpl::CODES[$this->lang] ?? 'uk-UA');
    }

    /**
     * Markdown → безопасный HTML. numbered — разделы «## » нумеруются по порядку во всём документе. В письме абзацам и спискам
     * добавляются отступы прямо в теги (почтовые программы не знают CSS страницы).
     */
    public function fnMd(string $md, bool $numbered = false): string
    {
        if ($numbered && $this->target !== 'web') {
            $md = (string) preg_replace_callback('/^##[ \t]+(?:\d+[.)][ \t]*)?(?=\S)/m', fn (): string => '## ' . (++$this->sections) . '. ', $md);
        } elseif ($numbered) {
            $md = (string) preg_replace('/^(##[ \t]+)\d+[.)][ \t]*(?=\S)/m', '$1', $md); // на портале номер ставит счётчик CSS (tpl-num)
        }
        $html = trim(HtmlPurifier::process(Markdown::process($md, 'gfm'), static function ($config): void {
            $config->set('HTML.Allowed', 'h1,h2,h3,h4,p,br,hr,strong,b,em,i,u,s,del,ol[start],ul,li,blockquote,code,pre,a[href|title],table,thead,tbody,tr,th,td');
            $config->set('URI.AllowedSchemes', ['http' => true, 'https' => true, 'mailto' => true, 'tel' => true]);
            $config->set('Attr.EnableID', false);
            $config->set('Cache.DefinitionImpl', null);
        }));
        if ($numbered && $this->target === 'web') {
            $html = str_replace('<h2>', '<h2 class="tpl-num">', $html);
        }
        if ($this->target === 'mail') {
            $t = $this->theme;
            $html = strtr($html, [
                '<p>' => '<p style="margin:0 0 8px;">', '<ul>' => '<ul style="margin:0 0 8px;padding-left:22px;">', '<ol>' => '<ol style="margin:0 0 8px;padding-left:22px;">',
                '<li>' => '<li style="margin:0 0 3px;">', '<h2>' => '<h2 style="margin:16px 0 6px;font-size:18px;line-height:24px;color:' . $t['primary_dark'] . ';">',
                '<h3>' => '<h3 style="margin:12px 0 4px;font-size:15px;line-height:21px;">', '<em>' => '<em style="font-style:normal;color:' . $t['muted'] . ';">',
                '<a ' => '<a style="color:' . $t['primary_dark'] . ';" ',
            ]);
        }

        return $html;
    }

    private static function environment(self $r): Environment
    {
        $twig = new Environment(new ArrayLoader(), [
            'autoescape' => static fn (string $name): string|false => str_ends_with($name, '/text') || str_ends_with($name, '/css') ? false : 'html',
            'strict_variables' => false, 'cache' => false, 'optimizations' => 0,
        ]);
        $policy = new SecurityPolicy(
            ['if', 'for', 'set', 'apply'],
            ['escape', 'e', 'raw', 'upper', 'lower', 'capitalize', 'title', 'trim', 'length', 'join', 'default', 'nl2br', 'replace', 'split', 'first', 'last', 'slice',
                'number_format', 'url_encode', 'striptags', 'format', 'abs', 'round', 'keys', 'merge', 'batch', 'reverse', 'sort', 'json_encode', 'md', 'date'],
            [Markup::class => ['__tostring']],
            [],
            ['qr', 'logo', 'image', 'contacts', 't', 'range', 'max', 'min', 'cycle']
        );
        $twig->addExtension(new SandboxExtension($policy, true));
        $twig->addFunction(new TwigFunction('qr', [$r, 'fnQr']));
        $twig->addFunction(new TwigFunction('logo', [$r, 'fnLogo']));
        $twig->addFunction(new TwigFunction('image', [$r, 'fnImage']));
        $twig->addFunction(new TwigFunction('contacts', [$r, 'fnContacts']));
        $twig->addFunction(new TwigFunction('t', [$r, 'fnT']));
        $twig->addFilter(new TwigFilter('md', [$r, 'fnMd'], ['is_safe' => ['html']]));

        return $twig;
    }
}
