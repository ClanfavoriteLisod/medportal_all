<?php
// namespace frontend\modules\medadmin\views\patient

use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var int|null $lockedUntil до какого времени вход пациента заблокирован (null — не заблокирован) */
/** @var common\models\Patient $patient */
/** @var array $pacs исследования PACS (число серий и снимков в ссылках клиники) */
/** @var common\models\PortalShare[] $shares ссылки на исследования, которыми пациент поделился */
?>
    <div class="pv-pane d-none" id="pv-portal">
    <?php $cab = $patient->cabinet; ?>
    <?php if ($cab === null): ?>
        <div class="card ma-intro mb-3"><div class="card-body">
            <h2 class="h6"><?= Yii::t('medadmin', 'Кабинет на портале') ?></h2>
            <?php $flags = \common\models\CabinetPatient::findOne($patient->id); $canManage = \frontend\modules\medadmin\Module::can('cabinet/cabinet-register'); ?>
            <?php if (!$flags?->isRefused() && !$flags?->wasDeleted()): ?>
            <p class="mb-2 small text-muted"><?= Yii::t('medadmin', 'Кабинет не зарегистрирован. Он создаётся сам при первой публикации пациенту (исследование, документ, видео) — с адресами для писем из МИС и ссылкой для входа; телефон-логин и пароль выдаёт сотрудник. Ссылки на отдельные исследования (в блоке исследования) работают и без кабинета.') ?></p>
            <?php endif; ?>
            <?php if ($flags?->isRefused()): ?>
                <div class="alert alert-danger py-2 small mb-2"><?= Yii::t('medadmin', 'Пациент против портала (отмечено {date}{by}){note}: кабинет сам не создаётся.', [
                    'date' => Yii::$app->formatter->asDatetime((int) $flags->refused_at, 'php:d.m.Y H:i'),
                    'by' => $flags->refused_by ? ', ' . Html::encode(\common\models\User::findOne($flags->refused_by)?->getDisplayName() ?? '') : '',
                    'note' => $flags->refused_note !== null ? ': «' . Html::encode($flags->refused_note) . '»' : '',
                ]) ?></div>
            <?php elseif ($flags?->wasDeleted()): ?>
                <div class="alert alert-warning py-2 small mb-2"><?= Yii::t('medadmin', 'Кабинет удалён {date}: заново сам не создаётся. Создать заново?', ['date' => Yii::$app->formatter->asDatetime((int) $flags->deleted_at, 'php:d.m.Y H:i')]) ?></div>
            <?php endif; ?>
            <?php if ($canManage): ?>
            <div class="d-flex flex-wrap gap-2 align-items-start">
                <?= Html::beginForm(['cabinet/cabinet-register', 'id' => $patient->id], 'post') ?>
                <?= Html::submitButton($flags?->wasDeleted() && !$flags->isRefused() ? Yii::t('medadmin', 'Создать кабинет заново') : Yii::t('medadmin', 'Создать кабинет'), ['class' => 'btn btn-primary', 'data-confirm' => $flags?->isRefused() ? Yii::t('medadmin', 'Пациент против портала. Всё равно создать кабинет? Отметка «против портала» будет снята.') : null]) ?>
                <?= Html::endForm() ?>
                <?= Html::beginForm(['cabinet/cabinet-refuse', 'id' => $patient->id], 'post', ['class' => 'd-flex gap-2']) ?>
                <?php if ($flags?->isRefused()): ?>
                    <?= Html::hiddenInput('refused', 0) ?>
                    <?= Html::submitButton(Yii::t('medadmin', 'Снять отметку «против портала»'), ['class' => 'btn btn-outline-secondary']) ?>
                <?php else: ?>
                    <?= Html::hiddenInput('refused', 1) ?>
                    <?= Html::textInput('note', '', ['class' => 'form-control', 'maxlength' => 255, 'placeholder' => Yii::t('medadmin', 'причина (необязательно)'), 'style' => 'max-width:16rem']) ?>
                    <?= Html::submitButton(Yii::t('medadmin', 'Пациент против портала'), ['class' => 'btn btn-outline-danger text-nowrap', 'data-confirm' => Yii::t('medadmin', 'Отметить, что пациент категорически против портала? Кабинет не будет создаваться сам.')]) ?>
                <?php endif; ?>
                <?= Html::endForm() ?>
            </div>
            <?php endif; ?>
        </div></div>
    <?php else: ?>
    <?php $linkKey = $cab->linkKey(); $portal = \common\models\PortalServer::current(); ?>

    <div class="card mb-3"><div class="card-body"><div class="row g-3">
<?= $this->render('_portal-cabinet', ['cab' => $cab, 'patient' => $patient]) ?>
<?= $this->render('_portal-contacts', ['cab' => $cab, 'patient' => $patient]) ?>
<?= $this->render('_portal-login', ['cab' => $cab, 'linkKey' => $linkKey, 'patient' => $patient, 'portal' => $portal, 'lockedUntil' => $lockedUntil]) ?>
    </div></div></div>

    <?php /* 3) посилання на дослідження: видані клінікою і ті, якими пацієнт поділився */ ?>
<?= $this->render('_portal-shares', ['patient' => $patient, 'portal' => $portal, 'shares' => $shares, 'pacs' => $pacs]) ?>
    <?php endif; ?>
<?= $cab === null ? $this->render('_portal-shares', ['patient' => $patient, 'portal' => \common\models\PortalServer::current(), 'shares' => $shares, 'pacs' => $pacs]) : '' ?>
    </div>
