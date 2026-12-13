<?php

declare(strict_types=1);

namespace common\components\export;

use common\components\tasks\TaskProgress;
use common\components\tasks\TaskRegistry;
use common\components\worker\Steps;
use common\components\worker\WorkerState;
use common\models\PacsDownloadJob;
use common\models\StudyExport;
use common\models\Task;
use common\models\TaskStepRecord;
use Yii;

/**
 * Ход выгрузки для описания по шагам (как у исследований): скачивание из PACS → сжатие → архив → на сервер → письмо.
 * Первые два шага — по заданиям скачивания всех исследований выгрузки, остальные — по самой выгрузке. Только показ.
 */
final class StudyExportSteps
{
    private const AFTER_DOWNLOAD = [PacsDownloadJob::DOWNLOADED, PacsDownloadJob::COMPRESSING, PacsDownloadJob::COMPRESSED, PacsDownloadJob::PREPARING, PacsDownloadJob::DONE];

    /** Вес шага задачи в общей полосе (нормируется по включённым шагам). */
    private const TASK_WEIGHTS = ['pacs.download' => 35, 'dicom.compress' => 20, 'dicom.dicomdir' => 3, 'dicom.viewer' => 12, 'export.pack' => 10, 'export.ftp' => 17, 'export.mail' => 3];

    public static function of(StudyExport $e): array
    {
        $task = $e->task();
        if ($task !== null) {
            return self::ofTask($e, $task);
        }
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

    /**
     * Ход выгрузки задачей (spec/TASKS.md): строки шагов задачи — по одной на шаг шаблона; шаги исследований сводятся («1 из 2 иссл.»),
     * процент — по числу снимков исследований.
     */
    private static function ofTask(StudyExport $e, Task $task): array
    {
        $groups = TaskProgress::groups($task);
        $steps = [];
        $pct = [];
        $weights = [];
        $subs = [];
        foreach ($groups as $i => $g) {
            $subs[$i] = array_map(static fn (array $x): array => ['label' => mb_strimwidth($x['label'], 0, 40, '…'), 'state' => $x['state'], 'percent' => $x['percent']], $g['items']);
            $note = $g['per'] === 'item' && $g['count'] > 1 ? Yii::t('medadmin', '{k} из {n} иссл.', ['k' => $g['done'], 'n' => $g['count']]) : '';
            if ($g['state'] === 'active') {
                $extra = $g['retrying'] ? Yii::t('medadmin', 'повтор после сбоя') : $g['note'];
                $note = trim($note . ($note !== '' && $extra !== '' ? ' · ' : '') . $extra);
                $pct[$i] = $g['percent'];
            } elseif ($g['state'] === 'wait' && $g['queued'] && $task->status === Task::ACTIVE) {
                $queue = TaskRegistry::step($g['kind']);
                $wn = $queue === null || TaskRegistry::queueOf($queue) === TaskStepRecord::HANDOFF ? '' : WorkerState::waitNote('task-' . $queue->queue());
                $note = trim($note . ($note !== '' && $wn !== '' ? ' · ' : '') . ($g['note'] !== '' ? $g['note'] : $wn));
            } elseif ($g['kind'] === 'export.mail' && $g['state'] === 'done') {
                $note = (string) $e->recipient_email;
            }
            if ($g['kind'] === 'export.mail' && $g['state'] !== 'done' && $g['state'] !== 'error' && $task->status === Task::ACTIVE
                && TaskStepRecord::find()->where(['task_id' => $task->id, 'kind' => 'export.mail', 'status' => TaskStepRecord::RUNNING])->exists()) {
                $steps[] = [$g['title'], 'active', Yii::t('medadmin', 'в очереди писем')];
                $weights[] = self::TASK_WEIGHTS[$g['kind']] ?? 5;
                continue;
            }
            $steps[] = [$g['title'], $g['state'], $note];
            $weights[] = self::TASK_WEIGHTS[$g['kind']] ?? 5;
        }
        $sum = array_sum($weights) ?: 1;
        $weights = array_map(static fn (int $w): float => 100 * $w / $sum, $weights);

        return Steps::summarize($steps, $weights, $pct, Yii::t('medadmin', 'готово: письмо со ссылкой отправлено'), $subs);
    }

    /**
     * Шаги каждого исследования выгрузки задачей — для раскрывающегося списка исследований: study_iuid => [название, состояние, процент].
     *
     * @return array<string,list<array{title:string,state:string,percent:?int,error:?string}>>
     */
    public static function perStudy(StudyExport $e): array
    {
        $task = $e->task();
        if ($task === null) {
            return [];
        }
        $steps = $task->steps;
        $out = [];
        foreach ($task->items as $item) {
            $out[(string) $item->study_iuid] = TaskProgress::itemSteps($item, $steps);
        }

        return $out;
    }

    /** Выгрузка ещё в работе (для живых обновлений): своя запись или задача. */
    public static function active(StudyExport $e): bool
    {
        if ($e->busy()) {
            return true;
        }
        $task = $e->task();

        return $task !== null && $task->status === Task::ACTIVE;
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
