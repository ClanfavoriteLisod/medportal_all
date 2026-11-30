<?php

declare(strict_types=1);

namespace common\components\upload;

use common\components\i18n\Tr;

/**
 * Проверка присланного пациентом архива с исследованием: ZIP, 7z, RAR, TAR, TAR.GZ / TGZ, TAR.BZ2, TAR.XZ.
 *
 * Формат определяется по началу файла, а не по расширению. ZIP проверяет ZipInspector (расширение PHP zip),
 * остальные форматы — 7-Zip (7zz / 7z / 7za; для RAR5 нужен 7-Zip 21 и новее). Как и для ZIP, архив НЕ распаковывается на диск:
 *
 *  - оглавление читается командой `7z l -slt` (имена, размеры, признаки шифрования и ссылок);
 *  - лимиты те же: число файлов, распакованный размер, коэффициент сжатия, имена и пути (ZipInspector::badName), ссылки отклоняются;
 *    у «плотных» (solid) архивов 7z/RAR и у TAR.GZ размер сжатия отдельного файла неизвестен, поэтому коэффициент считается по архиву в целом;
 *  - заголовки DICOM читаются одним потоком `7z e -so` (в порядке следования файлов в архиве): из каждого выбранного файла берётся только начало,
 *    остальное пропускается; поток обрывается после последнего нужного файла, а по времени — принудительно;
 *  - пароль подаётся 7-Zip аргументом, оболочка не используется; архивы с шифрованием имён файлов (7z -mhe, rar -hp) без пароля отклоняются так же, как ZIP.
 *
 * Результат — тот же отчёт, что у ZipInspector.
 */
final class ArchiveInspector
{
    /** Время на чтение потока одного архива, сек. (распаковка плотного архива на десятки ГБ идёт долго). */
    private const STREAM_BUDGET_SEC = 900.0;
    private const MAX_LIST_BYTES = 67108864;

    /** Расширения, которые принимает портал (все, кроме zip, проверяются 7-Zip). */
    public const EXTENSIONS = ['zip', '7z', 'rar', 'tar', 'gz', 'tgz', 'bz2', 'tbz2', 'xz', 'txz'];

    /** Вид архива по началу файла: zip, 7z, rar, tar, gz, bz2, xz, iso, other (подписи нет — пробует 7-Zip); null — файл пуст. */
    public static function format(string $path): ?string
    {
        $fp = @fopen($path, 'rb');
        if ($fp === false) {
            return null;
        }
        $head = (string) fread($fp, 6);
        $tar = '';
        if (@fseek($fp, 257) === 0) {
            $tar = (string) fread($fp, 5);
        }
        fclose($fp);
        if (str_starts_with($head, "PK\x03\x04") || str_starts_with($head, "PK\x05\x06")) {
            return 'zip';
        }
        if (str_starts_with($head, "7z\xBC\xAF\x27\x1C")) {
            return '7z';
        }
        if (str_starts_with($head, "Rar!\x1A\x07")) {
            return 'rar';
        }
        if (str_starts_with($head, "\x1F\x8B")) {
            return 'gz';
        }
        if (str_starts_with($head, 'BZh')) {
            return 'bz2';
        }
        if (str_starts_with($head, "\xFD7zXZ\x00")) {
            return 'xz';
        }
        if ($tar === 'ustar') {
            return 'tar';
        }
        foreach ([32769, 34817, 36865] as $off) { // образ диска ISO 9660 («CD001» в дескрипторе тома)
            if (self::at($path, $off, 5) === 'CD001') {
                return 'iso';
            }
        }

        return is_file($path) && filesize($path) > 0 ? 'other' : null; // формат без известной подписи (UDF, образы, архивы без расширения): пробует 7-Zip
    }

    private static function at(string $path, int $offset, int $len): string
    {
        $fp = @fopen($path, 'rb');
        if ($fp === false) {
            return '';
        }
        $d = @fseek($fp, $offset) === 0 ? (string) fread($fp, $len) : '';
        fclose($fp);

        return $d;
    }

