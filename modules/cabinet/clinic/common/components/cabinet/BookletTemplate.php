<?php
// namespace common\components\cabinet

declare(strict_types=1);

namespace common\components\cabinet;

/**
 * Шаблон буклета (текст из настроек cabinet.booklet_*; правят в редакторе backend) → модель листа BookletSheet (её рисуют печать, PDF и письмо).
 *
 * Разметка (каждая команда — отдельной строкой):
 *   # Заголовок                 — заголовок листа (необязательно);
 *   первый абзац до блоков      — приветствие (ФИО в нём выделяется), следующие — вступление;
 *   [[box Название]] … [[/box]] — блок в рамке (несколько — рядом, с номерами; один — по центру);
 *     внутри: строки текста — примечания (до QR/полей — над ними, после — под ними), [[qr {link}]] — QR-код и адрес текстом,
 *     [[field Подпись | значение]] — строка «подпись — значение», [[secret Подпись | значение]] — крупным моноширинным (пароль);
 *   [[warn]] … [[/warn]]        — предупреждение внизу листа;
 *   [[if флаг]] … [[/if]]       — строки только при условии: `флаг`, `!флаг` (нет), `a | b` (любое из);
 *   {переменная}                — значение (ФИО, ссылка, пароль…; список — у документа).
 */
final class BookletTemplate
{
    /**
     * @param array<string,string> $vars  переменная => значение (пусто — пустая строка)
     * @param array<string,bool>   $flags флаг => значение
     * @return array{title:?string,hello:string,lead:string,boxes:list<array<string,mixed>>,single:bool,warn:string,warnings:list<string>}
     */
    public static function parse(string $tpl, array $vars, array $flags): array
    {
        $warnings = [];
        $lines = self::conditions(explode("\n", str_replace("\r\n", "\n", $tpl)), $flags, $warnings);
        $title = null;
        $paras = [[]];
        $boxes = [];
        $box = null;
        $warn = [];
        $inWarn = false;
        $lost = [];
        $sub = static function (string $s) use ($vars, &$warnings): string {
            return (string) preg_replace_callback('/\{([a-z_]+)\}/', static function (array $m) use ($vars, &$warnings): string {
                if (!array_key_exists($m[1], $vars)) {
                    $warnings[] = 'Неизвестная подстановка {' . $m[1] . '}. Есть: ' . implode(', ', array_map(static fn ($k) => '{' . $k . '}', array_keys($vars))) . '.';

                    return $m[0];
                }

                return $vars[$m[1]];
            }, $s);
        };
        $close = static function () use (&$box, &$boxes): void {
            if ($box !== null) {
                $boxes[] = $box;
                $box = null;
            }
        };
        foreach ($lines as $raw) {
            $line = trim($raw);
            if (preg_match('/^\[\[box(?:\s+(.*))?\]\]$/u', $line, $m) === 1) {
                if ($box !== null) {
                    $warnings[] = 'Блок «' . $box['title'] . '» не закрыт строкой [[/box]] перед следующим [[box]].';
                }
                $close();
                $box = ['n' => null, 'title' => $sub(trim($m[1] ?? '')), 'notes' => [], 'qr' => null, 'url' => null, 'rows' => [], 'after' => [], 'w' => false];
                continue;
            }
            if ($line === '[[/box]]') {
                if ($box === null) {
                    $warnings[] = 'Лишняя строка [[/box]] — блок не открыт.';
                }
                $close();
                continue;
            }
            if ($line === '[[warn]]') {
                $close();
                $inWarn = true;
                continue;
            }
            if ($line === '[[/warn]]') {
                $inWarn = false;
                continue;
            }
            if ($box !== null && preg_match('/^\[\[(qr|field|secret)(?:\s+(.*))?\]\]$/u', $line, $m) === 1) {
                $arg = $sub(trim($m[2] ?? ''));
                if ($m[1] === 'qr') {
                    if ($arg !== '') {
                        $box['qr'] = $arg;
                        $box['url'] = $arg;
                    }
                } else {
                    [$label, $value] = array_map('trim', array_pad(explode('|', $arg, 2), 2, ''));
                    $box['rows'][] = [$label, $value !== '' ? $value : '—', $m[1] === 'secret'];
                }
                $box['w'] = true;
                continue;
            }
            if (preg_match('/^\[\[.*\]\]$/u', $line) === 1) {
                $warnings[] = 'Непонятная команда ' . $line . ($box === null && preg_match('/^\[\[(qr|field|secret)/', $line) === 1 ? ' — она работает только внутри [[box]] … [[/box]].' : '.');
                continue;
            }
            if ($inWarn) {
                if ($line !== '') {
                    $warn[] = $sub($line);
                }
                continue;
            }
            if ($box !== null) {
                if ($line !== '') {
                    $box[$box['w'] ? 'after' : 'notes'][] = $sub($line);
                }
                continue;
            }
            if ($title === null && $paras === [[]] && $boxes === [] && str_starts_with($line, '# ')) {
                $title = $sub(trim(substr($line, 2)));
                continue;
            }
            if ($line === '') {
                if (end($paras) !== []) {
                    $paras[] = [];
                }
                continue;
            }
            if ($boxes !== []) {
                $lost[] = $line;
                continue;
            }
            $paras[count($paras) - 1][] = $sub($line);
        }
        if ($box !== null) {
            $warnings[] = 'Блок «' . $box['title'] . '» не закрыт: в конце нужна строка [[/box]].';
        }
        $close();
        if ($inWarn) {
            $warnings[] = 'Предупреждение не закрыто: в конце нужна строка [[/warn]].';
        }
        if ($lost !== []) {
            $warnings[] = 'Текст между блоками не выводится — перенесите его внутрь [[box]] или [[warn]]: «' . mb_strimwidth($lost[0], 0, 60, '…') . '».';
        }
        if ($boxes === []) {
            $warnings[] = 'Нет ни одного блока [[box]] — лист будет без QR-кода и данных для входа.';
        }
        $paras = array_values(array_filter(array_map(static fn (array $p): string => implode(' ', $p), $paras), static fn (string $p): bool => $p !== ''));
        $count = count($boxes);
        foreach ($boxes as $i => &$b) {
            $b['n'] = $count > 1 ? $i + 1 : null;
            $b['after'] = $b['after'] !== [] ? implode(' ', $b['after']) : null;
            unset($b['w']);
        }
        unset($b);

        return [
            'title' => $title !== '' ? $title : null, 'hello' => $paras[0] ?? '', 'lead' => implode(' ', array_slice($paras, 1)),
            'boxes' => $boxes, 'single' => $count === 1, 'warn' => implode(' ', $warn), 'warnings' => array_values(array_unique($warnings)),
        ];
    }

