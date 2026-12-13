<?php
// namespace frontend\blocks

declare(strict_types=1);

namespace frontend\blocks;

use frontend\components\PatientCard;
use Yii;
use yii\web\View;

/**
 * Вкладка «Исследования» (модуль study). Рентгенологу (может выгружать для описания, но не решает по исследованиям пациента — study.decide)
 * вкладка своя: компактная таблица исследований с галочками для выгрузки (study-export/_list.php).
 */
final class StudiesBlock extends PatientBlock
{
    public function label(): string
    {
        return Yii::t('medadmin', 'Исследования');
    }

    public function route(): ?string
    {
        return 'patient/study-block';
    }

    /** @param PatientCard $ctx */
    public function badge(object $ctx): ?array
    {
        return self::count(count($ctx->pacs()['studies'] ?? []));
    }

    /** Вид для рентгенолога: выгрузка для описания есть, решений по исследованиям пациента нет. */
    public static function exportView(): bool
    {
        return !\frontend\components\Cabinet::can('study/study-decision') && \frontend\components\Cabinet::can('study-export/create');
    }

    /** @param PatientCard $ctx */
    public function render(View $view, object $ctx): string
    {
        if (self::exportView()) {
            $p = $ctx->patient;
            $exports = \common\models\StudyExport::find()->where(['patient_id' => $p->id])->with(['items'])->orderBy(['id' => SORT_DESC])->limit(20)->all();

            return '<div class="pv-pane d-none" id="pv-studies">' . $view->render('@frontend/views/study-export/_list', [
                'patient' => $p, 'pacs' => $ctx->pacs(), 'exports' => $exports,
                'recipients' => \common\components\export\StudyExportService::recipients((int) Yii::$app->user->id),
            ]) . '</div>';
        }
        return self::part($view, '_studies', ['avail' => $ctx->avail(), 'delivery' => $ctx->delivery(), 'docs' => $ctx->docs(), 'events' => $ctx->events(),
            'pacs' => $ctx->pacs(), 'patient' => $ctx->patient, 'studyLabels' => $ctx->studyLabels(), 'ui' => $ctx->ui()]);
    }
}
