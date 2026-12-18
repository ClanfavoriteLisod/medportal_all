<?php

declare(strict_types=1);

namespace common\components\pacs;

use Medportal\Mis\CharsetFix;
use Medportal\Pacs\Models\PacsReceiver;
use Medportal\Pacs\Models\PacsServer;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;
use Yii;
use yii\db\Query;
use Medportal\Pacs\PacsSchema;
use Medportal\Pacs\PyDicom;
use Medportal\Pacs\DicomQuery;
use Medportal\Pacs\CountPending;

/**
 * Скачивание исследования из PACS для шага задачи pacs.download (spec/TASKS.md): данные исследования из базы PACS, скачивание (dicomtools)
 * на занятом шагом приёмнике, сверка числа файлов с num_instances. PACS отдал больше (аппарат досылает, база не обновилась) — число перечитывается;
 * не сошлось — CountPending (шаг ждёт, не тратя попытки). Повторы и ошибки решает движок задач.
 */
final class PacsDownload
{

    /** Пауза между проверками, секунд, пока база PACS догоняет число снимков. */
    private const COUNT_RETRY_DELAY = 120;

    /** Подпапка задания с принятыми DICOM-файлами; рядом создаются DICOMDIR и файлы просмотрщика. */
    public const DICOM_SUBDIR = 'DICOM';

    /** Исследование и его ключи из PACS указанного сервера по study_iuid; null — не найдено. */
    public static function study(string $iuid, PacsServer $server): ?array
    {
        $rows = PacsSchema::rows($server, PacsSchema::studyQuery($server)->where(['s.study_iuid' => $iuid])->limit(1));

        return $rows[0] ?? null;
    }



    /** Движок скачивания с сервера: python (C-MOVE) или dicomweb (WADO-RS); задаётся в карточке сервера. Любое другое значение — python. */
    public static function engine(PacsServer $server): string
    {
        return (string) $server->engine === 'dicomweb' ? 'dicomweb' : 'python';
    }


