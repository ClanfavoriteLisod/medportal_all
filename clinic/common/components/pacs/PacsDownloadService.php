<?php

declare(strict_types=1);

namespace common\components\pacs;

use common\components\mis\CharsetFix;
use common\models\PacsDownloadJob;
use common\models\PacsReceiver;
use common\models\PacsServer;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;
use Yii;
use yii\db\Query;

/**
 * Выполнение одного задания на скачивание (ТЗ И-5, И-6, И-12, И-15): запрос данных исследования в PACS, скачивание (dicomtools) на выбранном приёмнике
 * в папку задания, проверка кода возврата и числа файлов (= num_instances), запись результата, команды и вывода в журнал задания.
 * Число снимков сверяется с num_instances, прочитанным из базы PACS в начале попытки. Если PACS отдал БОЛЬШЕ (аппарат досылает исследование или база не
 * обновилась), число перечитывается: совпало с полученным — принято, иначе задание ждёт до pacs.count_wait_min минут (CountPending), не тратя попытки.
 * Сбой сети и другое несовпадение — повторная попытка с паузой, пока не исчерпан лимит (pacs.download_attempts); дальше — ошибка с причиной.
 * Недоступное исследование (availability ≠ 0) и ошибки настроек не повторяются.
 */
class PacsDownloadService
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

    /**
     * Запасной сервер: если скачать с сервера задания не удалось (попытки исчерпаны или сбой не лечится повтором), а то же исследование есть на другом
     * включённом сервере, задание один раз уходит в очередь на него (счётчик попыток с нуля, приёмник другого сервера). Возвращает true, если задание переключено.
     * Меняет поля задания, но не сохраняет; пояснение дописывает в $log.
     */
    public static function tryFallback(PacsDownloadJob $job, string &$log = ''): bool
    {
        if ((int) $job->fallback_used === 1 || !$job->pacs_server_id) {
            return false;
        }
        $from = PacsServer::findOne((int) $job->pacs_server_id);
        $alt = PacsStudyFinder::serversWith((string) $job->study_iuid, [(int) $job->pacs_server_id])[0] ?? null;
        if ($alt === null) {
            return false;
        }
        $log .= sprintf("Сервер «%s»: скачать не удалось (%s). Пробуем «%s», где то же исследование есть.\n", $from->name ?? $job->pacs_server_id, (string) $job->error, $alt->name);
        $job->pacs_server_id = (int) $alt->id;
        $job->fallback_used = 1;
        $job->attempts = 0;
        $job->receiver_id = null;
        $job->status = PacsDownloadJob::QUEUED;
        $job->retry_after = null;
        $job->error = null;

        return true;
    }



    /** Папка задания внутри каталога приёма. */
    public static function jobDir(string $spool, int $jobId): string
    {
        return rtrim($spool, '/') . '/job_' . $jobId;
    }

    /** Движок скачивания с сервера: python (C-MOVE) или dicomweb (WADO-RS); задаётся в карточке сервера. Любое другое значение — python. */
    public static function engine(PacsServer $server): string
    {
        return (string) $server->engine === 'dicomweb' ? 'dicomweb' : 'python';
    }


    /**
     * Выполняет задание. Приёмник уже занят вызывающим (PacsReceiver::claim) и освобождается здесь.
     */
    public function run(PacsDownloadJob $job, PacsReceiver $receiver): string
    {
        $job->status = PacsDownloadJob::RUNNING;
        $job->warning = null; // предупреждение прошлой попытки не переносим
        $job->receiver_id = $receiver->id;
        $job->attempts = (int) $job->attempts + 1;
        $job->started_at = time();
        $job->finished_at = null;
        $job->error = null; // ошибка прошлой попытки (например, «прервано при перезапуске воркера») к новой попытке не относится
        $job->save(false);
        $log = '';
        try {
            $server = PacsServer::activeById((int) $job->pacs_server_id) ?? throw new PermanentFailure('Сервер PACS задания не найден или выключен (backend → Интеграции → PACS).');
            $engine = self::engine($server);
            if ($engine === 'dicomweb') {
                if ($server->web_url === null || trim((string) $server->web_url) === '') {
                    throw new PermanentFailure('Не задан адрес DICOMweb (backend → Система → PACS → DICOMweb).');
                }
            } elseif ($server->dicom_host === null || $server->dicom_host === '') {
                throw new PermanentFailure('Не задан адрес PACS для DICOM (backend → Система → PACS).');
            }
            try {
                $study = self::study($job->study_iuid, $server);
            } catch (\Throwable $e) {
                throw new \RuntimeException('База PACS недоступна: ' . $e->getMessage());
            }
            if ($study === null) {
                throw new PermanentFailure('Исследование не найдено в PACS.');
            }
            $job->fillStudyInfo($study); // задание создано без данных (консоль, старая запись) — подпись берётся отсюда
            if ((int) $study['availability'] !== 0) {
                throw new PermanentFailure('Исследование недоступно онлайн в PACS (availability=' . (int) $study['availability'] . ').');
            }
            $expected = (int) $study['num_instances'];
            if ($expected < 1) {
                throw new PermanentFailure('В исследовании нет снимков (num_instances=0).');
            }
            $job->updateAttributes(['files_expected' => $expected]); // сразу: на странице «Воркеры» видно «файлов N из M» во время скачивания
            $jobDir = self::jobDir(PacsServer::spoolDir(), (int) $job->id);
            $dir = $jobDir; // при сбое очищается (кроме сбоя упаковки: скачанное сохраняем, повтор не скачивает заново)
            $dicomDir = $jobDir . '/' . self::DICOM_SUBDIR;
            PrepareProfile::of($job)->assertTools(); // подготовка потом не сможет — не качаем зря

            $already = is_dir($dicomDir) && \common\components\files\Dirs::stats($dicomDir)['files'] === $expected;
            if ($already) {
                // повтор после сбоя упаковки: исследование уже скачано полностью — повторно не качаем, остальное пересобираем
                foreach (glob($jobDir . '/*') ?: [] as $entry) {
                    if (basename($entry) !== self::DICOM_SUBDIR) {
                        is_dir($entry) ? \common\components\files\Dirs::remove($entry) : @unlink($entry);
                    }
                }
                $log = "Исследование уже скачано ($expected файлов в " . self::DICOM_SUBDIR . "): повторное скачивание пропущено.\n";
                $stats = \common\components\files\Dirs::stats($dicomDir);
            } else {
                \common\components\files\Dirs::remove($jobDir); // остатки прошлой попытки не должны попасть в подсчёт
                if (!@mkdir($dicomDir, 0775, true) && !is_dir($dicomDir)) {
                    throw new PermanentFailure("Не удалось создать папку $dicomDir: проверьте каталог скачивания и права.");
                }
                $timeout = max(60, 60 * (int) Yii::$app->settings->get('pacs.download_timeout_min'));
                $log = $this->downloadWithPython($job, $server, $receiver, $study, $dicomDir, $expected, $timeout, $engine);
                $job->count_wait_at = null; // число снимков сошлось (или база догнала): ожидание закончено
                $stats = \common\components\files\Dirs::stats($dicomDir);
            }
            $job->dir = $jobDir;
            $job->files_expected = $expected;
            $job->files_got = $stats['files'];
            $job->bytes = $stats['bytes'];
            $downloaded = true;

            // дальше работают отдельные воркеры: pacs-compress (сжатие, если включено) и pacs-prepare (DICOMDIR и просмотрщик);
            // приёмник освобождается сразу, скачивание не ждёт ни сжатия, ни подготовки кадров
            $job->resetPrepare();
            if ((string) PacsDownloadJob::find()->select('status')->where(['id' => $job->id])->scalar() === PacsDownloadJob::CANCELLED) {
                $job->status = PacsDownloadJob::CANCELLED; // отменили, пока шло скачивание: отмена главнее результата
                $job->discardFiles(); // скачанное не нужно (повтор после отмены качает заново)
                $log .= "Задание отменено во время скачивания.\n";
            } elseif (PrepareProfile::of($job)->compress()) {
                $job->status = PacsDownloadJob::DOWNLOADED;
                $job->compress_done = null;
                $job->compress_total = null;
                $job->compress_before = null;
                $job->compress_after = null;
                $job->compress_attempts = 0;
                $job->compress_retry_after = null;
                $job->compress_started_at = null;
                $job->compress_finished_at = null;
                $job->compress_log = null;
                $log .= "Скачивание завершено. Сжатие снимков выполняет воркер pacs-compress, DICOMDIR и просмотрщик — pacs-prepare.\n";
            } else {
                $job->status = PacsDownloadJob::COMPRESSED;
                $log .= "Скачивание завершено. DICOMDIR и просмотрщик готовит воркер pacs-prepare (сжатие выключено).\n";
            }
            $job->error = null;
            $job->retry_after = null;
        } catch (\Throwable $e) {
            $job->error = CharsetFix::scrub(mb_strimwidth($e->getMessage(), 0, 1000, '…'));
            if (empty($downloaded) && isset($dir) && is_dir($dir) && !($e instanceof CountPending)) { // при ожидании базы скачанное остаётся: если база догонит, повтор не качает заново
                \common\components\files\Dirs::remove($dir);
                $job->dir = null;
            }
            $permanent = $e instanceof PermanentFailure;
            $max = max(1, (int) Yii::$app->settings->get('pacs.download_attempts'));
            if ((string) PacsDownloadJob::find()->select('status')->where(['id' => $job->id])->scalar() === PacsDownloadJob::CANCELLED) {
                $job->status = PacsDownloadJob::CANCELLED; // отменили (например, отозвали публикацию) — повторять не надо
            } elseif ($e instanceof CountPending) {
                // не сбой: ждём, пока база PACS догонит; попытка не засчитывается, ожидание ограничено pacs.count_wait_min
                $since = (int) ($job->count_wait_at ?: time());
                $job->count_wait_at = $since;
                if (time() - $since < 60 * max(1, (int) Yii::$app->settings->get('pacs.count_wait_min'))) {
                    $job->attempts = max(0, (int) $job->attempts - 1);
                    $job->status = PacsDownloadJob::QUEUED;
                    $job->retry_after = time() + self::COUNT_RETRY_DELAY;
                } else {
                    $job->error = CharsetFix::scrub(mb_strimwidth(\common\components\i18n\Tr::fmt('База PACS не обновилась за {min} мин. {error}', ['min' => (int) Yii::$app->settings->get('pacs.count_wait_min'), 'error' => $e->getMessage()]), 0, 1000, '…'));
                    $job->status = PacsDownloadJob::ERROR;
                    if (isset($dir) && is_dir($dir)) {
                        \common\components\files\Dirs::remove($dir);
                        $job->dir = null;
                    }
                }
            } elseif (!$permanent && (int) $job->attempts < $max) {
                $job->status = PacsDownloadJob::QUEUED;
                $job->retry_after = time() + \common\components\worker\JobLog::retryDelay((int) $job->attempts);
            } elseif (self::tryFallback($job, $log)) {
                // с этого сервера не вышло, исследование есть на другом: задание ушло в очередь с новым сервером (один раз)
            } else {
                $job->status = PacsDownloadJob::ERROR;
            }
        } finally {
            $job->finished_at = time();
            $job->log = \common\components\worker\JobLog::limit(CharsetFix::scrub($log));
            $job->save(false);
            PacsReceiver::release((int) $receiver->id, (int) $job->id);
        }

        return (string) $job->status;
    }

    /**
     * Скачивание Python-утилитой (движок сервера: python — C-MOVE на тот же приёмник; dicomweb — WADO-RS) в папку DICOM задания, как пришло.
     * Сжатие — отдельный этап (PacsCompressService). Ход виден в задании (files_got). Возвращает журнал.
     *
     * @param array<string,mixed> $study
     */
    private function downloadWithPython(PacsDownloadJob $job, PacsServer $server, PacsReceiver $receiver, array $study, string $dicomDir, int &$expected, int $timeout, string $engine): string
    {
        $warning = null;
        try {
            $log = $this->fetchInto(
                $server, $receiver, $study, $dicomDir, $expected, $timeout, $engine,
                static function (int $got, int $bytes) use ($job): void {
                    PacsDownloadJob::updateAll(['files_got' => $got, 'bytes' => $bytes], ['id' => $job->id]);
                },
                static fn (): bool => (string) PacsDownloadJob::find()->select('status')->where(['id' => $job->id])->scalar() === PacsDownloadJob::CANCELLED,
                $warning
            );
        } finally {
            if (is_dir($dicomDir)) {
                $stats = \common\components\files\Dirs::stats($dicomDir);
                $job->files_got = $stats['files'];
                $job->bytes = $stats['bytes'];
            }
        }
        if ($warning !== null) {
            $job->warning = $warning;
        }
        $job->files_expected = $expected;

        return $log;
    }

    /**
     * Скачать исследование в папку (без задания): движок сервера (python — C-MOVE на приёмник, dicomweb — WADO-RS), сверка числа снимков.
     * Общий код для задания скачивания (PacsDownloadJob) и шага задачи pacs.download. Ход — $onProgress(получено, байт) раз в 2 с;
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
