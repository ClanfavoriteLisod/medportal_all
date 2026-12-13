<?php

declare(strict_types=1);

namespace common\components\export;

use common\components\worker\Steps;
use common\components\worker\WorkerState;
use common\models\PacsDownloadJob;
use common\models\StudyExport;
use Yii;

/**
 * Ход выгрузки для описания по шагам (как у исследований): скачивание из PACS → сжатие → архив → на сервер → письмо.
 * Первые два шага — по заданиям скачивания всех исследований выгрузки, остальные — по самой выгрузке. Только показ.
 */
final class StudyExportSteps
{
    private const AFTER_DOWNLOAD = [PacsDownloadJob::DOWNLOADED, PacsDownloadJob::COMPRESSING, PacsDownloadJob::COMPRESSED, PacsDownloadJob::PREPARING, PacsDownloadJob::DONE];

    public static function of(StudyExport $e): array
    {
        $jobs = array_map(static fn ($it) => $it->job, $e->items);
        $n = count($jobs);
        $sent = in_array($e->status, [StudyExport::SENT, StudyExport::EXPIRED, StudyExport::DELETED], true) && $e->name !== null;
        $packed = $sent || in_array($e->status, [StudyExport::UPLOADING], true);
        $err = (string) $e->error;
        $jobsReady = $sent || $packed || $e->status === StudyExport::PACKING;

        // 1. скачивание: файлов получено из ожидаемых по всем заданиям
        $dl = $dlActive = $dlErr = 0;
        $prep = $prepActive = $prepErr = 0;
        // доля каждого исследования, взвешенная по числу снимков (из PACS при постановке): 10 снимков US не дают «50%» рядом с 649 снимками MR
        $dlFrac = $prepFrac = 0.0;
        $weight = static fn ($j): int => max(1, (int) ($j?->files_expected ?? 0));
        $wSum = array_sum(array_map($weight, array_filter($jobs))) ?: 1;
        $frac = static fn ($d, $t): float => (int) $t > 0 ? min(1.0, max(0.0, (int) $d / (int) $t)) : 0.0;
        foreach ($jobs as $j) {
            if ($j === null) {
                continue;
            }
            $after = in_array($j->status, self::AFTER_DOWNLOAD, true);
            $dl += $after ? 1 : 0;
            $dlActive += $j->status === PacsDownloadJob::RUNNING ? 1 : 0;
            $w = $weight($j);
            $dlFrac += $w * ($after ? 1.0 : ($j->status === PacsDownloadJob::RUNNING ? $frac($j->files_got, $j->files_expected) : 0.0));
            $prepFrac += $w * match ($j->status) { // шаг «Сжатие» = сжатие (первая половина) + подготовка (вторая)
                PacsDownloadJob::DONE => 1.0,
                PacsDownloadJob::COMPRESSING => 0.5 * $frac($j->compress_done, $j->compress_total),
                PacsDownloadJob::COMPRESSED => 0.5,
                PacsDownloadJob::PREPARING => 0.5 + 0.5 * $frac($j->prepare_done, $j->prepare_total),
                default => 0.0,
            };
            $prep += $j->status === PacsDownloadJob::DONE ? 1 : 0;
            // сжатие и подготовка — один шаг: «сжато, ждёт подготовку» — тоже идёт (иначе шаг мигал бы «ждёт» между воркерами)
            $prepActive += in_array($j->status, [PacsDownloadJob::COMPRESSING, PacsDownloadJob::COMPRESSED, PacsDownloadJob::PREPARING], true) ? 1 : 0;
            if ($j->status === PacsDownloadJob::ERROR || $j->status === PacsDownloadJob::CANCELLED) {
                $after ? $prepErr++ : $dlErr++;
            }
        }
        $cnt = static fn (int $k) => Yii::t('medadmin', '{k} из {n} иссл.', ['k' => $k, 'n' => $n]);
        $steps = [];
        $pct = [];
        if ($jobsReady || $dl === $n) {
            $steps[] = [Yii::t('medadmin', 'Скачивание из PACS'), 'done', $cnt($n)];
        } elseif ($dlErr > 0) {
            $steps[] = [Yii::t('medadmin', 'Скачивание из PACS'), 'error', $cnt($dl)];
        } elseif ($dlActive > 0 || ($dl > 0 && !WorkerState::isDown('pacs-download'))) { // между исследованиями (одно скачано, следующее ещё не начато) — шаг идёт
            $steps[] = [Yii::t('medadmin', 'Скачивание из PACS'), 'active', $cnt($dl)];
            $pct[0] = (int) floor(100 * $dlFrac / $wSum);
        } else {
            $steps[] = [Yii::t('medadmin', 'Скачивание из PACS'), 'wait', ($dl > 0 ? $cnt($dl) . ' · ' : '') . WorkerState::waitNote('pacs-download')];
        }
        if ($jobsReady || $prep === $n) {
            $steps[] = [Yii::t('medadmin', 'Сжатие'), 'done', ''];
        } elseif ($prepErr > 0) {
            $steps[] = [Yii::t('medadmin', 'Сжатие'), 'error', $cnt($prep)];
        } elseif ($prepActive > 0 || ($prep > 0 && !WorkerState::isDown('pacs-compress'))) {
            $steps[] = [Yii::t('medadmin', 'Сжатие'), 'active', $cnt($prep)];
            $pct[1] = (int) floor(100 * $prepFrac / $wSum);
        } else {
            $steps[] = [Yii::t('medadmin', 'Сжатие'), 'wait', $dl > 0 ? WorkerState::waitNote('pacs-compress') : ''];
        }

        // 3–4. архив и выгрузка на сервер (FTP); сбой — по началу текста ошибки (StudyExportService::ERR_*)
        $failed = $e->status === StudyExport::ERROR || ($e->status === StudyExport::QUEUED && $err !== '');
        $upFail = $failed && str_starts_with($err, StudyExportService::ERR_UPLOAD);
        $packFail = $failed && str_starts_with($err, StudyExportService::ERR_PACK);
        $retry = $e->status === StudyExport::QUEUED ? Yii::t('medadmin', 'повтор после сбоя') : '';
        $steps[] = [Yii::t('medadmin', 'Архив'), match (true) {
            $packed || $upFail => 'done', // сбой при выгрузке — архив уже был собран
            $e->status === StudyExport::PACKING => 'active',
            $packFail && $e->status === StudyExport::ERROR => 'error',
            default => 'wait',
        }, $packFail && $retry !== '' ? $retry : (!$packed && !$upFail && $e->status === StudyExport::QUEUED && ($prep === $n) ? WorkerState::waitNote('study-export') : '')];
        $steps[] = [Yii::t('medadmin', 'На сервер'), match (true) {
            $sent => 'done',
            $e->status === StudyExport::UPLOADING => 'active',
            $upFail && $e->status === StudyExport::ERROR => 'error',
            default => 'wait',
        }, $upFail && $retry !== '' ? $retry : ''];
        $steps[] = [Yii::t('medadmin', 'Письмо'), match (true) {
            $e->mail_status === 'sent' => 'done',
            $e->mail_status === 'failed' => 'error',
            default => 'wait',
        }, $e->mail_status === 'sent' ? (string) $e->recipient_email : ''];

        return Steps::summarize($steps, [35, 25, 15, 20, 5], $pct, Yii::t('medadmin', 'готово: письмо со ссылкой отправлено'));
    }

    /** Причина ошибки для показа под шагами. */
    public static function error(StudyExport $e): ?string
    {
        if ($e->mail_status === 'failed' && (string) $e->mail_error !== '') {
            return Yii::t('medadmin', 'Письмо: {msg}', ['msg' => (string) $e->mail_error]);
        }

        return (string) $e->error !== '' ? (string) $e->error : null;
    }
}