    /**
     * Скачать исследование в папку (без задания): движок сервера (python — C-MOVE на приёмник, dicomweb — WADO-RS), сверка числа снимков.
     * Код шага задачи pacs.download. Ход — $onProgress(получено, байт) раз в 2 с;
     * $isCancelled() — проверка раз в 2 с, true — утилита останавливается. $expected — принятое число снимков (может уточниться),
     * $warning — пояснение, если не хватает только служебных объектов (SR/PR). Исключения: PermanentFailure, CountPending, RuntimeException.
     *
     * @param array<string,mixed> $study
     * @param callable(int,int):void $onProgress
     * @param callable():bool $isCancelled
     * @return string журнал (команда и вывод)
     */
    public function fetchInto(PacsServer $server, PacsReceiver $receiver, array $study, string $dicomDir, int &$expected, int $timeout, string $engine, callable $onProgress, callable $isCancelled, ?string &$warning = null): string
    {
        $settings = Yii::$app->settings;
        $root = PacsServer::projectRoot();
        $python = PyDicom::python((string) $settings->get('pacs.python_path'), $root);
        $compress = false; // сжатие — отдельный этап (pacs-compress), здесь только скачивание
        $verify = (bool) $settings->get('archive.recompress_verify');
        $workers = (int) $settings->get('archive.recompress_threads');
        $env = ['PYTHONPATH' => PyDicom::sourceDir($root), 'PYTHONUNBUFFERED' => '1'];
        if ($engine === 'dicomweb') {
            $argv = PyDicom::commandWeb($python, trim((string) $server->web_url), (string) $study['study_iuid'], $dicomDir, (string) $settings->get('pacs.web_mode'), trim((string) $settings->get('pacs.web_cafile')), 0, $compress, $verify, $workers, $timeout);
            $env += PyDicom::webEnv($server->web_user, $server->plainWebPassword(), $server->plainWebToken()); // пароль и токен — только в окружении процесса
        } else {
            $argv = PyDicom::command(
                $python,
                (string) $server->dicom_host,
                (int) $server->dicom_port,
                (string) $server->dicom_aet,
                (string) $receiver->aet,
                (int) $receiver->port,
                $dicomDir,
                DicomQuery::keys($study),
                DicomQuery::cuids($study['cuids_in_study'] ?? null),
                0, // число снимков сверяет PHP (reconcileCount): утилита не должна считать расхождение ошибкой
                $compress,
                $verify,
                $workers,
                $timeout,
                max(0, (int) $settings->get('pacs.download_idle_sec'))
            );
        }
        $log = '$ ' . DicomQuery::printable($argv) . "\n";
        $process = new Process($argv, PyDicom::sourceDir($root), $env, null, $timeout + 120);
        $last = 0;
        try {
            $process->start(function (string $type, string $buf) use ($onProgress, &$last): void {
                if ($type !== Process::OUT) {
                    return;
                }
                foreach (preg_split('/\R/', $buf) ?: [] as $line) {
                    $e = PyDicom::parseLine($line);
                    if ($e !== null && $e['event'] === 'progress' && time() - $last >= 2) {
                        $last = time();
                        $onProgress((int) $e['got'], (int) $e['bytes']);
                    }
                }
            });
            // задание могли отменить (публикацию отозвали, кабинет удалили, администратор нажал «Отменить»): утилиту останавливаем сразу, приёмник освобождается,
            // а не ждёт окончания скачивания, которое уже никому не нужно
            $checkedAt = time();
            while ($process->isRunning()) {
                $process->checkTimeout();
                if (time() - $checkedAt >= 2) {
                    $checkedAt = time();
                    if ($isCancelled()) {
                        $process->stop(5);
                        throw new \RuntimeException('Задание отменено: скачивание остановлено.');
                    }
                }
                usleep(200000);
            }
        } catch (ProcessTimedOutException $e) {
            throw new \RuntimeException("Скачивание не уложилось в {$timeout} с.");
        }
        $sum = PyDicom::summarize($process->getOutput());
        $log .= ($sum['result'] !== null ? PyDicom::compressionLog($sum['result']) : '');
        $err = trim($process->getErrorOutput());
        $log .= 'код возврата: ' . $process->getExitCode() . "\n" . ($err !== '' ? mb_strimwidth($err, 0, 600, '…') . "\n" : '');
        if ($sum['result'] === null && $sum['error'] === null && !$process->isSuccessful()) {
            throw new \RuntimeException('Python-утилита не запустилась (' . $python . '): ' . mb_strimwidth($err !== '' ? $err : 'нет вывода', 0, 300, '…') . ' Установка: bash scripts/setup-dicomtools.sh');
        }
        if ($sum['error'] !== null) {
            throw new \RuntimeException($sum['error']);
        }
        $stats = \common\components\files\Dirs::stats($dicomDir);
        if (!$process->isSuccessful()) {
            throw new \RuntimeException('Python-утилита завершилась с ошибкой (код ' . $process->getExitCode() . ').');
        }
        if ($stats['files'] < $expected && ($warning = self::missingServiceObjects($server, (int) $study['pk'], $dicomDir, $log)) !== null) {
            // не хватает только служебных объектов (SR/PR/KO): PACS их не отдаёт, а снимки получены целиком — исследование принимается с предупреждением
            $expected = $stats['files'];

            return $log;
        }
        $expected = $this->reconcileCount((string) $study['study_iuid'], $stats['files'], $expected, $log, $server);

        return $log;
    }

