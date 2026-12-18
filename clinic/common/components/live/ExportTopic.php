<?php
// namespace common\components\live

declare(strict_types=1);

namespace common\components\live;

use common\components\export\StudyExportSteps;
use common\components\worker\Steps;
use common\models\StudyExport;
use Medportal\Live\Topic;

/**
 * Тема `export:<ИД выгрузки>` — ход выгрузки для описания по шагам (StudyExportSteps): проценты рисуются на странице сразу,
 * смена состояния (rev) — сигнал перечитать строку выгрузки. Пока выгрузка идёт — хаб следит часто.
 */
final class ExportTopic implements Topic
{
    public function permissions(): array
    {
        return ['study_export.create', 'study_export.view_all'];
    }

    public function valid(string $key): bool
    {
        return preg_match('/^\d{1,10}$/', $key) === 1;
    }

    public function snapshot(array $keys): array
    {
        $out = array_fill_keys($keys, ['data' => null, 'active' => false]);
        foreach (StudyExport::find()->where(['id' => array_map('intval', $keys)])->with(['items'])->all() as $e) {
            $pipe = StudyExportSteps::of($e);
            $out[(string) $e->id] = [
                'data' => [
                    'block' => 'export-' . $e->id,
                    'rev' => md5(json_encode([$e->status, $e->error, $e->mail_status, $e->name, $e->removed_at, array_column($pipe['steps'], 1), array_map(static fn (array $l) => array_column($l, 'state'), StudyExportSteps::perStudy($e))])),
                    'pipeline' => Steps::payload($pipe, StudyExportSteps::error($e)),
                ],
                'active' => StudyExportSteps::active($e),
            ];
        }

        return $out;
    }
}