    /**
     * Строки, видимые при флагах: блоки [[if …]] … [[/if]] (вложенные — тоже).
     *
     * @param list<string> $lines
     * @return list<string>
     */
    private static function conditions(array $lines, array $flags, array &$warnings): array
    {
        $out = [];
        $stack = [];
        foreach ($lines as $line) {
            $t = trim($line);
            if (preg_match('/^\[\[if\s+(.+?)\]\]$/u', $t, $m) === 1) {
                $ok = false;
                foreach (explode('|', $m[1]) as $term) {
                    $term = trim($term);
                    $neg = str_starts_with($term, '!');
                    $name = ltrim($term, '! ');
                    if (!array_key_exists($name, $flags)) {
                        $warnings[] = 'Неизвестное условие «' . $name . '» в [[if ' . $m[1] . ']]. Есть: ' . implode(', ', array_keys($flags)) . '.';
                    }
                    $ok = $ok || ((bool) ($flags[$name] ?? false) !== $neg);
                }
                $stack[] = $ok;
                continue;
            }
            if ($t === '[[/if]]') {
                if ($stack === []) {
                    $warnings[] = 'Лишняя строка [[/if]] — условие не открыто.';
                }
                array_pop($stack);
                continue;
            }
            if (!in_array(false, $stack, true)) {
                $out[] = $line;
            }
        }
        if ($stack !== []) {
            $warnings[] = 'Условие [[if …]] не закрыто: в конце нужна строка [[/if]].';
        }

        return $out;
    }
}
