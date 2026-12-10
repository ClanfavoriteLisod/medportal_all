<?php
// namespace common\components\video

declare(strict_types=1);

namespace common\components\video;

use common\components\netshare\NetShareCheck;
use common\models\VideoSource;
use Yii;

/**
 * Общая папка с записями (источник видео) на сервере клиники: подключена ли, читается ли, какие записи в ней есть.
 * Папку подключает модуль «Сетевые диски» (или она уже есть на сервере); здесь — только чтение каталогов.
 */
final class VideoShare
{
    /** Сколько каталогов и файлов просматривать за раз (общая папка может быть большой). */
    public const SCAN_LIMIT = 20000;
    /** Глубина вложенности: `RECORD/<месяц>/<запись>/<файл>`. */
    public const SCAN_DEPTH = 4;
    /** Ограничение по времени просмотра, секунд. */
    public const SCAN_SECONDS = 8.0;

    /** Сколько секунд помнить список файлов за период (повторное открытие окна, поиск, смена источника туда-обратно). */
    public const SCAN_CACHE = 60;

    /**
     * «Проверить доступ»: папка есть, подключена, читается; последние записи.
     *
     * @return array{ok: bool, message: string, lines: list<array{0: string, 1: string}>, files: list<array>, total: int, partial: bool}
     */
    public static function check(VideoSource $s, int $limit = 15): array
    {
        $lines = [];
        $path = $s->path();
        $disk = $s->netshare_id !== null ? $s->netshare : null;
        if ($s->netshare_id !== null && $disk === null) {
            return self::result(false, 'Сетевой диск источника удалён — выберите другой.', [['fail', 'Нет сетевого диска #' . $s->netshare_id]]);
        }
        if ($disk !== null && !$disk->enabled) {
            return self::result(false, 'Сетевой диск «' . $disk->title . '» выключен (Система → Сетевые диски).', [['fail', 'Диск выключен']]);
        }
        @scandir($path); // обращение подключает сетевой диск (automount)
        if (!is_dir($path)) {
            $why = $disk !== null
                ? ($s->subdir !== '' && is_dir($disk->mountPoint()) ? 'на диске «' . $disk->title . '» нет подпапки ' . $s->subdir : 'сетевой диск «' . $disk->title . '» не подключён — Система → Сетевые диски, «Проверить»')
                : 'папка ' . $path . ' не найдена на сервере';

            return self::result(false, 'Нет доступа: ' . $why . '.', [['fail', 'Нет папки ' . $path]]);
        }
        $mount = self::mountOf($path);
        if ($mount === null) {
            $lines[] = ['warn', 'Не удалось прочитать список подключений (/proc/self/mountinfo).'];
        } elseif ($disk !== null && $mount['point'] !== $disk->mountPoint()) {
            $lines[] = ['fail', 'Сетевой диск «' . $disk->title . '» не подключён (на месте — ' . $mount['point'] . ', ' . $mount['type'] . ').'];

            return self::result(false, 'Нет доступа: сетевой диск «' . $disk->title . '» не подключён — Система → Сетевые диски, «Проверить».', $lines);
        } elseif ($disk === null && $mount['point'] !== (realpath($path) ?: $path)) {
            $lines[] = ['ok', 'Папка на сервере (раздел ' . $mount['point'] . ', ' . $mount['type'] . ')'];
        } else {
            $lines[] = [in_array($mount['type'], ['cifs', 'smb3', 'nfs', 'nfs4'], true) ? 'ok' : 'warn', 'Подключена: ' . $mount['source'] . ' (' . $mount['type'] . ')'];
            $lines[] = $mount['ro'] ? ['ok', 'Только чтение'] : ['warn', 'Подключена с записью — для записей видео лучше только чтение: исходники не должны меняться.'];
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

    /** Файлы рядом с записями, которые точно не папки и не видео: их не проверяем (каждая проверка по сети — запрос к файловому серверу). */
    private const SKIP_EXT = ['xml', 'txt', 'jpg', 'jpeg', 'png', 'bmp', 'json', 'log', 'ini', 'db', 'nfo', 'srt', 'idx', 'md5', 'sha1'];

    /** Запас по дате записи из имени папки или файла, сек. (часовой пояс, запись через полночь). */
    private const DATE_MARGIN = 86400;

    /**
     * Файлы записей источника, новые сверху.
     *
     * С периодом (`$fromTs`/`$toTs`) не заходит в папки и не проверяет файлы, у которых дата записи в имени (SDI20261204_…, REC-SDI-…)
     * вне периода — по сети это главное время. Папки без даты в имени (фамилия, месяц) просматриваются всегда.
     * Каждый элемент проверяется одним lstat (папка, ссылка, размер и время — разом). Итог с периодом кэшируется на SCAN_CACHE секунд.
     *
     * @return array{files: list<array{path: string, size: int, mtime: int, recorded_at: ?int, writing: bool}>, total: int, partial: bool}
     */
    public static function scan(VideoSource $s, int $limit, ?int $fromTs = null, ?int $toTs = null, bool $fresh = false): array
    {
        $root = $s->path();
        if ($root === '') {
            return ['files' => [], 'total' => 0, 'partial' => false];
        }
        $cache = Yii::$app->has('cache') && ($fromTs !== null || $toTs !== null) ? Yii::$app->cache : null;
        $key = ['video-scan', $s->id, $root, $s->updated_at ?? 0, $fromTs, $toTs];
        $raw = !$fresh && $cache !== null ? $cache->get($key) : false;
        if (!is_array($raw)) {
            $raw = self::walk($s, $root, $fromTs, $toTs);
            $cache?->set($key, $raw, self::SCAN_CACHE);
        }
        $minAge = max(0, (int) $s->min_age_minutes) * 60;
        $now = time();
        $found = [];
        foreach ($raw['files'] as $f) {
            $f['writing'] = $now - $f['mtime'] < $minAge; // «ещё пишется» — на сейчас, не на время просмотра папки
            $found[] = $f;
        }

        return ['files' => array_slice($found, 0, $limit), 'total' => count($found), 'partial' => $raw['partial']];
    }

    private static function walk(VideoSource $s, string $root, ?int $fromTs, ?int $toTs): array
    {
        $exts = array_flip($s->extensionList());
        $skip = array_flip(self::SKIP_EXT);
        $lo = $fromTs !== null ? $fromTs - self::DATE_MARGIN : null;
        $hi = $toTs !== null ? $toTs + self::DATE_MARGIN : null;
        $outside = static fn (?int $t): bool => $t !== null && (($lo !== null && $t < $lo) || ($hi !== null && $t > $hi));
        $deadline = microtime(true) + self::SCAN_SECONDS;
        $seen = 0;
        $partial = false;
        $found = [];
        $stack = [['', 0]];
        while ($stack !== []) {
            [$rel, $depth] = array_pop($stack);
            $names = @scandir($root . ($rel === '' ? '' : '/' . $rel), SCANDIR_SORT_NONE);
            if ($names === false) {
                continue;
            }
            foreach ($names as $name) {
                if ($name === '.' || $name === '..' || $name[0] === '.') {
                    continue;
                }
                if (++$seen > self::SCAN_LIMIT || microtime(true) > $deadline) {
                    $partial = true;
                    break 2;
                }
                $r = $rel === '' ? $name : $rel . '/' . $name;
                $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
                if (isset($skip[$ext])) {
                    continue;
                }
                $isVideo = isset($exts[$ext]);
                // дата в имени вне периода: папку не открываем, файл не проверяем
                if ($outside($s->recordedAt($isVideo ? $r : $name))) {
                    continue;
                }
                $st = @lstat($root . '/' . $r);
                if ($st === false) {
                    continue;
                }
                $type = $st['mode'] & 0170000;
                if ($type === 0040000) {
                    if ($depth + 1 < self::SCAN_DEPTH) {
                        $stack[] = [$r, $depth + 1];
                    }
                } elseif ($type === 0100000 && $isVideo) { // ссылки (0120000) не берём: только сама общая папка
                    $recorded = $s->recordedAt($r);
                    if ($recorded === null && $outside((int) $st['mtime'])) {
                        continue;
                    }
                    $found[] = ['path' => $r, 'size' => (int) $st['size'], 'mtime' => (int) $st['mtime'], 'recorded_at' => $recorded];
                }
            }
        }
        usort($found, static fn ($a, $b) => ($b['recorded_at'] ?? $b['mtime']) <=> ($a['recorded_at'] ?? $a['mtime']));

        return ['files' => $found, 'partial' => $partial];
    }

    /** Подключение, в котором лежит путь (точка, тип ФС, источник, только чтение) — см. NetShareCheck::mountOf. */
    public static function mountOf(string $path, string $mountinfo = '/proc/self/mountinfo'): ?array
    {
        return NetShareCheck::mountOf($path, $mountinfo);
    }

    private static function processUser(): string
    {
        return NetShareCheck::processUser();
    }

    private static function result(bool $ok, string $message, array $lines, array $files = [], int $total = 0, bool $partial = false): array
    {
        return ['ok' => $ok, 'message' => $message, 'lines' => $lines, 'files' => $files, 'total' => $total, 'partial' => $partial];
    }
}
