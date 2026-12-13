<?php

declare(strict_types=1);

namespace common\components\pacs\steps;

use Medportal\Tasks;
use common\components\pacs\ArchiveUploadService;
use common\components\pacs\StudyProgress;
use common\models\PatientStudyApproval;
use Yii;

/**
 * Шаг archive.portal: команда порталу «архив готов» (кнопка скачивания и пароль), гостевая ссылка и, если положено, SMS и письмо
 * «исследование готово» (ArchiveUploadService::announce). Команду доставляет воркер portal-sender; шаг ждёт, пока портал её примет
 * (ожидание попыток не тратит), портал отклонил — ошибка шага. Исследование больше не подтверждено или портал не настроен — шаг готов без команды.
 */
final class ArchivePortalStep implements Tasks\Step
{
    /** Пауза между проверками доставки, секунд. */
    private const WAIT_SEC = 15;

    public function title(): string
    {
        return Yii::t('medadmin', 'Портал');
    }

    public function queue(): string
    {
        return 'cloud';
    }

    public function run(Tasks\StepContext $ctx): void
    {
        $a = ArchiveStepSupport::archive($ctx);
        $iuid = (string) $a->study_iuid;
        $ap = PatientStudyApproval::findOne(['patient_id' => $a->patient_id, 'study_iuid' => $iuid]);
        if ($ap === null || $ap->decision !== PatientStudyApproval::APPROVED) {
            $ctx->log('Исследование сейчас не подтверждено для пациента: команда порталу не нужна.');

            return;
        }
        if ($ctx->get('portal_at') === null) {
            $queued = ArchiveUploadService::announce($a);
            $ctx->set('portal_at', time());
            $ctx->set('portal', $queued);
            if (!$queued) {
                $ctx->log('Команда порталу не поставлена (портал не настроен или архив не готов к публикации).');

                return;
            }
            $ctx->log('Команда порталу поставлена в очередь (portal-sender); уведомления пациенту — по настройкам.');
        } elseif (!$ctx->get('portal')) {
            return;
        }
        $state = StudyProgress::delivery([['study_iuid' => $iuid]])[$iuid] ?? null;
        if ($state === 'sent') {
            $ctx->log('Портал принял команду.');

            return;
        }
        if ($state === 'dead') {
            throw new Tasks\StepFailed('Портал отклонил команду (backend → Портал → Очередь команд).');
        }
        throw new Tasks\StepRetry('ждём, пока портал примет команду', self::WAIT_SEC, false);
    }
}
