<?php
// namespace frontend\modules\medadmin\blocks

declare(strict_types=1);

namespace frontend\modules\medadmin\blocks;

use common\models\VideoRecord;
use frontend\modules\medadmin\components\PatientCard;
use Yii;
use yii\web\View;

/** Вкладка «Видео» (модуль video): записи процедур пациента и окно «Додати відео». */
final class VideoBlock extends PatientBlock
{
    /** @var array<int,VideoRecord[]> записи по пациенту (на запрос) */
    private array $records = [];

    public function label(): string
    {
        return Yii::t('medadmin', 'Видео');
    }

    public function route(): ?string
    {
        return 'video/index';
    }

    /** @param PatientCard $ctx */
    public function badge(object $ctx): ?array
    {
        return self::count(count($this->records($ctx)));
    }

    /** @param PatientCard $ctx */
    public function render(View $view, object $ctx): string
    {
        return self::part($view, '_videos', ['patient' => $ctx->patient, 'records' => $this->records($ctx), 'docs' => $ctx->docs(), 'ui' => $ctx->ui()]);
    }

    /** @return VideoRecord[] */
    private function records(PatientCard $ctx): array
    {
        $id = (int) $ctx->patient->id;

        return $this->records[$id] ??= VideoRecord::alive()->andWhere(['patient_id' => $id])->with(['doctor', 'source', 'workplace', 'creator'])
            ->orderBy(['recorded_at' => SORT_DESC, 'id' => SORT_DESC])->all();
    }
}
