<?php
// namespace backend\views\module

use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var common\modules\AppModule $module */
/** @var bool $enabled */
?>
<div class="card mb-3">
    <div class="card-body">
        Шаблоны МИС (колонтитулы, номера страниц, тип документа), правила автозабора и публикации, журнал —
        <?= Html::a('Интеграции → Документы из МИС', ['/misdoc/index'], ['class' => 'btn btn-sm btn-outline-primary']) ?>.
        Воркер автозабора — <code>misdoc-sync</code> (включить: <code>systemctl enable --now &lt;проект&gt;-worker@misdoc-sync</code>).
    </div>
</div>
