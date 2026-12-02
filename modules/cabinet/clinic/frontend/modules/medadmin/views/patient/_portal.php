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
            <p class="mb-2 small text-muted"><?= Yii::t('medadmin', 'Кабинет не зарегистрирован. Подтверждённые исследования уже выгружаются, а для каждого создаётся ссылка для пациента (она в блоке исследования); после регистрации кабинета они появятся в нём. После регистрации можно внести телефон (необязательный: он же логин для входа по паролю и номер для SMS) и выдать пароль или ссылку для входа.') ?></p>
            <?php if (\frontend\modules\medadmin\Module::can('cabinet/cabinet-register')): ?>
            <?= Html::beginForm(['cabinet/cabinet-register', 'id' => $patient->id], 'post') ?>
            <?= Html::submitButton(Yii::t('medadmin', 'Зарегистрировать кабинет'), ['class' => 'btn btn-primary']) ?>
            <?= Html::endForm() ?>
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
