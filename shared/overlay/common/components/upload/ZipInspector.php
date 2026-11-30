<?php

declare(strict_types=1);

namespace common\components\upload;

use common\components\i18n\Tr;

/**
 * Проверка присланного пациентом ZIP-архива с исследованием БЕЗ распаковки на диск (защита от zip-бомб).
 *
 *  - читается только оглавление архива (размеры «до» и «после» сжатия, имена, признаки шифрования, символьные ссылки);
 *  - из файлов читается только начало (заголовок DICOM, не более DicomHeader::MAX_BYTES) — объём чтения не зависит от «заявленных» размеров;
 *  - лимиты: число файлов, распакованный размер, коэффициент сжатия (по файлу и по архиву), глубина путей, длина имён;
 *  - архив с паролем: пароль указывает пациент; без пароля (или с неверным) архив отклоняется. Размеры и коэффициент сжатия берутся из оглавления и от пароля не зависят;
 *  - отклоняются: символьные ссылки, пути с «..», абсолютные пути и диски, имена с управляющими символами;
 *  - вложенные архивы не открываются (предупреждение), программы-просмотрщики и прочее пропускаются;
 *  - результат — отчёт: найденные исследования (UID, модальность, дата, описание, число снимков), пациенты в заголовках, ошибки и предупреждения.
 */
final class ZipInspector
{
    public const DEFAULTS = [
        'max_files' => 10000,
        'max_unpacked_bytes' => 12 * 1073741824,
        'max_ratio' => 50,            // распакованный/сжатый, для файлов крупнее ratio_min_bytes
        'ratio_min_bytes' => 1048576,
        'max_header_files' => 5000,   // сколько файлов открывать для чтения заголовка
        'max_name_length' => 255,
        'max_depth' => 12,
        'time_budget_sec' => 120.0,
    ];

    /** Расширения, которые заведомо не DICOM-снимки (просмотрщики, документы, картинки) — заголовок не читается. */
    public const SKIP_EXT = ['exe', 'dll', 'js', 'css', 'html', 'htm', 'ini', 'inf', 'txt', 'xml', 'json', 'jpg', 'jpeg', 'png', 'gif', 'bmp', 'pdf', 'ico', 'so', 'dylib', 'bat', 'sh', 'cfg', 'log', 'md', 'lnk', 'db', 'manifest', 'dat', 'mp4', 'avi'];
    private const NESTED_EXT = ['zip', '7z', 'rar', 'tar', 'gz', 'tgz', 'bz2', 'xz', 'iso'];

