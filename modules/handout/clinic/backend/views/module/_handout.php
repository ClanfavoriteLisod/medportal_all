<?php
// namespace backend\views\module

use common\components\handout\HandoutTemplates;

/** Блок страницы модуля «Печать и отправка пациенту»: шаблоны документов (редактор с предпросмотром). */
/** @var yii\web\View $this */
/** @var common\modules\AppModule $module */
/** @var bool $enabled */
?>
<div class="card mb-3">
    <div class="card-header"><strong>Шаблоны документов</strong></div>
    <div class="card-body">
        <p class="small text-muted mb-2">Тексты буклетов и инструкции на трёх языках: редактор с панелью разметки и предпросмотром печати и письма. ✎ — текст изменён (не по умолчанию).</p>
        <?= $this->render('/handout-template/_list', ['templates' => HandoutTemplates::all()]) ?>
    </div>
</div>
