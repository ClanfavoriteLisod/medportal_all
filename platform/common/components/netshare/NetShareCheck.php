<?php

declare(strict_types=1);

namespace common\components\netshare;

use common\models\NetShare;

/**
 * Проверка сетевого диска от пользователя веб-сервера: подключён ли (CIFS в /proc/self/mountinfo), читается ли, пишется ли (если «с записью»).
 * Обращение к папке само подключает диск (automount). Итог сохраняется у диска (checked_at, check_ok, check_message).
 */
final class NetShareCheck
{
    /**
     * @return array{ok: bool, message: string, lines: list<array{0: string, 1: string}>}
     */
    public static function check(NetShare $d, bool $save = true): array
    {
        $r = self::run($d);
        if ($save && !$d->isNewRecord) {
            $d->updateAttributes(['checked_at' => time(), 'check_ok' => $r['ok'], 'check_message' => mb_substr($r['message'], 0, 512)]);
        }

        return $r;
    }

    private static function run(NetShare $d): array
    {
        $path = $d->mountPoint();
        $lines = [];
        if (!$d->enabled) {
            return self::result(false, 'Диск выключен — не подключается.', [['warn', 'Выключен']]);
        }
        // обращение к каталогу запускает automount; если сервер недоступен — ждёт до тайм-аута подключения
        $listing = @scandir($path);
        if (!is_dir($path)) {
            return self::result(false, 'Не подключён: нет папки ' . $path . ' (подключает служба после сохранения — см. «Задания»).', [['fail', 'Нет папки ' . $path]]);
        }
        $m = self::mountOf($path);
        if ($m === null) {
            $lines[] = ['warn', 'Не удалось прочитать список подключений (/proc/self/mountinfo).'];
        } elseif ($m['point'] !== $path || !in_array($m['type'], ['cifs', 'smb3'], true)) {
            $why = $m['type'] === 'autofs' ? 'служба подключения есть, но сервер не ответил или отказал во входе' : 'на месте папка ' . $m['point'] . ' (' . $m['type'] . ')';
            $lines[] = ['fail', 'Не подключён: ' . $why . '.'];

            return self::result(false, 'Не подключён: ' . $why . '. Подробности — в заявке подключения («Задания»).', $lines);
        } else {
            $lines[] = ['ok', 'Подключён: ' . $m['source'] . ($m['ro'] ? ', только чтение' : ', с записью')];
            if ($m['ro'] !== ($d->mode === NetShare::MODE_RO)) {
                $lines[] = ['warn', 'Режим не совпадает с настройкой (' . NetShare::modes()[$d->mode] . ') — нажмите «Подключить заново».'];
            }
        }
        if ($listing === false) {
            $lines[] = ['fail', 'Папка не читается пользователем ' . self::processUser() . '.'];

            return self::result(false, 'Подключён, но не читается (права учётной записи на файловом сервере?).', $lines);
        }
        $n = count(array_diff($listing, ['.', '..']));
        $lines[] = ['ok', 'Читается: ' . $n . ' в корне'];
        if ($d->mode === NetShare::MODE_RW) {
            $probe = $path . '/.netshare-check-' . getmypid();
            if (@file_put_contents($probe, 'ok') === 2) {
                @unlink($probe);
                $lines[] = ['ok', 'Запись работает'];
            } else {
                $lines[] = ['fail', 'Записать не удалось (права учётной записи на файловом сервере?).'];
            }
        }
        $fail = array_filter($lines, static fn ($l) => $l[0] === 'fail') !== [];
        $warn = array_filter($lines, static fn ($l) => $l[0] === 'warn') !== [];

        return self::result(!$fail, $fail ? 'Ошибка: ' . end($lines)[1] : ($warn ? 'Подключён, есть замечания.' : 'Подключён, ' . mb_strtolower(NetShare::modes()[$d->mode]) . '.'), $lines);
    }

    /**
     * Подключение, в котором лежит путь: точка, тип ФС, источник, только чтение. Из /proc/self/mountinfo (самое длинное совпадение).
     *
     * @return array{point: string, type: string, source: string, ro: bool}|null
     */
    public static function mountOf(string $path, string $mountinfo = '/proc/self/mountinfo'): ?array
    {
        $text = @file_get_contents($mountinfo);
        if ($text === false) {
            return null;
        }
        $real = realpath($path) ?: $path;
        $best = null;
        foreach (explode("\n", $text) as $line) {
            // 36 35 98:0 /mnt1 /mnt2 rw,noatime master:1 - ext3 /dev/root rw,errors=continue
            $parts = explode(' - ', $line, 2);
            if (count($parts) !== 2) {
                continue;
            }
            $a = explode(' ', $parts[0]);
            $b = explode(' ', $parts[1]);
            if (count($a) < 6 || count($b) < 3) {
                continue;
            }
            $point = stripcslashes($a[4]); // пробелы в путях записаны как \040
            if ($real === $point || str_starts_with($real, rtrim($point, '/') . '/') || $point === '/') {
                // при automount на одной точке две строки: autofs и поверх неё cifs — берётся последняя (верхняя)
                if ($best === null || strlen($point) >= strlen($best['point'])) {
                    $opts = explode(',', $a[5] . ',' . $b[2]);
                    $best = ['point' => $point, 'type' => $b[0], 'source' => stripcslashes($b[1]), 'ro' => in_array('ro', $opts, true)];
                }
            }
        }

        return $best;
    }

    public static function processUser(): string
    {
        if (function_exists('posix_geteuid') && function_exists('posix_getpwuid')) {
            $u = posix_getpwuid(posix_geteuid());
            if (is_array($u)) {
                return (string) $u['name'];
            }
        }

        return (string) get_current_user();
    }

    private static function result(bool $ok, string $message, array $lines): array
    {
        return ['ok' => $ok, 'message' => $message, 'lines' => $lines];
    }
}