    /**
     * @param array<string,mixed> $limits переопределение DEFAULTS
     * @return array{ok:bool,errors:string[],warnings:string[],files:int,unpacked:int,compressed:int,dicom_files:int,checked_files:int,studies:array<string,array>,patients:array<string,array>}
     */
    public static function inspect(string $path, array $limits = [], ?string $password = null): array
    {
        $L = $limits + self::DEFAULTS;
        $r = ['ok' => false, 'encrypted' => 0, 'errors' => [], 'warnings' => [], 'files' => 0, 'unpacked' => 0, 'compressed' => 0, 'dicom_files' => 0, 'checked_files' => 0, 'studies' => [], 'patients' => []];
        if (!is_file($path) || !class_exists(\ZipArchive::class)) {
            $r['errors'][] = !class_exists(\ZipArchive::class) ? Tr::src('На сервере клиники нет расширения PHP zip.') : Tr::src('Файл не найден.');

            return $r;
        }
        $head = (string) @file_get_contents($path, false, null, 0, 4);
        if (!in_array($head, ["PK\x03\x04", "PK\x05\x06"], true)) {
            $r['errors'][] = Tr::src('Это не ZIP-архив (допускается только .zip).');

            return $r;
        }
        $zip = new \ZipArchive();
        $code = $zip->open($path, \ZipArchive::RDONLY);
        if ($code !== true) {
            $r['errors'][] = Tr::fmt('Архив повреждён или не открывается (код {code}).', ['code' => (int) $code]);

            return $r;
        }
        $n = $zip->numFiles;
        if ($n < 1) {
            $r['errors'][] = Tr::src('Архив пуст.');
            $zip->close();

            return $r;
        }
        if ($n > $L['max_files']) {
            $r['errors'][] = Tr::fmt('В архиве {n} файлов — больше допустимых {max}.', ['n' => $n, 'max' => $L['max_files']]);
            $zip->close();

            return $r;
        }

        if ($password !== null && $password !== '') {
            $zip->setPassword($password);
        }
        $candidates = [];
        $nested = 0;
        $encrypted = 0;
        $firstEncrypted = null;
        $badRatio = 0;
        for ($i = 0; $i < $n; $i++) {
            $st = $zip->statIndex($i);
            if ($st === false) {
                $r['errors'][] = Tr::fmt('Не удалось прочитать запись №{i} оглавления.', ['i' => $i]);
                continue;
            }
            $name = (string) $st['name'];
            if (str_ends_with($name, '/')) {
                continue; // каталог
            }
            $nameError = self::badName($name, $L);
            if ($nameError !== null) {
                $r['errors'][] = $nameError;
                continue;
            }
            if ($zip->getExternalAttributesIndex($i, $opsys, $attr) && $opsys === \ZipArchive::OPSYS_UNIX && (($attr >> 16) & 0170000) === 0120000) {
                $r['errors'][] = Tr::fmt('Символическая ссылка в архиве: «{name}».', ['name' => self::show($name)]);
                continue;
            }
            if (($st['encryption_method'] ?? 0) !== 0) {
                $encrypted++;
                $firstEncrypted ??= $i;
            }
            $size = (int) $st['size'];
            $comp = max(1, (int) $st['comp_size']);
            $r['files']++;
            $r['unpacked'] += $size;
            $r['compressed'] += $comp;
            if ($size >= $L['ratio_min_bytes'] && $size / $comp > $L['max_ratio']) {
                $badRatio++;
                $r['errors'][] = Tr::fmt('Подозрительное сжатие файла «{name}»: {a} → {b} (в {x} раз).', ['name' => self::show($name), 'a' => self::bytes($comp), 'b' => self::bytes($size), 'x' => (int) ($size / $comp)]);
            }
            if ($r['unpacked'] > $L['max_unpacked_bytes']) {
                $r['errors'][] = Tr::fmt('Распакованный размер архива больше допустимого {size}.', ['size' => self::bytes((int) $L['max_unpacked_bytes'])]);
                break;
            }
            $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            if (in_array($ext, self::NESTED_EXT, true)) {
                $nested++;
                continue;
            }
            if (in_array($ext, self::SKIP_EXT, true) || $size < 132) {
                continue;
            }
            $candidates[] = [$i, $name, $size];
        }
        if ($r['unpacked'] > 0 && $r['compressed'] > 0 && $r['unpacked'] / $r['compressed'] > $L['max_ratio'] && $r['unpacked'] >= 16 * $L['ratio_min_bytes']) {
            $r['errors'][] = Tr::fmt('Подозрительное сжатие архива в целом: {a} → {b}.', ['a' => self::bytes($r['compressed']), 'b' => self::bytes($r['unpacked'])]);
        }
        $r['encrypted'] = $encrypted;
        if ($encrypted > 0) {
            if ($password === null || $password === '') {
                $r['errors'][] = Tr::fmt('В архиве {n} файлов защищено паролем, а пароль не указан.', ['n' => $encrypted]);
            } elseif (self::readHead($zip, (int) $firstEncrypted, 16) === null) {
                $r['errors'][] = Tr::src('Неверный пароль архива (или файлы в архиве повреждены).');
            } else {
                $r['warnings'][] = Tr::src('Архив защищён паролем (пароль ввёл пациент; он показан мед.администратору в списке).');
            }
        }
        if ($nested > 0) {
            $r['warnings'][] = Tr::fmt('Вложенных архивов: {n} — они не проверяются и не открываются.', ['n' => $nested]);
        }
        if ($r['errors'] !== []) {
            $zip->close();

            return $r;
        }

        $r = self::scan($r, $candidates, static fn (int $i, string $name, int $size): ?string => self::readHead($zip, $i, (int) min($size, DicomHeader::MAX_BYTES)), $L, $encrypted);
        $zip->close();

        return $r;
    }

