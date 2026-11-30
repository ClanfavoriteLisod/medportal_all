<?php

declare(strict_types=1);

namespace common\components\pacs;

use common\components\i18n\Tr;
use common\components\mis\CharsetFix;
use common\models\PacsDownloadJob;
use common\models\PacsServer;
use common\models\PatientStudyApproval;
use common\models\StudyArchive;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;
use Yii;

/**
 * Упаковка скачанного исследования в защищённый ZIP (ТЗ Ар-1…Ар-4; как прежний stepZIP, но с проверкой готового архива):
 * содержимое папки задания (DICOM, DICOMDIR, VIEWER.html …) → <каталог архивов>/<имя>.zip с паролем (6–8 цифр), затем проверка `7z t`,
 * после успеха папка задания удаляется (как прежний delTree) — освобождается место. Команда в журнале без пароля.
 */
class ArchiveBuilderService
{
    public function run(StudyArchive $a): string
    {
        $a->status = StudyArchive::RUNNING;
        $a->attempts = (int) $a->attempts + 1;
        $a->started_at = time();
        $a->finished_at = null;
        $a->save(false);
        $log = '';
        $file = null;
        try {
            $job = PacsDownloadJob::findOne($a->job_id) ?? throw new PermanentFailure('Задание скачивания не найдено.');
                        $jobDir = (string) $job->dir;
            if ($jobDir === '' || !is_dir($jobDir)) {
                throw new PermanentFailure('Папки исследования уже нет: нажмите «Повторить» у задания скачивания, исследование скачается заново.');
            }
            $settings = Yii::$app->settings;
            $bin = SevenZip::binary((string) $settings->get('archive.7z_path'))
                ?? throw new PermanentFailure('Не найден 7-Zip (7zz, 7z или 7za): установите пакет 7zip (apt install 7zip или p7zip-full) либо укажите путь в настройке archive.7z_path.');
            $password = $a->plainPassword() ?? throw new PermanentFailure('У архива нет пароля.');
            $enc = (string) $settings->get('archive.encryption') === 'zipcrypto' ? 'zipcrypto' : 'aes256';
            $level = (int) $settings->get('archive.compression_level');
            $threads = (int) $settings->get('archive.threads');
            $template = (string) $settings->get('archive.name_template');
            $timeout = max(60, 60 * (int) $settings->get('archive.timeout_min'));

            $dir = PacsServer::archiveDir();
            if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
                throw new PermanentFailure("Не удалось создать каталог архивов $dir: проверьте путь и права.");
            }
            if ($a->name === null || $a->name === '') {
                $a->name = $this->uniqueName($this->studyInfo($job), $dir, $template);
                $a->save(false);
            }
            $file = $dir . '/' . $a->name . '.zip';
            if (is_file($file)) {
                @unlink($file); // остаток прошлой попытки
            }

            $entries = array_values(array_diff(scandir($jobDir) ?: [], ['.', '..']));
            $argv = SevenZip::withProgress(SevenZip::addCommand($bin, $file, $entries, $password, $enc, $level, $threads));
            $log .= '$ (в ' . $jobDir . ') ' . SevenZip::printable($argv) . "\n";
            $a->progress = 0;
            $a->save(false);
            $last = [0, 0.0];
            $out = $this->exec($argv, $jobDir, $timeout, $code, function (int $pct) use ($a, &$last): void {
                // в базу пишем не чаще раза в 2 секунды и только при изменении
                if ($pct !== $last[0] && microtime(true) - $last[1] >= 2.0) {
                    $last = [$pct, microtime(true)];
                    StudyArchive::updateAll(['progress' => $pct], ['id' => $a->id]);
                }
            });
            $log .= self::tail($out) . "\nкод возврата: $code\n";
            if (!SevenZip::isOk($out, $code)) {
                throw new \RuntimeException('7-Zip не создал архив (код ' . $code . ').');
            }

            if ((bool) $settings->get('archive.verify')) {
                $test = SevenZip::testCommand($bin, $file, $password);
                $log .= '$ ' . SevenZip::printable($test) . "\n";
                $out = $this->exec($test, null, $timeout, $code);
                $log .= self::tail($out) . "\nкод возврата: $code\n";
                if (!SevenZip::isOk($out, $code)) {
                    throw new \RuntimeException('Проверка архива (7z t) не пройдена (код ' . $code . ').');
                }
            } else {
                $log .= "Проверка архива отключена (archive.verify).\n";
            }

            if (!StudyArchive::find()->where(['id' => $a->id])->exists()) { // публикацию отменили, пока шла упаковка: запись убрана, результат не нужен
                throw new PermanentFailure(Tr::src('Публикация отменена: архив не нужен.'));
            }
            $a->progress = 100;
            $a->path = $file;
            $a->size = (int) filesize($file);
            $a->encryption = $enc;
            $a->status = StudyArchive::READY;
            $a->error = null;
            $a->retry_after = null;
            PacsDownloadService::removeDir($jobDir); // как прежний delTree: скачанные файлы больше не нужны
            $job->dir = null;
            $job->save(false);
            $log .= 'Папка исследования удалена: ' . $jobDir . "\n";
        } catch (\Throwable $e) {
            $a->error = CharsetFix::scrub(mb_strimwidth($e->getMessage(), 0, 1000, '…'));
            if ($file !== null && is_file($file)) {
                @unlink($file); // неполный архив не оставляем
            }
            $max = max(1, (int) Yii::$app->settings->get('pacs.download_attempts'));
            if (!($e instanceof PermanentFailure) && (int) $a->attempts < $max) {
                $a->status = StudyArchive::QUEUED;
                $a->retry_after = time() + PacsDownloadService::retryDelay((int) $a->attempts);
            } else {
                $a->status = StudyArchive::ERROR;
            }
        } finally {
            $a->finished_at = time();
            $a->log = PacsDownloadService::limitLog(CharsetFix::scrub($log), 8000);
            $a->save(false);
        }

