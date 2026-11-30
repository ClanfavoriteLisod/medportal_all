<?php

declare(strict_types=1);

namespace common\components\pacs;

use common\models\PacsServer;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;
use Yii;

/**
 * Просмотрщик в архиве исследования (настройка archive.viewer):
 *   browser — VIEWER.html + viewer/ (кадры JPEG и data.js): открывается двойным щелчком в любом браузере, без установки и интернета (по умолчанию);
 *   none    — только DICOM и DICOMDIR.
 * Браузерный просмотрщик — предварительный просмотр: кадры уменьшены и сжаты в JPEG, срезы могут быть прорежены. Оригиналы (DICOM, DICOMDIR) лежат в архиве как есть.
 * Сколько кадров готовить — archive.viewer_per_series (на серию) и archive.viewer_total (на исследование); «all» — без ограничения.
 */
final class ArchiveViewer
{
    public const BROWSER = 'browser';
    public const NONE = 'none';

    /** Файл просмотрщика внутри проекта. */
    public const HTML = 'third-party/viewer/viewer.html';

    public static function mode(): string
    {
        $m = (string) Yii::$app->settings->get('archive.viewer');

        return in_array($m, [self::BROWSER, self::NONE], true) ? $m : self::BROWSER;
    }

    public static function needsBrowser(): bool
    {
        return self::mode() === self::BROWSER;
    }

    /** Значение настройки «сколько кадров»: число или 0 для «all» (без ограничения). */
    public static function limit(string $name): int
    {
        $v = (string) Yii::$app->settings->get($name);

        return $v === 'all' ? 0 : max(1, (int) $v);
    }

    public static function htmlPath(): string
    {
        return PacsServer::projectRoot() . '/' . self::HTML;
    }

    /** Проверка до скачивания гигабайта: файл просмотрщика на месте. */
    public static function assertReady(): void
    {
        if (self::needsBrowser() && !is_file(self::htmlPath())) {
            throw new PermanentFailure('Не найден файл браузерного просмотрщика ' . self::HTML . ' в проекте.');
        }
    }

