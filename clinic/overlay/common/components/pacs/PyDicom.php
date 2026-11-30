<?php

declare(strict_types=1);

namespace common\components\pacs;

/**
 * Набор DICOM-утилит на Python (движок сервера PACS python | dicomweb, пакет third-party/python/dicomtools): скачивание исследования из PACS по C-MOVE на собственный приёмник (cmove) или по DICOMweb (wado)
 * со сжатием JPEG 2000 без потерь «на лету». Здесь только сборка команды и разбор вывода (по строке JSON); запуск — PacsDownloadService.
 * В PACS утилита ничего не пишет.
 */
final class PyDicom
{
    /**
     * Какой python запускать: заданный в настройке pacs.python_path; пусто — изолированное окружение проекта runtime/dicomtools-env (свой интерпретатор
     * и библиотеки точных версий из third-party/python/requirements.lock; ставит scripts/setup-dicomtools.sh), затем runtime/dicomtools-venv (прежний вариант),
     * и только если их нет — python3 из PATH (версии библиотек тогда не гарантируются: проверьте `python -m dicomtools selfcheck`).
     */
    public static function python(string $configured, string $projectRoot): string
    {
        $configured = trim($configured);
        if ($configured !== '') {
            return $configured[0] === '/' ? $configured : rtrim($projectRoot, '/') . '/' . $configured;
        }
        $root = rtrim($projectRoot, '/');
        foreach (['/runtime/dicomtools-env/python/bin/python', '/runtime/dicomtools-venv/bin/python'] as $rel) {
            if (is_file($root . $rel)) {
                return $root . $rel;
            }
        }

        return 'python3';
    }

