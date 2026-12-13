<?php
// namespace frontend\views\study_export

use yii\helpers\Html;

/** Исследования выгрузки — свёрнутым списком: «2 исследования», по нажатию — список. */

/** @var yii\web\View $this */
/** @var common\models\StudyExport $e */
$items = $e->items;
?>
<details class="small">
    <summary><?= Yii::t('medadmin', 'Исследований: {n}', ['n' => count($items)]) ?></summary>
    <?php foreach ($items as $it): ?><div><?= Html::encode($it->line()) ?></div><?php endforeach; ?>
    <?php if ($e->comment): ?><div class="text-muted fst-italic"><?= Html::encode($e->comment) ?></div><?php endif; ?>
</details>
