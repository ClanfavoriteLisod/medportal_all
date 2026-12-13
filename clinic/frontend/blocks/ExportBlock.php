<?php
// namespace frontend\blocks

declare(strict_types=1);

namespace frontend\blocks;

use common\components\export\StudyExportService;
use common\models\StudyExport;
use frontend\components\PatientCard;
use Yii;
use yii\web\View;

/**
 * Вкладка «Выгрузка для описания» (модуль study_export, spec/STUDY-EXPORT.md): компактная таблица исследований PACS пациента с галочками,
 * кому письмо, комментарий, прежние выгрузки пациента. Видна по праву study_export.create — рентгенологам и администраторам, которые
 * выгружают исследования для врачей; вкладка «Исследования» (подтверждение для портала, архивы) — отдельно, по своим правам.
 */
final class ExportBlock extends PatientBlock
{
    public function label(): string
    {
        return Yii::t('medadmin', 'Выгрузка для описания');
    }

    public function route(): ?string
    {
        return 'study-export/create';
    }

    /** @param PatientCard $ctx */
    public function render(View $view, object $ctx): string
    {
        $p = $ctx->patient;
        $exports = StudyExport::find()->where(['patient_id' => $p->id])->with(['items'])->orderBy(['id' => SORT_DESC])->limit(20)->all();

        return '<div class="pv-pane d-none" id="pv-export">' . $view->render('@frontend/views/study-export/_list', [
            'patient' => $p, 'pacs' => $ctx->pacs(), 'exports' => $exports, 'recipients' => StudyExportService::recipients((int) Yii::$app->user->id),
        ]) . '</div>';
    }
}
