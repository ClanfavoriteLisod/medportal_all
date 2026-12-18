<?php
// namespace backend\views\module

use yii\helpers\Html;

/** Блок страницы модуля «Печать и отправка пациенту»: шаблоны документов (конструктор). */
/** @var yii\web\View $this */
/** @var \Medportal\Core\Modules\AppModule $module */
/** @var bool $enabled */
?>
<div class="card mb-3">
    <div class="card-body d-flex flex-wrap align-items-center gap-2">
        <div class="me-auto">
            <strong>Шаблоны документов</strong>
            <div class="small text-muted">Буклеты, инструкция, письма: конструктор из блоков, типы блоков (код), оформление, версии, перенос между серверами.</div>
        </div>
        <?= Html::a('Шаблоны документов', ['/handout-doc/index'], ['class' => 'btn btn-sm btn-primary']) ?>
        <?= Html::a('Оформление', ['/handout-block/theme'], ['class' => 'btn btn-sm btn-outline-primary']) ?>
        <?= Html::a('Справка', ['/handout-doc/help'], ['class' => 'btn btn-sm btn-outline-secondary']) ?>
    </div>
</div>
