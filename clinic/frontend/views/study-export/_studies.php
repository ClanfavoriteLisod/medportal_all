<?php
// namespace frontend\views\study_export

use common\components\export\StudyExportSteps;
use yii\helpers\Html;

/** Исследования выгрузки — свёрнутым списком: «2 исследования», по нажатию — список (и документы для врача); у выгрузки задачей — шаги каждого исследования. */

/** @var yii\web\View $this */
/** @var common\models\StudyExport $e */
$items = $e->items;
$per = StudyExportSteps::perStudy($e);
$icon = ['done' => '✓', 'active' => '…', 'error' => '✗', 'skip' => '–', 'wait' => '·'];
$tone = ['done' => 'text-success', 'active' => 'text-primary', 'error' => 'text-danger', 'skip' => 'text-muted', 'wait' => 'text-muted'];
?>
<details class="small" data-keep="export-studies-<?= (int) $e->id ?>">
    <summary><?= Yii::t('medadmin', 'Исследований: {n}', ['n' => count($items)]) ?><?= $e->documents !== [] ? ' · ' . Yii::t('medadmin', 'документов: {n}', ['n' => count($e->documents)]) : '' ?></summary>
    <?php foreach ($items as $it): ?>
        <div><?= Html::encode($it->line()) ?>
            <?php if (isset($per[(string) $it->study_iuid])): ?><span class="ms-1">
                <?php foreach ($per[(string) $it->study_iuid] as $st): ?>
                    <span class="<?= $tone[$st['state']] ?? 'text-muted' ?> text-nowrap me-1"<?= $st['error'] !== null ? ' title="' . Html::encode($st['error']) . '"' : '' ?>><?= Html::encode(mb_strtolower($st['title'])) ?> <?= $st['state'] === 'active' && $st['percent'] !== null ? (int) $st['percent'] . '%' : $icon[$st['state']] ?? '' ?></span>
                <?php endforeach; ?>
            </span><?php endif; ?>
        </div>
    <?php endforeach; ?>
    <?php foreach ($e->documents as $d): ?>
        <div class="text-muted"><i class="bi bi-file-earmark-text me-1"></i><?= Html::encode($d->name) ?></div>
    <?php endforeach; ?>
    <?php if ($e->comment): ?><div class="text-muted fst-italic"><?= Html::encode($e->comment) ?></div><?php endif; ?>
</details>
