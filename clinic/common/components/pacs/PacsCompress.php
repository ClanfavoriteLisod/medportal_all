<?php

declare(strict_types=1);

namespace common\components\pacs;

use common\components\mis\CharsetFix;
use Medportal\Pacs\Models\PacsServer;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;
use Yii;
use Medportal\Pacs\PyDicom;
use Medportal\Pacs\RecompressFormat;

/**
 * Сжатие скачанных снимков без потерь (JPEG 2000, JPEG-LS или RLE) для шага задачи dicom.compress. Повторный запуск безопасен: уже сжатые файлы пропускаются.
 */
final class PacsCompress
{
    /**
     * Сжать снимки папки без потерь утилитой dicomtools (на месте; уже сжатые пропускаются). Общий код для задания скачивания и шага задачи dicom.compress.
     * $onProgress(обработано, всего): false — остановить (отменили); вызывается не чаще раза в секунду. $result — итог утилиты (before, after, converted…);
     * null — остановили. Возвращает журнал.
     *
     * @param callable(int,int):bool $onProgress
     */
    public function compressDir(string $dicomDir, string $codec, callable $onProgress, ?array &$result = null): string
    {
        $result = null;
        $settings = Yii::$app->settings;
        $root = PacsServer::projectRoot();
        $python = PyDicom::python((string) $settings->get('pacs.python_path'), $root);
        $timeout = max(60, 60 * (int) $settings->get('archive.timeout_min'));
        $argv = PyDicom::commandCompress($python, $dicomDir, $codec, (bool) $settings->get('archive.recompress_verify'), (int) $settings->get('archive.recompress_threads'), $timeout);
        $log = '$ ' . implode(' ', array_map('escapeshellarg', $argv)) . "\n";
        $process = new Process($argv, PyDicom::sourceDir($root), ['PYTHONPATH' => PyDicom::sourceDir($root), 'PYTHONUNBUFFERED' => '1'], null, $timeout + 120);
        $last = 0;
        $stopped = false;
        try {
            $process->run(function (string $type, string $buf) use ($onProgress, &$process, &$last, &$stopped): void {
                if ($type !== Process::OUT) {
                    return;
                }
                foreach (preg_split('/\R/', $buf) ?: [] as $line) {
                    $e = PyDicom::parseLine($line);
                    if ($e === null || $e['event'] !== 'progress' || time() - $last < 1) {
                        continue;
                    }
                    $last = time();
                    if (!$onProgress((int) ($e['done'] ?? 0), (int) ($e['total'] ?? 0)) && !$stopped) {
                        $stopped = true;
                        $process->stop(5);
                    }
                }
            });
        } catch (ProcessTimedOutException $e) {
            throw new \RuntimeException("Сжатие не уложилось в {$timeout} с (archive.timeout_min).");
        }
        $sum = PyDicom::summarize($process->getOutput());
        $err = trim($process->getErrorOutput());
        if ($sum['error'] !== null) {
            throw new \RuntimeException($sum['error']);
        }
        if ($sum['result'] === null) {
            if ($stopped) {
                return $log;
            }
            throw new \RuntimeException('Python-утилита не запустилась или не вернула итог (' . $python . '): ' . mb_strimwidth($err !== '' ? $err : 'нет вывода', 0, 300, '…') . ' Установка окружения: scripts/setup-dicomtools.sh.');
        }
        $r = $sum['result'];
        $result = $r;

        return $log . self::summaryLine('Python, ' . RecompressFormat::codecName($codec), $r) . 'код возврата: ' . $process->getExitCode() . ($err !== '' ? "\n" . mb_strimwidth($err, 0, 600, '…') : '') . "\n";
    }

    /** @param array<string,mixed> $r итог dicomtools compress */
    private static function summaryLine(string $engine, array $r): string
    {
        $mb = static fn (int $b): string => $b >= 1073741824 ? round($b / 1073741824, 2) . ' ГБ' : round($b / 1048576, 1) . ' МБ';
        $s = sprintf('Сжатие без потерь (%s): сжато %d файлов, %s → %s', $engine, (int) $r['converted'], $mb((int) $r['before']), $mb((int) $r['after']));
        if ((int) ($r['kept'] ?? 0) > 0) {
            $s .= ', без выигрыша: ' . (int) $r['kept'];
        }
        if ((int) ($r['skipped'] ?? 0) > 0) {
            $s .= ', не изображения или уже сжаты: ' . (int) $r['skipped'];
        }
        if ((int) ($r['failed'] ?? 0) > 0) {
            $s .= ', не удалось (остались без сжатия): ' . (int) $r['failed'];
        }

        return $s . "\n";
    }
}