        return (string) $a->status;
    }

    /** @return string вывод (stdout+stderr) */
    private function exec(array $argv, ?string $cwd, int $timeout, ?int &$code, ?callable $onProgress = null): string
    {
        $p = new Process($argv, $cwd, null, null, $timeout);
        try {
            $p->run($onProgress === null ? null : static function (string $type, string $buf) use ($onProgress): void {
                $pct = SevenZip::parseProgress($buf);
                if ($pct !== null) {
                    $onProgress($pct);
                }
            });
        } catch (ProcessTimedOutException $e) {
            throw new \RuntimeException("7-Zip не уложился в $timeout с: процесс остановлен.");
        }
        $code = $p->getExitCode();

        return trim($p->getOutput() . "\n" . $p->getErrorOutput());
    }

    /** Последние строки вывода 7-Zip (итог: «Everything is Ok», размер и т. п.). */
    private static function tail(string $out, int $lines = 15): string
    {
        $all = array_values(array_filter(array_map('rtrim', preg_split('/\R/u', $out) ?: []), static fn ($l) => $l !== ''));

        return implode("\n", array_slice($all, -$lines));
    }

    /** Данные исследования для имени: из PACS, а если он недоступен — снимок решения администратора. @return array<string,mixed> */
    private function studyInfo(PacsDownloadJob $job): array
    {
        try {
            $s = ($srv = PacsServer::findOne((int) $job->pacs_server_id)) !== null ? PacsDownloadService::study($job->study_iuid, $srv) : null;
            if ($s !== null) {
                return $s;
            }
        } catch (\Throwable $e) {
            Yii::warning('PACS недоступен при выборе имени архива: ' . $e->getMessage(), 'pacs');
        }
        $snap = $job->patient_id ? PatientStudyApproval::findOne(['patient_id' => $job->patient_id, 'study_iuid' => $job->study_iuid]) : null;

        return $snap === null ? [] : ['mods_in_study' => $snap->modality, 'study_datetime' => $snap->study_datetime, 'study_desc' => $snap->description];
    }

    private function uniqueName(array $study, string $dir, string $template): string
    {
        for ($i = 0; $i < 10; $i++) {
            $name = ArchiveNamer::name($study, null, $template);
            if (!is_file($dir . '/' . $name . '.zip') && !StudyArchive::find()->where(['name' => $name])->exists()) {
                return $name;
            }
        }
        throw new \RuntimeException('Не удалось подобрать уникальное имя архива.');
    }
}
