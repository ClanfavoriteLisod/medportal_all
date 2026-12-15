<?php

declare(strict_types=1);

namespace common\components\archive\steps;

use Medportal\Tasks;
use common\components\archive\ArchiveUpload;
use common\components\study\StudyProgress;
use common\models\PatientStudyApproval;
use Yii;

/**
 * Шаг archive.portal: команда порталу «архив готов» (кнопка скачивания и пароль), гостевая ссылка и, если положено, SMS и письмо
 * «исследование готово» (ArchiveUpload::announce). Шаг передаётся воркеру portal-sender (HandoffStep): run() ставит команду и шаг «выполняется»,
 * а portal-sender после каждой отправки закрывает шаг (settle): портал принял — готово, отклонил — ошибка. Очередь задач (`cloud`) не занимается.
 * Исследование больше не подтверждено или портал не настроен — шаг готов сразу, без команды.
 * Шаги, созданные до 2026-12-15 в очереди `cloud`, доходят прежним путём: проверка доставки раз в 15 с (pollLegacy).
 */
final class ArchivePortalStep implements Tasks\HandoffStep
{
    /** Пауза между проверками доставки у прежних шагов (очередь cloud), секунд. */
    private const WAIT_SEC = 15;

    public function title(): string
    {
        return Yii::t('medadmin', 'Портал');
    }

    public function queue(): string
    {
        return '';
    }

    public function worker(): string
    {
        return 'portal-sender';
    }

    public function run(Tasks\StepContext $ctx): void
    {
        $handoff = $ctx->step->queue === Tasks\Models\TaskStep::HANDOFF;
        $a = ArchiveStepSupport::archive($ctx);
        $iuid = (string) $a->study_iuid;
        if ($ctx->get('portal_at') === null) {
            $ap = PatientStudyApproval::findOne(['patient_id' => $a->patient_id, 'study_iuid' => $iuid]);
            if ($ap === null || $ap->decision !== PatientStudyApproval::APPROVED) {
                self::done($ctx, $handoff, 'Исследование сейчас не подтверждено для пациента: команда порталу не нужна.');

                return;
            }
            $queued = ArchiveUpload::announce($a);
            $ctx->set('portal_at', time());
            $ctx->set('portal', $queued);
            if (!$queued) {
                self::done($ctx, $handoff, 'Команда порталу не поставлена (портал не настроен или архив не готов к публикации).');

                return;
            }
            $ctx->log('Команда порталу поставлена в очередь (portal-sender); уведомления пациенту — по настройкам.');
            if ($handoff) {
                return; // дальше — portal-sender (settle)
            }
        } elseif (!$ctx->get('portal')) {
            return;
        }
        self::pollLegacy($iuid);
    }

    /**
     * portal-sender после прохода: закрыть шаги «Портал», чью команду портал уже принял или отклонил. Шагов в работе обычно нет — один короткий запрос.
     */
    public static function settle(): void
    {
        $steps = Tasks\Models\TaskStep::find()->where(['kind' => 'archive.portal', 'status' => Tasks\Models\TaskStep::RUNNING, 'queue' => Tasks\Models\TaskStep::HANDOFF])->all();
        foreach ($steps as $s) {
            $task = Tasks\Models\Task::findOne((int) $s->task_id);
            $a = $task !== null ? ArchiveStepSupport::archiveOf($task) : null;
            if ($a === null) {
                Tasks\Engine::handoffResult((int) $s->id, false, 'Архив задачи удалён.');
                continue;
            }
            $state = StudyProgress::delivery([['study_iuid' => (string) $a->study_iuid]])[(string) $a->study_iuid] ?? null;
            if ($state === 'sent') {
                Tasks\Engine::handoffResult((int) $s->id, true, null, 'Портал принял команду.');
            } elseif ($state === 'dead') {
                Tasks\Engine::handoffResult((int) $s->id, false, 'Портал отклонил команду (backend → Портал → Очередь команд).');
            }
        }
    }

    /** Без команды порталу: шаг готов сразу (переданный — закрыть здесь же, прежний — обычным возвратом). */
    private static function done(Tasks\StepContext $ctx, bool $handoff, string $msg): void
    {
        if ($handoff) {
            Tasks\Engine::finish($ctx->step, $msg);
        } else {
            $ctx->log($msg);
        }
    }

    /** Прежний путь (шаг в очереди cloud): проверить доставку, иначе подождать без траты попытки. */
    private static function pollLegacy(string $iuid): void
    {
        $state = StudyProgress::delivery([['study_iuid' => $iuid]])[$iuid] ?? null;
        if ($state === 'sent') {
            return;
        }
        if ($state === 'dead') {
            throw new Tasks\StepFailed('Портал отклонил команду (backend → Портал → Очередь команд).');
        }
        throw new Tasks\StepRetry('ждём, пока портал примет команду', self::WAIT_SEC, false);
    }
}