    /**
     * Сверка полученных файлов с числом снимков в базе PACS. Совпало — готово. Получено больше, чем в базе, — база могла отстать:
     * число перечитывается; равно полученному — принимается новое, иначе CountPending (ждать). Получено меньше или база ушла дальше — обычный сбой.
     *
     * @param string $log журнал задания: сюда дописывается пояснение, если число принято после перечитывания
     * @param PacsServer $server сервер, с которого скачивали (база для перечитывания числа)
     * @return int принятое число снимков
     * @throws CountPending PACS отдаёт больше, чем записано в его базе, и база пока не обновилась
     */
    private function reconcileCount(string $iuid, int $got, int $expected, string &$log, PacsServer $server): int
    {
        if ($got === $expected) {
            return $expected;
        }
        try {
            $fresh = (int) (self::study($iuid, $server)['num_instances'] ?? 0);
        } catch (\Throwable $e) {
            $fresh = 0; // базу не прочитать: решаем по тому, что уже есть
        }
        if ($got > 0 && $fresh === $got) {
            $log .= "База PACS обновилась: num_instances было $expected, стало $fresh — число полученных файлов принято.\n";

            return $fresh;
        }
        if ($got > $expected && $got > $fresh) {
            throw new CountPending("PACS отдаёт $got снимков, а в его базе записано " . max($expected, $fresh) . ': ждём, пока база обновится (исследование могут ещё досылать).');
        }

        throw new \RuntimeException("Число полученных файлов ($got) не совпало с числом снимков в PACS ($expected" . ($fresh > 0 && $fresh !== $expected ? ", сейчас в базе $fresh" : '') . '): проверьте ключи запроса (команда и вывод — в журнале задания).');
    }

    /** Классы служебных объектов, без которых исследование можно выдать: код => префикс SOP-класса. */
    private const SERVICE_CLASSES = ['SR' => '1.2.840.10008.5.1.4.1.1.88.', 'PR' => '1.2.840.10008.5.1.4.1.1.11.'];

    /**
     * Чего не хватает среди полученных файлов, если ВСЁ недостающее — служебные объекты (SR, PR, KO). Сверка по базе PACS: список экземпляров
     * исследования (SOP UID и класс) против файлов в папке (имя файла — SOP UID). Не хватает хотя бы одного снимка — null (обычный сбой с повтором).
     *
     * @param string $log журнал задания: сюда дописывается, что именно не получено
     * @return string|null «SR: 2, PR: 1» — что не получено; null — принять нельзя (не хватает снимков, или база недоступна, или всё на месте)
     */
    private static function missingServiceObjects(PacsServer $server, int $studyPk, string $dicomDir, string &$log): ?string
    {
        try {
            $q = (new Query())->select(['i.sop_iuid', 'i.sop_cuid', 'modality' => 'se.modality'])->from(['i' => 'instance'])
                ->innerJoin(['se' => 'series'], 'se.pk = i.series_fk')->where(['se.study_fk' => $studyPk]);
            if (PacsSchema::isV5($server)) {
                $q->andWhere(['<', 'se.rejection_state', 2]); // отклонённые серии не отдаются архивом — их снимков в папке и не должно быть
            }
            $rows = $q->all($server->db());
        } catch (\Throwable $e) {
            return null;
        }
        $have = array_flip(array_diff(scandir($dicomDir) ?: [], ['.', '..']));
        $missing = [];
        foreach ($rows as $r) {
            if (isset($have[(string) $r['sop_iuid']])) {
                continue;
            }
            $cuid = (string) $r['sop_cuid'];
            $mod = strtoupper(trim((string) $r['modality']));
            $kind = null;
            if ($cuid === '1.2.840.10008.5.1.4.1.1.88.59' || $mod === 'KO') {
                $kind = 'KO';
            } elseif (str_starts_with($cuid, self::SERVICE_CLASSES['SR']) || $mod === 'SR') {
                $kind = 'SR';
            } elseif (str_starts_with($cuid, self::SERVICE_CLASSES['PR']) || $mod === 'PR') {
                $kind = 'PR';
            }
            if ($kind === null) {
                return null; // не хватает снимка
            }
            $missing[$kind] = ($missing[$kind] ?? 0) + 1;
        }
        if ($missing === []) {
            return null;
        }
        ksort($missing);
        $text = implode(', ', array_map(static fn (string $k, int $n): string => "$k: $n", array_keys($missing), $missing));
        $log .= "PACS не отдал служебные объекты ($text); все снимки получены — исследование принято с предупреждением.\n";

        return $text;
    }
}
