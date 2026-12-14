<?php
// namespace backend\views\medadmin-personal

use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var array<int,string> $admins мед.администраторы (группы с правом accessMedadmin): id => «ФИО (логин)» */
/** @var int[] $personal id помеченных как личные */
/** @var array<int,string> $candidates учётки группы medadmin, не помеченные личными: id => «ФИО (логин)» */
/** @var int[] $helpers id отмеченных помощниками */
/** @var array<int,string> $helperNames отмеченные помощники: id => «ФИО (логин)» */
/** @var array<int,string> $personalNames личные мед.администраторы: id => ФИО */
/** @var array<int,int[]> $links id администратора => id его помощников */

$this->title = 'Личные мед.администраторы';
$this->params['breadcrumbs'][] = $this->title;
?>
<div class="medadmin-personal-index">

    <h1><?= Html::encode($this->title) ?></h1>
    <p class="text-muted">
        В группе каталога бывают и общие учётки (отделение, кабинет). Личные (список ниже) попадают в список «Администратор»
        фильтра пациентов. Новые учётки (в том числе импортом из LDAP) в список не попадают сами.
    </p>

    <?php if (Yii::$app->session->hasFlash('success')): ?>
        <div class="alert alert-success"><?= Html::encode(Yii::$app->session->getFlash('success')) ?></div>
    <?php endif; ?>

    <?php $listSlots = \common\components\lists\Lists::slots('staff'); ?>
    <?php if ($listSlots !== []): ?>
        <div class="card mb-3"><div class="card-body">
            <p class="small text-muted mb-2">Кто личный администратор и кто помощник — списки модуля «Списки» (выберите или создайте; правка — «изменить»).
                Не выбран — никого.</p>
            <?= $this->render('@backend/views/lists/_slots', ['slots' => $listSlots, 'scope' => '', 'form' => true]) ?>
            <div class="row g-3 mt-1 small">
                <div class="col-md-6"><b>Личные сейчас:</b> <?= $personalNames !== [] ? Html::encode(implode(', ', $personalNames)) : '<span class="text-muted">нет</span>' ?></div>
                <div class="col-md-6"><b>Помощники сейчас:</b> <?= $helperNames !== [] ? Html::encode(implode(', ', $helperNames)) : '<span class="text-muted">нет</span>' ?></div>
            </div>
        </div></div>
    <?php endif; ?>

    <h2 class="h4 mt-4">Закрепление помощников за администраторами</h2>
    <p class="text-muted">
        У каждого личного мед.администратора отметьте его помощников (у помощника может быть несколько администраторов). Помощник видит пациентов своих
        администраторов в списке «Мои», а уведомления по пациентам приходят и администратору, и его помощникам.
    </p>
    <?= Html::beginForm(['assistants'], 'post') ?>
    <div class="card mb-3">
        <div class="card-body">
            <?php foreach ($personalNames as $adminId => $adminName): ?>
                <div class="row g-2 mb-3 pb-3 border-bottom">
                    <div class="col-md-3"><strong><?= Html::encode($adminName) ?></strong></div>
                    <div class="col-md-9">
                        <?php foreach ($helperNames as $hid => $hlabel): ?>
                            <label class="form-check form-check-inline"><?= Html::checkbox('links[' . $adminId . '][]', in_array($hid, $links[$adminId] ?? [], true), ['value' => $hid, 'class' => 'form-check-input']) ?> <?= Html::encode($hlabel) ?></label>
                        <?php endforeach; ?>
                        <?php if ($helperNames === []): ?><span class="text-muted">Сначала отметьте помощников выше.</span><?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
            <?php if ($personalNames === []): ?><div class="text-muted">Нет личных мед.администраторов (отметьте их в первом списке).</div><?php endif; ?>
        </div>
    </div>
    <?php if ($personalNames !== [] && $helperNames !== []): ?><?= Html::submitButton('Сохранить закрепление', ['class' => 'btn btn-primary']) ?><?php endif; ?>
    <?= Html::endForm() ?>
</div>
