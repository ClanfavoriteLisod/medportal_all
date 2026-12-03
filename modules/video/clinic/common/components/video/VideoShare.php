<?php
// namespace common\components\video

declare(strict_types=1);

namespace common\components\video;

use common\models\VideoSource;

/**
 * Общая папка с записями (источник видео) на сервере клиники: подключена ли, читается ли, какие записи в ней есть.
 * Папку подключает `setup-video-share.sh` (CIFS, только чтение); здесь — только чтение каталогов.
 */
final class VideoShare
{
    /** Сколько каталогов и файлов просматривать за раз (общая папка может быть большой). */
    public const SCAN_LIMIT = 20000;
    /** Глубина вложенности: `RECORD/<месяц>/<запись>/<файл>`. */
    public const SCAN_DEPTH = 4;
    /** Ограничение по времени просмотра, секунд. */
    public const SCAN_SECONDS = 8.0;

    /**
     * «Проверить доступ»: папка есть, подключена, читается; последние записи.
     *
     * @return array{ok: bool, message: string, lines: list<array{0: string, 1: string}>, files: list<array>, total: int, partial: bool}
     */
    public static function check(VideoSource $s, int $limit = 15): array
    {
        $lines = [];
        $path = $s->mount_path;
        if (!is_dir($path)) {
            return self::result(false, 'Папка ' . $path . ' не найдена на сервере — подключите общую папку (setup-video-share.sh).', [['fail', 'Нет папки ' . $path]]);
        }
        $mount = self::mountOf($path);
        if ($mount === null) {
            $lines[] = ['warn', 'Не удалось прочитать список подключений (/proc/self/mountinfo).'];
        } elseif ($mount['point'] !== (realpath($path) ?: $path)) {
            $lines[] = ['warn', 'Папка не подключена отдельно: это часть ' . $mount['point'] . ' (' . $mount['type'] . '). Если общая папка должна быть здесь — она не смонтирована.'];
        } else {
            $lines[] = [in_array($mount['type'], ['cifs', 'smb3', 'nfs', 'nfs4'], true) ? 'ok' : 'warn', 'Подключена: ' . $mount['source'] . ' (' . $mount['type'] . ')'];
            $lines[] = $mount['ro'] ? ['ok', 'Только чтение'] : ['warn', 'Подключена с записью — лучше только чтение (ro): исходники записей не должны меняться.'];
        }
        if (!is_readable($path) || ($dh = @opendir($path)) === false) {
            $lines[] = ['fail', 'Нет прав на чтение папки для пользователя ' . self::processUser() . '.'];

            return self::result(false, 'Папка не читается пользователем ' . self::processUser() . '.', $lines);
        }
        closedir($dh);
        $lines[] = ['ok', 'Читается пользователем ' . self::processUser()];

        $scan = self::scan($s, $limit);
        $exts = implode(', ', $s->extensionList());
        if ($scan['total'] === 0) {
            $lines[] = ['warn', 'Файлов записей (' . $exts . ') не найдено' . ($scan['partial'] ? ' в просмотренной части' : '') . '.'];
        } else {
            $lines[] = ['ok', 'Файлов записей (' . $exts . '): ' . $scan['total'] . ($scan['partial'] ? '+ (просмотрена часть папки)' : '')];
            $noTime = count(array_filter($scan['files'], static fn ($f) => $f['recorded_at'] === null));
            if ($noTime > 0) {
                $lines[] = ['warn', 'У ' . $noTime . ' из ' . count($scan['files']) . ' последних время записи не найдено в имени — будет взято время файла.'];
            }
        }
        $fail = array_filter($lines, static fn ($l) => $l[0] === 'fail') !== [];
        $warn = array_filter($lines, static fn ($l) => $l[0] === 'warn') !== [];

        return self::result(!$fail, $fail ? 'Ошибка доступа.' : ($warn ? 'Доступ есть, есть замечания.' : 'Доступ есть.') . ' Файлов: ' . $scan['total'] . ($scan['partial'] ? '+' : ''), $lines, $scan['files'], $scan['total'], $scan['partial']);
    }

    /**
     * Файлы записей источника, новые сверху.
     *
     * @return array{files: list<array{path: string, size: int, mtime: int, recorded_at: ?int, writing: bool}>, total: int, partial: bool}
     */
    public static function scan(VideoSource $s, int $limit): array
    {
        $root = $s->mount_path;
        $exts = array_flip($s->extensionList());
        $minAge = max(0, (int) $s->min_age_minutes) * 60;
        $now = time();
        $deadline = microtime(true) + self::SCAN_SECONDS;
        $seen = 0;
        $partial = false;
        $found = [];
        $stack = [['', 0]];
        while ($stack !== []) {
            [$rel, $depth] = array_pop($stack);
            $dh = @opendir($root . ($rel === '' ? '' : '/' . $rel));
            if ($dh === false) {
                continue;
            }
            while (($name = readdir($dh)) !== false) {
                if ($name === '.' || $name === '..' || $name[0] === '.') {
                    continue;
                }
                if (++$seen > self::SCAN_LIMIT || microtime(true) > $deadline) {
                    $partial = true;
                    break 2;
                }
                $r = $rel === '' ? $name : $rel . '/' . $name;
                $full = $root . '/' . $r;
                if (is_link($full)) {
                    continue; // ссылки не идём: только сама общая папка
                }
                if (is_dir($full)) {
                    if ($depth + 1 < self::SCAN_DEPTH) {
                        $stack[] = [$r, $depth + 1];
                    }
                } elseif (isset($exts[strtolower(pathinfo($name, PATHINFO_EXTENSION))])) {
                    $st = @stat($full);
                    if ($st !== false) {
                        $found[] = ['path' => $r, 'size' => (int) $st['size'], 'mtime' => (int) $st['mtime'], 'recorded_at' => $s->recordedAt($r), 'writing' => $now - (int) $st['mtime'] < $minAge];
                    }
                }
            }
            if (is_resource($dh)) {
                closedir($dh);
            }
        }
        usort($found, static fn ($a, $b) => ($b['recorded_at'] ?? $b['mtime']) <=> ($a['recorded_at'] ?? $a['mtime']));

        return ['files' => array_slice($found, 0, $limit), 'total' => count($found), 'partial' => $partial];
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
                if ($best === null || strlen($point) >= strlen($best['point'])) {
                    $opts = explode(',', $a[5] . ',' . $b[2]);
                    $best = ['point' => $point, 'type' => $b[0], 'source' => stripcslashes($b[1]), 'ro' => in_array('ro', $opts, true)];
                }
            }
        }

        return $best;
    }

    private static function processUser(): string
    {
        if (function_exists('posix_geteuid') && function_exists('posix_getpwuid')) {
            $u = posix_getpwuid(posix_geteuid());
            if (is_array($u)) {
                return (string) $u['name'];
            }
        }

        return (string) get_current_user();
    }

    private static function result(bool $ok, string $message, array $lines, array $files = [], int $total = 0, bool $partial = false): array
    {
        return ['ok' => $ok, 'message' => $message, 'lines' => $lines, 'files' => $files, 'total' => $total, 'partial' => $partial];
    }
}