    /**
     * Общая часть проверки архива любого формата: разбор заголовков DICOM у выбранных файлов и итоговые выводы.
     *
     * @param array<string,mixed> $r отчёт, заполненный по оглавлению (files, unpacked, studies, errors…)
     * @param array<int,array{0:int,1:string,2:int}> $candidates [номер файла, имя, размер] в порядке следования в архиве
     * @param callable(int,string,int):?string $read начало файла (до DicomHeader::MAX_BYTES) или null, если файл не читается; вызывается по возрастанию номера
     * @param array<string,mixed> $L лимиты
     * @return array<string,mixed>
     */
    public static function scan(array $r, array $candidates, callable $read, array $L, int $encrypted = 0): array
    {
        // заголовки DICOM: все файлы, а если их слишком много — равномерная выборка
        $total = count($candidates);
        if ($total > $L['max_header_files']) {
            $step = $total / $L['max_header_files'];
            $pick = [];
            for ($k = 0; $k < $L['max_header_files']; $k++) {
                $pick[] = $candidates[(int) floor($k * $step)];
            }
            $candidates = $pick;
            $r['warnings'][] = Tr::fmt('Заголовки прочитаны выборочно: {max} из {total} файлов.', ['max' => $L['max_header_files'], 'total' => $total]);
        }
        $start = microtime(true);
        $nonDicom = 0;
        $unparsed = 0;
        $unreadable = 0;
        foreach ($candidates as [$i, $name, $size]) {
            if (microtime(true) - $start > $L['time_budget_sec']) {
                $r['warnings'][] = Tr::src('Проверка заголовков остановлена по времени: прочитана часть файлов.');
                break;
            }
            $r['checked_files']++;
            $bytes = $read($i, $name, $size);
            if ($bytes === null) {
                if (++$unreadable > 5) {
                    $r['errors'][] = Tr::src('Остальные файлы архива тоже не читаются: проверка остановлена.');
                    break; // архив нечитаем целиком: сотни одинаковых ошибок не нужны
                }
                $r['errors'][] = $encrypted > 0 ? Tr::fmt('Файл «{name}» не читается из архива (повреждён или неверный пароль).', ['name' => self::show($name)]) : Tr::fmt('Файл «{name}» не читается из архива (повреждён).', ['name' => self::show($name)]);
                continue;
            }
            $h = DicomHeader::parse($bytes);
            if (!$h['ok'] && (($h['tags'][DicomHeader::T_STUDY_UID] ?? '') === '')) {
                if (str_contains((string) $h['reason'], 'не разбирается')) {
                    $unparsed++; // настоящий DICOM, но заголовок прочитать нельзя (Big Endian, Deflated): UID неизвестен, дубли по нему не искать
                } else {
                    $nonDicom++;
                }
                continue;
            }
            $t = $h['tags'];
            $uid = (string) $t[DicomHeader::T_STUDY_UID];
            if (!DicomHeader::validUid($uid)) {
                $r['warnings'][] = Tr::fmt('Некорректный StudyInstanceUID у «{name}».', ['name' => self::show($name)]);
                continue;
            }
            $r['dicom_files']++;
            $s = &$r['studies'][$uid];
            $s ??= ['uid' => $uid, 'modality' => [], 'date' => null, 'description' => null, 'instances' => 0, 'series' => [], 'patient_key' => null];
            $s['instances']++;
            if (!empty($t[DicomHeader::T_MODALITY])) {
                $s['modality'][$t[DicomHeader::T_MODALITY]] = true;
            }
            $s['date'] ??= ($t[DicomHeader::T_STUDY_DATE] ?? '') !== '' ? self::date($t[DicomHeader::T_STUDY_DATE]) : null;
            $s['description'] ??= ($t[DicomHeader::T_STUDY_DESC] ?? '') !== '' ? mb_substr($t[DicomHeader::T_STUDY_DESC], 0, 200) : null;
            if (!empty($t[DicomHeader::T_SERIES_UID])) {
                $s['series'][$t[DicomHeader::T_SERIES_UID]] = true;
            }
            $pk = ($t[DicomHeader::T_PATIENT_ID] ?? '') . '|' . ($t[DicomHeader::T_PATIENT_NAME] ?? '') . '|' . ($t[DicomHeader::T_PATIENT_DOB] ?? '');
            $s['patient_key'] ??= $pk;
            unset($s);
            $r['patients'][$pk] ??= ['id' => (string) ($t[DicomHeader::T_PATIENT_ID] ?? ''), 'name' => (string) ($t[DicomHeader::T_PATIENT_NAME] ?? ''), 'dob' => self::date((string) ($t[DicomHeader::T_PATIENT_DOB] ?? '')), 'files' => 0];
            $r['patients'][$pk]['files']++;
        }
        foreach ($r['studies'] as $uid => &$s) {
            $s['modality'] = array_keys($s['modality']);
            $s['series'] = count($s['series']);
        }
        unset($s);
        if ($unparsed > 0) {
            $r['warnings'][] = Tr::fmt('DICOM-файлов с редким форматом, заголовок которых не прочитан: {n} (дубли по ним не проверены).', ['n' => $unparsed]);
        }
        if ($r['dicom_files'] === 0 && $unparsed === 0) {
            $r['errors'][] = Tr::src('В архиве не найдено ни одного DICOM-файла со снимками (допускаются только исследования DICOM).');
        } elseif ($nonDicom > 0) {
            $r['warnings'][] = Tr::fmt('Файлов, не похожих на DICOM (просмотрщики и прочее), пропущено: {n}.', ['n' => $nonDicom]);
        }
        if (count($r['patients']) > 1) {
            $r['warnings'][] = Tr::fmt('В архиве снимки с разными данными пациента ({n}): проверьте, что все они относятся к одному человеку.', ['n' => count($r['patients'])]);
        }
        $r['ok'] = $r['errors'] === [];

        return $r;
    }

