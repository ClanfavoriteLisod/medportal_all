<?php
// namespace backend\views\handout-template

use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var array<string,common\components\handout\HandoutTemplate> $templates */

$this->title = 'Шаблоны документов пациенту';
$this->params['breadcrumbs'][] = ['label' => 'Модули', 'url' => ['/module/index']];
$this->params['breadcrumbs'][] = ['label' => 'Печать и отправка пациенту', 'url' => ['/module/view', 'id' => 'handout']];
$this->params['breadcrumbs'][] = 'Шаблоны документов';
?>
<h1 class="h4"><?= Html::encode($this->title) ?></h1>
<?= $this->render('_list', ['templates' => $templates]) ?>