    /**
     * @param array<string,string> $keys результат DicomQuery::keys()
     * @param string[] $cuids результат DicomQuery::cuids()
     * @param int $idleSec завершить приём, если новых файлов нет столько секунд (0 — не завершать)
     * @return string[] argv
     */
    public static function command(string $python, string $host, int $port, string $pacsAet, string $localAet, int $localPort, string $destDir, array $keys, array $cuids, int $expected, bool $compress, bool $verify, int $workers, int $timeoutSec, int $idleSec = 0): array
    {
        foreach ([$python, $host, $pacsAet, $localAet, $destDir] as $s) {
            if ($s === '' || preg_match('/[\x00-\x1F]/', $s) === 1) {
                throw new \InvalidArgumentException('Некорректный параметр команды скачивания.');
            }
        }
        if (!DicomQuery::validAet($pacsAet) || !DicomQuery::validAet($localAet)) {
            throw new \InvalidArgumentException('AE Title: до 16 символов, латиница, цифры, «_», «.», «-».');
        }
        if (!isset($keys['StudyInstanceUID']) || !DicomQuery::validUid($keys['StudyInstanceUID'])) {
            throw new \InvalidArgumentException('Нет корректного StudyInstanceUID для запроса.');
        }

        return [
            $python, '-m', 'dicomtools.fetch',
            '--host', $host, '--port', (string) $port, '--aet', $pacsAet,
            '--local-aet', $localAet, '--local-port', (string) $localPort,
            '--dest', $destDir,
            '--keys', json_encode($keys, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            '--cuids', implode(',', $cuids),
            '--expected', (string) max(0, $expected),
            '--compress', $compress ? 'j2k' : 'none',
            '--verify', $verify ? '1' : '0',
            '--workers', (string) max(0, $workers),
            '--timeout', (string) max(60, $timeoutSec),
            '--idle', (string) max(0, $idleSec), // 0 — выключено: приём завершается, если новые файлы не приходят столько секунд
            '--lang', 'ru', '--format', 'json', // сообщения утилиты по-русски (по умолчанию у неё украинский); вывод — строки JSON
        ];
    }

    /**
     * Сжатие папки с DICOM (dicomtools compress): JPEG 2000 без потерь с проверками, вывод — строки JSON (progress, result).
     *
     * @return string[] argv
     */
    public static function commandCompress(string $python, string $srcDir, string $codec, bool $verify, int $workers, int $timeoutSec): array
    {
        if (!in_array($codec, ['j2k', 'jpegls', 'rle'], true)) {
            throw new \InvalidArgumentException('Python-утилита не кодирует этот формат: ' . $codec);
        }
        foreach ([$python, $srcDir] as $x) {
            if ($x === '' || preg_match('/[\x00-\x1F]/', $x) === 1) {
                throw new \InvalidArgumentException('Некорректный параметр команды сжатия.');
            }
        }

        return [
            $python, '-m', 'dicomtools', 'compress',
            '--src', $srcDir,
            '--codec', $codec,
            '--workers', (string) max(0, $workers),
            '--verify', $verify ? '1' : '0',
            '--timeout', (string) max(60, $timeoutSec),
            '--lang', 'ru', '--format', 'json',
        ];
    }

    /**
     * DICOMDIR средствами Python (dicomtools dicomdir). Файлы остаются на месте, ссылки относительные.
     *
     * @return string[] argv
     */
    public static function commandDicomdir(string $python, string $srcDir, string $outFile): array
    {
        foreach ([$python, $srcDir, $outFile] as $x) {
            if ($x === '' || preg_match('/[\x00-\x1F]/', $x) === 1) {
                throw new \InvalidArgumentException('Некорректный параметр команды DICOMDIR.');
            }
        }

        return [$python, '-m', 'dicomtools', 'dicomdir', '--src', $srcDir, '--out', $outFile, '--file-set-id', 'STUDY', '--lang', 'ru', '--format', 'json'];
    }

    /**
     * Кадры для браузерного просмотрщика в архиве (dicomtools frames --offline): <outDir>/viewer/sNN/NNNN.jpg и <outDir>/viewer/data.js.
     * $perSeries и $total: 0 — без ограничения («все»).
     *
     * @return string[] argv
     */
    public static function commandFrames(string $python, string $srcDir, string $outDir, int $perSeries, int $total, int $maxPx, int $quality, int $workers, int $timeoutSec): array
    {
        foreach ([$python, $srcDir, $outDir] as $x) {
            if ($x === '' || preg_match('/[\x00-\x1F]/', $x) === 1) {
                throw new \InvalidArgumentException('Некорректный параметр команды подготовки кадров.');
            }
        }

        return [
            $python, '-m', 'dicomtools', 'frames', '--offline',
            '--src', $srcDir,
            '--out', $outDir,
            '--max-per-series', (string) max(0, $perSeries),
            '--max-total', (string) max(0, $total),
            '--max-px', (string) max(64, $maxPx),
            '--quality', (string) min(95, max(1, $quality)),
            '--workers', (string) max(0, $workers),
            '--timeout', (string) max(60, $timeoutSec),
            '--lang', 'ru', '--format', 'json',
        ];
    }

    /**
     * Скачивание через DICOMweb (dicomtools wado). Учётные данные сюда не попадают — только в окружение процесса (webEnv), чтобы не светиться в списке процессов и журнале.
     *
     * @return string[] argv
     */
    public static function commandWeb(string $python, string $url, string $studyUid, string $destDir, string $mode, string $cafile, int $expected, bool $compress, bool $verify, int $workers, int $timeoutSec): array
    {
        foreach ([$python, $url, $destDir, $cafile] as $x) {
            if (preg_match('/[\x00-\x1F]/', $x) === 1) {
                throw new \InvalidArgumentException('Некорректный параметр команды скачивания.');
            }
        }
        if ($python === '' || $destDir === '' || preg_match('#^https?://[^\s]+$#i', $url) !== 1) {
            throw new \InvalidArgumentException('Не задан адрес DICOMweb (backend → Система → PACS → DICOMweb): он должен начинаться с http:// или https://.');
        }
        if (!DicomQuery::validUid($studyUid)) {
            throw new \InvalidArgumentException('Нет корректного StudyInstanceUID для запроса.');
        }
        if (!in_array($mode, ['auto', 'study', 'instances'], true)) {
            $mode = 'auto';
        }
        $argv = [
            $python, '-m', 'dicomtools.wado',
            '--url', $url, '--study', $studyUid, '--dest', $destDir, '--mode', $mode,
            '--expected', (string) max(0, $expected),
            '--compress', $compress ? 'j2k' : 'none',
            '--verify', $verify ? '1' : '0',
            '--workers', (string) max(0, $workers),
            '--timeout', (string) max(60, $timeoutSec),
            '--lang', 'ru', '--format', 'json',
        ];
        if ($cafile !== '') {
            array_push($argv, '--cafile', $cafile);
        }

        return $argv;
    }

    /** Окружение процесса wado: логин/пароль или токен (токен главнее). @return array<string,string> */
    public static function webEnv(?string $user, ?string $password, ?string $token): array
    {
        $env = [];
        if ($token !== null && $token !== '') {
            $env['DICOMTOOLS_TOKEN'] = $token;
        } elseif ($user !== null && $user !== '') {
            $env['DICOMTOOLS_USER'] = $user;
            $env['DICOMTOOLS_PASSWORD'] = (string) $password;
        }

        return $env;
    }

    /** Разбор одной строки вывода: массив события или null (не JSON — например, предупреждение библиотеки). @return array<string,mixed>|null */
    public static function parseLine(string $line): ?array
    {
        $line = trim($line);
        if ($line === '' || $line[0] !== '{') {
            return null;
        }
        $d = json_decode($line, true);

        return is_array($d) && isset($d['event']) ? $d : null;
    }

    /**
     * Итог из полного вывода: последнее событие result или error.
     *
     * @return array{result:?array<string,mixed>,error:?string}
     */
    public static function summarize(string $output): array
    {
        $result = null;
        $error = null;
        foreach (preg_split('/\R/', $output) ?: [] as $line) {
            $e = self::parseLine($line);
            if ($e === null) {
                continue;
            }
            if ($e['event'] === 'result') {
                $result = $e;
            } elseif ($e['event'] === 'error') {
                $error = (string) ($e['message'] ?? 'помилка');
            }
        }

        return ['result' => $result, 'error' => $error];
    }

    /** Строка журнала по итогу сжатия на лету. */
    public static function compressionLog(array $r): string
    {
        if (($r['compress'] ?? 'none') !== 'j2k') {
            return '';
        }
        $mb = static fn (int $b): string => $b >= 1073741824 ? round($b / 1073741824, 2) . ' ГБ' : round($b / 1048576, 1) . ' МБ';
        $s = sprintf('Сжатие на лету (JPEG 2000 без потерь, Python): сжато %d файлов, %s → %s', (int) $r['converted'], $mb((int) $r['before']), $mb((int) $r['after']));
        if ((int) $r['kept'] > 0) {
            $s .= ', без выигрыша: ' . (int) $r['kept'];
        }
        if ((int) $r['skipped'] > 0) {
            $s .= ', не изображения или уже сжаты: ' . (int) $r['skipped'];
        }
        if ((int) $r['failed'] > 0) {
            $s .= ', не удалось (остались без сжатия): ' . (int) $r['failed'];
        }

        return $s . "\n";
    }
}
