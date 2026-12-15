<?php

declare(strict_types=1);

namespace common\components\export;

use Medportal\Tasks;
use common\components\worker\Steps;
use common\components\worker\WorkerState;
use common\models\StudyExport;
use Yii;

/**
 * Ход выгрузки для описания по шагам (как у исследований): скачивание из PACS → сжатие → архив → на сервер → письмо.
 * Шаги — из задачи выгрузки; у выгрузок, сделанных до задач, — по итогу самой выгрузки. Только показ.
 */
final class StudyExportSteps
{
    /** Вес шага задачи в общей полосе (нормируется по включённым шагам). */
    private const TASK_WEIGHTS = ['pacs.download' => 35, 'dicom.compress' => 20, 'dicom.dicomdir' => 3, 'dicom.viewer' => 12, 'export.docs' => 3, 'export.pack' => 10, 'export.ftp' => 17, 'export.mail' => 3];

    public static function of(StudyExport $e): array
    {
        $task = $e->task();
        if ($task !== null) {
            return self::ofTask($e, $task);
        }
        // выгрузка, сделанная до перехода на задачи (заданий скачивания больше нет): шаги — по её итогу
        $n = count($e->items);
        $sent = in_array($e->status, [StudyExport::SENT, StudyExport::EXPIRED, StudyExport::DELETED], true) && $e->name !== null;
        $packed = $sent || $e->status === StudyExport::UPLOADING;
        $err = (string) $e->error;
        $jobsReady = $sent || $packed || $e->status === StudyExport::PACKING;
        $cnt = static fn (int $k) => Yii::t('medadmin', '{k} из {n} иссл.', ['k' => $k, 'n' => $n]);
        $pct = [];
        $steps = [
            [Yii::t('medadmin', 'Скачивание из PACS'), $jobsReady ? 'done' : ($e->status === StudyExport::ERROR ? 'error' : 'wait'), $jobsReady ? $cnt($n) : ''],
            [Yii::t('medadmin', 'Сжатие'), $jobsReady ? 'done' : 'wait', ''],
        ];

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
        }, $packFail && $retry !== '' ? $retry : ''];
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
    private static function ofTask(StudyExport $e, Tasks\Models\Task $task): array
    {
        $groups = Tasks\Progress::groups($task);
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
            } elseif ($g['state'] === 'wait' && $g['queued'] && $task->status === Tasks\Models\Task::ACTIVE) {
                $queue = Tasks\Registry::step($g['kind']);
                $wn = $queue === null || Tasks\Registry::queueOf($queue) === Tasks\Models\TaskStep::HANDOFF ? '' : WorkerState::waitNote('task-' . $queue->queue());
                $note = trim($note . ($note !== '' && $wn !== '' ? ' · ' : '') . ($g['note'] !== '' ? $g['note'] : $wn));
            } elseif ($g['kind'] === 'export.mail' && $g['state'] === 'done') {
                $note = (string) $e->recipient_email;
            }
            if ($g['kind'] === 'export.mail' && $g['state'] !== 'done' && $g['state'] !== 'error' && $task->status === Tasks\Models\Task::ACTIVE
                && Tasks\Models\TaskStep::find()->where(['task_id' => $task->id, 'kind' => 'export.mail', 'status' => Tasks\Models\TaskStep::RUNNING])->exists()) {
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
            $out[(string) $item->study_iuid] = Tasks\Progress::itemSteps($item, $steps);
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

        return $task !== null && $task->status === Tasks\Models\Task::ACTIVE;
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