    /**
     * Готовит браузерный просмотрщик в папке задания: viewer/ (кадры и data.js), VIEWER.html, README.txt. Возвращает журнал.
     *
     * @throws \RuntimeException если кадров не получилось ни одного (задание повторится)
     */
    public function build(string $jobDir, string $dicomDir, ?callable $onProgress = null): string
    {
        $settings = Yii::$app->settings;
        $root = PacsServer::projectRoot();
        $python = PyDicom::python((string) $settings->get('pacs.python_path'), $root);
        $timeout = max(60, 60 * (int) $settings->get('archive.timeout_min'));
        $perSeries = self::limit('archive.viewer_per_series');
        $total = self::limit('archive.viewer_total');
        $argv = PyDicom::commandFrames($python, $dicomDir, $jobDir, $perSeries, $total, (int) $settings->get('archive.viewer_max_px'), (int) $settings->get('archive.viewer_quality'), (int) $settings->get('archive.viewer_threads'), $timeout);
        $log = 'Просмотрщик в архиве (браузерный): кадров на серию ' . ($perSeries === 0 ? 'все' : $perSeries) . ', на исследование ' . ($total === 0 ? 'все' : $total) . "\n$ " . implode(' ', array_map('escapeshellarg', $argv)) . "\n";
        $process = new Process($argv, $root . '/third-party/python', ['PYTHONPATH' => $root . '/third-party/python', 'PYTHONUNBUFFERED' => '1'], null, $timeout + 120);
        try {
            $process->run(function (string $type, string $buf) use ($process, $onProgress): void {
                if ($onProgress === null || $type !== Process::OUT) {
                    return;
                }
                foreach (preg_split('/\R/', $buf) ?: [] as $line) {
                    $e = PyDicom::parseLine($line);
                    if ($e !== null && $e['event'] === 'progress' && $onProgress((int) ($e['done'] ?? 0), (int) ($e['total'] ?? 0)) === false) {
                        $process->stop(5);
                    }
                }
            });
        } catch (ProcessTimedOutException $e) {
            throw new \RuntimeException("Подготовка кадров не уложилась в {$timeout} с (archive.timeout_min).");
        }
        $sum = PyDicom::summarize($process->getOutput());
        $err = trim($process->getErrorOutput());
        $r = $sum['result'];
        if ($r === null || (int) ($r['frames'] ?? 0) < 1 || !is_file($jobDir . '/viewer/data.js')) {
            $why = $sum['error'] ?? ($err !== '' ? mb_strimwidth($err, 0, 300, '…') : 'нет изображений, которые можно показать');
            if ($r !== null && (int) ($r['failed'] ?? 0) > 0) {
                $why = 'не удалось отрисовать ' . (int) $r['failed'] . ' снимков' . (!empty($r['notes']) ? ': ' . mb_strimwidth(implode('; ', array_map('strval', (array) $r['notes'])), 0, 600, '…') : '');
            }
            throw new \RuntimeException('Кадры для просмотрщика не подготовлены: ' . $why);
        }
        $log .= sprintf("Кадров: %d в %d сериях (%s)", (int) $r['frames'], (int) $r['series'], self::size((int) ($r['bytes'] ?? 0)));
        if ((int) ($r['failed'] ?? 0) > 0) {
            $log .= ', не удалось отрисовать: ' . (int) $r['failed'] . (!empty($r['notes']) ? ' (' . implode('; ', array_map('strval', (array) $r['notes'])) . ')' : '');
        }
        $log .= "\n";
        if (!@copy(self::htmlPath(), $jobDir . '/VIEWER.html')) {
            throw new \RuntimeException('Не удалось скопировать VIEWER.html в ' . $jobDir . '.');
        }
        @file_put_contents($jobDir . '/README.txt', "\xEF\xBB\xBF" . str_replace("\n", "\r\n", self::readme()));

        return $log;
    }

    private static function size(int $b): string
    {
        return $b >= 1048576 ? round($b / 1048576, 1) . ' МБ' : round($b / 1024) . ' КБ';
    }

    private static function readme(): string
    {
        return "Як переглянути знімки / Как посмотреть снимки / How to view the images\n\n"
            . "UK: Відкрийте файл VIEWER.html (подвійний клік) — знімки відкриються у браузері, інтернет і встановлення програм не потрібні.\n"
            . "RU: Откройте файл VIEWER.html (двойной щелчок) — снимки откроются в браузере, интернет и установка программ не нужны.\n"
            . "EN: Open VIEWER.html (double-click) - the images open in your browser; no internet or installation needed.\n\n"
            . "UK: УВАГА: переглядач у браузері — лише для попереднього перегляду: знімки зменшені та стиснуті, частина зрізів може бути пропущена. Для лікаря використовуйте оригінальні DICOM-файли (папка DICOM і файл DICOMDIR) у медичному переглядачі, наприклад RadiAnt DICOM Viewer (Windows/macOS), Horos (macOS), Weasis (будь-яка система).\n"
            . "RU: ВНИМАНИЕ: просмотрщик в браузере — только для предварительного просмотра: снимки уменьшены и сжаты, часть срезов может быть пропущена. Врачу передавайте оригинальные DICOM-файлы (папка DICOM и файл DICOMDIR) для медицинского просмотрщика, например RadiAnt DICOM Viewer (Windows/macOS), Horos (macOS), Weasis (любая система).\n"
            . "EN: NOTE: the browser viewer is for PREVIEW ONLY: images are downscaled and compressed, and some slices may be skipped. Give the original DICOM files (the DICOM folder and DICOMDIR) to a medical DICOM viewer, e.g. RadiAnt DICOM Viewer (Windows/macOS), Horos (macOS), Weasis (any system).\n";
    }
}
