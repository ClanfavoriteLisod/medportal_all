<?php

namespace console\controllers;

use common\components\misdoc\MisDocPdf;
use common\components\misdoc\MisDocService;
use common\components\misdoc\MisDocSources;
use common\components\misdoc\MisDocSync;
use common\models\Branch;
use yii\console\Controller;
use yii\console\ExitCode;

/**
 * Документы из МИС (spec/MIS-DOCS.md):
 *   php yii misdoc/render 1 741069 [файл.pdf]   # документ МИС подразделения 1 → PDF «как на почту» (сверка с письмом МИС)
 *   php yii misdoc/templates 1                  # шаблоны МИС: что МИС ставит в письмо (колонтитулы, номера, представление)
 *   php yii misdoc/sync [1]                     # один проход автозабора (без настройки misdoc.auto)
 *   php yii misdoc/fonts 1 741069               # каких шрифтов документа нет среди шрифтов модуля
 */
class MisdocController extends Controller
{
    public function actionRender(int $branchId, int $docId, string $file = ''): int
    {
        $r = MisDocService::render($this->branch($branchId), $docId);
        $file = $file !== '' ? $file : MisDocPdf::fileName('', (string) $r['meta']['title'], $docId);
        file_put_contents($file, $r['pdf']);
        $this->stdout($file . ' (' . strlen($r['pdf']) . " байт)\n" . $r['layout']->summary(MisDocSources::for($this->branch($branchId))->parts()) . "\n");
        foreach ($r['warnings'] as $w) {
            $this->stdout('внимание: ' . $w . "\n");
        }

        return ExitCode::OK;
    }

    public function actionTemplates(int $branchId): int
    {
        $src = MisDocSources::for($this->branch($branchId));
        $parts = $src->parts();
        foreach ($src->templates() as $id => $t) {
            if (!$t['can_create']) {
                continue;
            }
            $this->stdout(sprintf("%d %s [%s] — %s\n", $id, $t['name'], $t['kind'], $t['version_id'] ? $src->layout($t['version_id'])->summary($parts) : 'нет версии'));
        }

        return ExitCode::OK;
    }

    public function actionSync(?int $branchId = null): int
    {
        foreach ($branchId !== null ? [$this->branch($branchId)] : MisDocSources::branches() as $b) {
            $this->stdout($b->name . ': обработано ' . MisDocSync::run($b) . "\n");
        }

        return ExitCode::OK;
    }

    public function actionFonts(int $branchId, int $docId): int
    {
        $d = MisDocSources::for($this->branch($branchId))->document($docId);
        $missing = $d === null ? [] : MisDocPdf::missingFonts($d['html']);
        $this->stdout($missing === [] ? "все шрифты есть\n" : 'нет: ' . implode(', ', $missing) . "\n");

        return ExitCode::OK;
    }

    private function branch(int $id): Branch
    {
        $b = Branch::findOne($id);
        if ($b === null || !MisDocSources::supports($b)) {
            throw new \yii\console\Exception("Подразделение {$id} не найдено или его МИС не поддерживается.");
        }

        return $b;
    }
}