    /** Имя записи: пути «наружу», диски, управляющие символы, слишком длинные/глубокие. */
    public static function badName(string $name, array $L = self::DEFAULTS): ?string
    {
        $show = self::show($name);
        if ($name === '' || strlen($name) > $L['max_name_length']) {
            return Tr::fmt('Слишком длинное или пустое имя файла в архиве: «{name}».', ['name' => $show]);
        }
        if (preg_match('/[\x00-\x1F\x7F]/', $name) === 1) {
            return Tr::fmt('Недопустимые символы в имени файла: «{name}».', ['name' => $show]);
        }
        $n = str_replace('\\', '/', $name);
        if ($n[0] === '/' || preg_match('#^[A-Za-z]:#', $n) === 1) {
            return Tr::fmt('Абсолютный путь в архиве: «{name}».', ['name' => $show]);
        }
        $parts = explode('/', $n);
        if (in_array('..', $parts, true)) {
            return Tr::fmt('Путь с «..» в архиве: «{name}».', ['name' => $show]);
        }
        if (count($parts) > $L['max_depth']) {
            return Tr::fmt('Слишком глубокая вложенность каталогов: «{name}».', ['name' => $show]);
        }

        return null;
    }

    private static function readHead(\ZipArchive $zip, int $index, int $max): ?string
    {
        $fp = @$zip->getStreamIndex($index);
        if ($fp === false) {
            return null;
        }
        $data = '';
        while (strlen($data) < $max && !feof($fp)) {
            $chunk = @fread($fp, min(65536, $max - strlen($data)));
            if ($chunk === false) {
                fclose($fp);

                return null; // неверный пароль или повреждённые данные
            }
            if ($chunk === '') {
                break;
            }
            $data .= $chunk;
        }
        fclose($fp);

        return $data;
    }

    private static function date(string $d): ?string
    {
        return preg_match('/^(\d{4})(\d{2})(\d{2})$/', $d, $m) === 1 ? "$m[1]-$m[2]-$m[3]" : null;
    }

    private static function show(string $name): string
    {
        return mb_strimwidth(preg_replace('/[\x00-\x1F\x7F]/', '?', $name), 0, 80, '…');
    }

    public static function bytes(int $b): string
    {
        return $b >= 1073741824 ? round($b / 1073741824, 1) . ' ГБ' : ($b >= 1048576 ? round($b / 1048576, 1) . ' МБ' : max(1, (int) round($b / 1024)) . ' КБ');
    }
}
