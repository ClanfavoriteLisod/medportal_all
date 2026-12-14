<?php

declare(strict_types=1);

namespace common\components\hold\steps;

use common\components\archive\steps\ArchiveStepSupport;
use common\models\StudyHold;
use Medportal\Tasks;
use Yii;

/**
 * Шаг «Ожидание разрешения» (hold.wait, spec/STUDY-HOLD.md): первый шаг задачи архива исследования группы. Пока разрешения нет — ждёт,
 * не тратя попыток (проверка раз в минуту; «Врач разрешил» будит шаг сразу). Дальше — обычные шаги: скачивание уже с реконструкцией.
 */
final class HoldWaitStep implements Tasks\Step
{
    public const KIND = 'hold.wait';

    private const WAIT_SEC = 60;

    public function title(): string
    {
        return Yii::t('medadmin', 'Ожидание разрешения');
    }

    public function queue(): string
    {
        return 'cloud';
    }

    public function run(Tasks\StepContext $ctx): void
    {
        $a = ArchiveStepSupport::archive($ctx);
        $h = StudyHold::of((int) $a->patient_id, (string) $a->study_iuid);
        if ($h === null) {
            $ctx->log('Ожидание не найдено: выдаём без разрешения.');

            return;
        }
        if ($h->allowed_at !== null) {
            $ctx->log(match ((string) $h->allowed_via) {
                StudyHold::VIA_SHEET => 'Врач разрешил (таблица врачей' . ($h->allowed_note ? ': ' . $h->allowed_note : '') . ').',
                StudyHold::VIA_SKIP => 'Ожидание снято: «Не ждать» (сотрудник #' . (int) $h->allowed_by . ').',
                default => 'Врач разрешил: кнопка (сотрудник #' . (int) $h->allowed_by . ').',
            });

            return;
        }
        throw new Tasks\StepRetry('ждём разрешения врача', self::WAIT_SEC, false);
    }
}