    /**
     * @param array<string,mixed> $limits переопределение ZipInspector::DEFAULTS
     * @param string|null $bin путь к 7-Zip (нужен для всех форматов, кроме zip)
     * @return array<string,mixed> отчёт ZipInspector::inspect()
     */
    public static function inspect(string $path, array $limits = [], ?string $password = null, ?string $bin = null): array
    {
        $fmt = is_file($path) ? self::format($path) : null;
        if ($fmt === 'zip') {
            return ZipInspector::inspect($path, $limits, $password);
        }
        $L = $limits + ZipInspector::DEFAULTS;
        $r = ['ok' => false, 'encrypted' => 0, 'errors' => [], 'warnings' => [], 'files' => 0, 'unpacked' => 0, 'compressed' => 0, 'dicom_files' => 0, 'checked_files' => 0, 'studies' => [], 'patients' => []];
        if (!is_file($path)) {
            $r['errors'][] = Tr::src('Файл не найден.');

            return $r;
        }
        if ($fmt === null) {
            $r['errors'][] = Tr::src('Файл пустой или не является архивом (допускаются ZIP, RAR, 7z, TAR, TAR.GZ, ISO).');

            return $r;
        }
        if ($bin === null || $bin === '') {
            // не вина пациента: проверка повторится, когда 7-Zip появится (UploadIntake повторяет сбои, потом переводит в «ошибку»)
            throw new \RuntimeException('Для проверки архива ' . $fmt . ' не найден 7-Zip (7zz, 7z или 7za): установите пакет 7zip (apt install 7zip) или укажите путь в настройке archive.7z_path.');
        }
        $pw = $password !== null && $password !== '' ? $password : null;
        // gz / bz2 / xz: внутри один tar — читается вторым звеном конвейера
        $outer = in_array($fmt, ['gz', 'bz2', 'xz'], true);
        $stages = static fn (array $last): array => $outer
            ? [[$bin, 'e', '-so', '-bd', '-y', '--', $path], $last]
            : [array_merge([$bin], $last, [$path])];

        // 1. оглавление
        if ($outer) {
            $first = self::run([[$bin, 'l', '-slt', '-ba', '-bd', '--', $path]]);
            $names = self::parse($first['out']);
            if ($first['code'] !== 0 || count($names) !== 1 || (isset($names[0]['Path']) && !preg_match('/\.tar$/i', (string) $names[0]['Path']))) {
                $r['errors'][] = $first['code'] === 0 ? Tr::src('Это не архив с папкой исследования: внутри должен быть один TAR.') : Tr::fmt('Архив повреждён или не открывается (код {code}).', ['code' => $first['code']]);

                return $r;
            }
            $list = self::run([[$bin, 'e', '-so', '-bd', '-y', '--', $path], [$bin, 'l', '-slt', '-ba', '-bd', '-ttar', '-si']]);
        } else {
            $list = self::run([[$bin, 'l', '-slt', '-ba', '-bd', '-p' . ($pw ?? "\x01nopassword"), '--', $path]]);
        }
        if ($list['code'] !== 0) {
            if (preg_match('/password|encrypted|Break signaled/i', $list['out'] . $list['err']) === 1) {
                $r['errors'][] = $pw === null ? Tr::src('В архиве файлы защищены паролем, а пароль не указан.') : Tr::src('Неверный пароль архива (или файлы в архиве повреждены).');
            } else {
                $r['errors'][] = Tr::fmt('Архив повреждён или не открывается (код {code}).', ['code' => $list['code']]);
            }

            return $r;
        }

        // 2. записи: лимиты, имена, ссылки, шифрование
        $entries = [];
        $nested = 0;
        $encrypted = 0;
        $firstEncrypted = null;
        $candidates = [];
        $offset = 0;
        $k = 0;
        foreach (self::parse($list['out']) as $e) {
            if (!isset($e['Path'])) {
                continue;
            }
            $name = mb_scrub((string) $e['Path'], 'UTF-8');
            $attr = (string) ($e['Attributes'] ?? '') . ' ' . (string) ($e['Mode'] ?? '');
            if (($e['Folder'] ?? '') === '+' || preg_match('/^\s*D/', (string) ($e['Attributes'] ?? '')) === 1 || preg_match('/(^|\s)d[rwxsStT-]{9}/', $attr) === 1) {
                continue; // каталог
            }
            $nameError = ZipInspector::badName(str_starts_with($name, './') ? substr($name, 2) : $name, $L);
            if ($nameError !== null) {
                $r['errors'][] = $nameError;
                $k++;
                continue;
            }
            if (($e['Symbolic Link'] ?? '') !== '' || ($e['Hard Link'] ?? '') !== '' || preg_match('/(^|\s)l[rwxsStT-]{9}/', $attr) === 1) {
                $r['errors'][] = Tr::fmt('Символическая ссылка в архиве: «{name}».', ['name' => self::show($name)]);
                $k++;
                continue;
            }
            $size = (int) ($e['Size'] ?? 0);
            if (($e['Encrypted'] ?? '') === '+') {
                $encrypted++;
                $firstEncrypted ??= $name;
            }
            $r['files']++;
            $r['unpacked'] += $size;
            if ($r['files'] > $L['max_files']) {
                $r['errors'][] = Tr::fmt('В архиве {n} файлов — больше допустимых {max}.', ['n' => $r['files'], 'max' => $L['max_files']]);
                break;
            }
            if ($r['unpacked'] > $L['max_unpacked_bytes']) {
                $r['errors'][] = Tr::fmt('Распакованный размер архива больше допустимого {size}.', ['size' => ZipInspector::bytes((int) $L['max_unpacked_bytes'])]);
                break;
            }
            $entries[$k] = [$name, $size, $offset];
            $offset += $size;
            $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            if (in_array($ext, ['zip', '7z', 'rar', 'tar', 'gz', 'tgz', 'bz2', 'xz', 'iso'], true)) {
                $nested++;
            } elseif ($size >= 132 && !in_array($ext, ZipInspector::SKIP_EXT, true)) {
                $candidates[] = [$k, $name, $size];
            }
            $k++;
        }
        if ($r['files'] === 0 && $r['errors'] === []) {
            $r['errors'][] = Tr::src('Архив пуст.');
        }
        $r['compressed'] = (int) filesize($path);
        if ($r['errors'] === [] && $r['unpacked'] >= 16 * $L['ratio_min_bytes'] && $r['unpacked'] / max(1, $r['compressed']) > $L['max_ratio']) {
            $r['errors'][] = Tr::fmt('Подозрительное сжатие архива в целом: {a} → {b}.', ['a' => ZipInspector::bytes($r['compressed']), 'b' => ZipInspector::bytes($r['unpacked'])]);
        }
        $r['encrypted'] = $encrypted;
        if ($r['errors'] === [] && $encrypted > 0) {
            if ($pw === null) {
                $r['errors'][] = Tr::fmt('В архиве {n} файлов защищено паролем, а пароль не указан.', ['n' => $encrypted]);
            } else {
                $t = self::run([[$bin, 't', '-bd', '-y', '-spd', '-p' . $pw, '--', $path, (string) $firstEncrypted]]);
                if ($t['code'] !== 0) {
                    $r['errors'][] = Tr::src('Неверный пароль архива (или файлы в архиве повреждены).');
                } else {
                    $r['warnings'][] = Tr::src('Архив защищён паролем (пароль ввёл пациент; он показан мед.администратору в списке).');
                }
            }
        }
        if ($nested > 0) {
            $r['warnings'][] = Tr::fmt('Вложенных архивов: {n} — они не проверяются и не открываются.', ['n' => $nested]);
        }
        if ($r['errors'] !== []) {
            return $r;
        }

        // 3. заголовки DICOM: выборка равномерная, чтение — одним потоком по порядку
        $total = count($candidates);
        if ($total > $L['max_header_files']) {
            $step = $total / $L['max_header_files'];
            $pick = [];
            for ($i = 0; $i < $L['max_header_files']; $i++) {
                $pick[] = $candidates[(int) floor($i * $step)];
            }
            $candidates = $pick;
            $r['warnings'][] = Tr::fmt('Заголовки прочитаны выборочно: {max} из {total} файлов.', ['max' => $L['max_header_files'], 'total' => $total]);
        }
        $L['time_budget_sec'] = max((float) $L['time_budget_sec'], self::STREAM_BUDGET_SEC);
        $last = $outer ? [$bin, 'e', '-so', '-bd', '-y', '-ttar', '-si'] : [$bin, 'e', '-so', '-bd', '-y', '-p' . ($pw ?? "\x01nopassword"), '--', $path];
        $stream = $candidates === [] ? null : self::open($outer ? [[$bin, 'e', '-so', '-bd', '-y', '--', $path], $last] : [$last]);
        $pos = 0;
        $deadline = microtime(true) + self::STREAM_BUDGET_SEC;
        try {
            $reader = static function (int $i, string $name, int $size) use (&$stream, &$pos, $entries, $deadline): ?string {
                if ($stream === null || !isset($entries[$i])) {
                    return null;
                }
                // не прочиталось: если 7-Zip сам сказал, что не умеет этот способ сжатия, это вина сервера клиники, а не файла пациента
                $unreadable = static function () use ($stream): ?string {
                    $err = (string) @file_get_contents($stream['errFile']);
                    if (stripos($err, 'Unsupported Method') !== false) {
                        throw new \RuntimeException('7-Zip на сервере клиники не умеет распаковывать этот архив (Unsupported Method). В пакете 7zip из Debian нет кода распаковки RAR: установите 7-Zip с 7-zip.org (файл 7zz) и укажите его в настройке archive.7z_path.');
                    }

                    return null;
                };
                $need = $entries[$i][2] - $pos; // сколько пропустить до начала файла
                while ($need > 0) {
                    if (microtime(true) > $deadline) {
                        throw new \RuntimeException('Проверка архива заняла слишком много времени.');
                    }
                    $chunk = fread($stream['out'], (int) min(1048576, $need));
                    if ($chunk === false || $chunk === '') {
                        return $unreadable();
                    }
                    $need -= strlen($chunk);
                    $pos += strlen($chunk);
                }
                $want = (int) min($size, DicomHeader::MAX_BYTES);
                $data = '';
                while (strlen($data) < $want) {
                    $chunk = fread($stream['out'], min(65536, $want - strlen($data)));
                    if ($chunk === false || $chunk === '') {
                        return $unreadable();
                    }
                    $data .= $chunk;
                }
                $pos += $want;

                return $data;
            };
            $r = ZipInspector::scan($r, $candidates, $reader, $L, $encrypted);
        } finally {
            if ($stream !== null) {
                self::close($stream);
            }
        }

        return $r;
    }

    /** Разбор вывода `7z l -slt -ba`: блоки «Ключ = значение», разделённые пустой строкой. @return array<int,array<string,string>> */
    public static function parse(string $out): array
    {
        $rows = [];
        foreach (preg_split('/\R\R+/', trim($out)) ?: [] as $block) {
            $row = [];
            foreach (preg_split('/\R/', $block) ?: [] as $line) {
                $p = strpos($line, ' = ');
                if ($p !== false) {
                    $row[substr($line, 0, $p)] = substr($line, $p + 3);
                } elseif (str_ends_with($line, ' =')) {
                    $row[substr($line, 0, -2)] = '';
                }
            }
            if ($row !== []) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    private static function show(string $name): string
    {
        return mb_strimwidth((string) preg_replace('/[\x00-\x1F\x7F]/', '?', mb_scrub($name, 'UTF-8')), 0, 80, '…');
    }

    /**
     * Короткая команда с чтением всего вывода (оглавление). Звенья соединены конвейером. Оболочка не используется.
     *
     * @param array<int,string[]> $stages
     * @return array{code:int,out:string,err:string}
     */
    private static function run(array $stages): array
    {
        $h = self::open($stages);
        $out = '';
        $deadline = microtime(true) + self::STREAM_BUDGET_SEC;
        stream_set_timeout($h['out'], 5);
        while (!feof($h['out']) && strlen($out) < self::MAX_LIST_BYTES) {
            $c = fread($h['out'], 65536);
            if ($c === false) {
                break;
            }
            if ($c === '' && microtime(true) > $deadline) {
                self::close($h);
                throw new \RuntimeException('Проверка архива заняла слишком много времени.');
            }
            $out .= $c;
        }
        $code = self::close($h, true);
        $err = (string) @file_get_contents($h['errFile']);
        @unlink($h['errFile']);

        return ['code' => $code, 'out' => $out, 'err' => $err];
    }

    /**
     * @param array<int,string[]> $stages
     * @return array{procs:array,out:resource,errFile:string}
     */
    private static function open(array $stages): array
    {
        $errFile = tempnam(\common\components\storage\WorkDir::tmp(), 'arch-err-');
        $procs = [];
        $in = ['file', '/dev/null', 'r'];
        $out = null;
        foreach ($stages as $argv) {
            $pipes = [];
            // имена файлов 7-Zip отдаёт в кодировке окружения: воркер часто запущен с локалью POSIX — просим UTF-8
            $p = proc_open($argv, [0 => $in, 1 => ['pipe', 'w'], 2 => ['file', $errFile, 'a']], $pipes, null, ['LC_ALL' => 'C.UTF-8', 'LANG' => 'C.UTF-8', 'PATH' => (string) getenv('PATH')]);
            if (!is_resource($p)) {
                throw new \RuntimeException('Не удалось запустить 7-Zip.');
            }
            $procs[] = $p;
            if (is_resource($in)) {
                fclose($in); // у потока остаётся один читатель — следующее звено (иначе при его выходе предыдущее зависнет на записи)
            }
            $in = $pipes[1]; // вывод звена — вход следующего
            $out = $pipes[1];
        }

        return ['procs' => $procs, 'out' => $out, 'errFile' => $errFile];
    }

    /** Закрыть конвейер; $wait — дождаться конца (код последнего звена), иначе оборвать. */
    private static function close(array $h, bool $wait = false): int
    {
        $code = -1;
        fclose($h['out']);
        foreach (array_reverse($h['procs']) as $i => $p) {
            if (!$wait) {
                @proc_terminate($p, 9);
            }
            $c = proc_close($p);
            if ($i === 0) {
                $code = $c;
            }
        }
        if (!$wait) {
            @unlink($h['errFile']);
        }

        return $code;
    }
}
