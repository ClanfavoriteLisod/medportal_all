<?php
// namespace frontend\modules\patient\views\layouts

use common\components\portal\PatientAuth;
use yii\bootstrap5\BootstrapAsset;
use yii\helpers\Html;
use common\components\web\ViewScript;

/** @var yii\web\View $this */
/** @var string $content */

BootstrapAsset::register($this);
$this->registerCss((string) file_get_contents(__DIR__ . '/portal.css'));
$patient = PatientAuth::current();
$consentPending = $patient !== null && \common\components\portal\Consent::pending((int) $patient->id);
$logo = \common\components\portal\Branding::url();
$phones = array_filter(array_map('trim', explode(',', (string) Yii::$app->settings->get('portal.phones'))));
$route = (string) (Yii::$app->controller->route ?? '');
$nav = [[Yii::t('portal', 'Мои исследования'), '/patient/default/index', 'patient/default'], [Yii::t('portal', 'Мои документы'), '/patient/document/index', 'patient/document']];
if ($patient !== null && (\common\models\Video::hasVisible((int) $patient->id) || str_starts_with($route, 'patient/video'))) { // «Відео» — когда клиника опубликовала хотя бы одно
    $nav[] = [Yii::t('portal', 'Мои видео'), '/patient/video/index', 'patient/video'];
}
if (\frontend\modules\patient\controllers\UploadController::available() || str_starts_with($route, 'patient/upload')) {
    $nav[] = [Yii::t('portal', 'Отправить своё'), '/patient/upload/index', 'patient/upload'];
}
if (class_exists(\frontend\modules\patient\controllers\GuideController::class) && \frontend\modules\patient\controllers\GuideController::available()) { // модуль «Инструкция для пациента»
    $nav[] = [Yii::t('portal', 'Инструкция'), '/patient/guide/index', 'patient/guide'];
}
?>
<?php $this->beginPage() ?>
<!DOCTYPE html>
<html lang="<?= Html::encode(\common\components\i18n\PortalLang::short()) ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <?php $this->registerCsrfMetaTags() ?>
    <title><?= Html::encode($this->title ?: Yii::t('portal', 'Кабинет пациента')) ?> — Lisod</title>
    <?php $this->head() ?>
</head>
<body class="portal">
<?php $this->beginBody() ?>
<div class="portal-wrap">
    <header class="portal-head">
        <a class="portal-brand" href="<?= Html::encode(\yii\helpers\Url::to(['/patient/default/index'])) ?>">
            <?php if ($logo !== null): ?>
                <img src="<?= Html::encode($logo) ?>" alt="Lisod">
            <?php else: ?>
                <span class="brand-mark">LISOD</span><span class="brand-sub"><?= str_replace(' ', '<br>', Html::encode(Yii::t('portal', 'Больница израильской онкологии'))) ?></span>
            <?php endif; ?>
        </a>
        <div class="portal-contacts">
            <?php if ($patient !== null && $patient->admin_phone): ?>
                <div class="admin-contact">
                    <div class="lbl"><?= Yii::t('portal', 'Номер вашего администратора') ?><?= $patient->admin_name ? ' · ' . Html::encode($patient->admin_name) : '' ?></div>
                    <a class="tel" href="tel:<?= Html::encode($patient->admin_phone) ?>"><?= Html::encode($patient->admin_phone) ?></a>
                </div>
            <?php endif; ?>
            <?php if ($phones !== []): ?>
                <div class="clinic-phones"><?= Yii::t('portal', 'Телефоны клиники:') ?> <?php foreach ($phones as $i => $ph): ?><?= $i ? ' · ' : '' ?><span><?= Html::encode($ph) ?></span><?php endforeach; ?></div>
            <?php endif; ?>
        </div>
        <?= $this->render('@frontend/modules/patient/views/layouts/_lang') ?>
    </header>
    <?php if ($patient !== null): ?>
        <nav class="portal-nav" id="portal-nav">
            <button type="button" class="nav-toggle" id="nav-toggle" aria-expanded="false" aria-controls="portal-nav-items"><span class="nav-burger" aria-hidden="true"></span><span><?= Yii::t('portal', 'Меню') ?></span></button>
            <div class="nav-items" id="portal-nav-items">
            <?php foreach ($consentPending ? [] : $nav as [$label, $to, $prefix]): ?>
                <?= Html::a(Html::encode($label), [$to], ['class' => str_starts_with($route, $prefix) ? 'active' : '']) ?>
            <?php endforeach; ?>
            <span class="grow"></span>
            <?php if (!$consentPending): ?>
                <?= Html::a(Yii::t('portal', 'Настройки'), ['/patient/settings/index'], ['class' => (str_starts_with($route, 'patient/settings') || str_starts_with($route, 'patient/auth/change') || str_starts_with($route, 'patient/auth/access')) ? 'active' : '']) ?>
            <?php endif; ?>
            <?= Html::beginForm(['/patient/auth/logout'], 'post') ?><?= Html::submitButton(Yii::t('portal', 'Выйти')) ?><?= Html::endForm() ?>
            </div>
        </nav>
    <?php endif; ?>
    <main class="portal-main">
        <?php foreach (['success', 'danger'] as $type): ?>
            <?php if (Yii::$app->session->hasFlash($type)): ?>
                <div class="alert alert-<?= $type ?>"><?= Html::encode(Yii::$app->session->getFlash($type)) ?></div>
            <?php endif; ?>
        <?php endforeach; ?>
        <?= $content ?>
    </main>
    <footer class="portal-foot">
        <div><?= Yii::t('portal', 'Материалы доступны ограниченное время; если нужного нет — обратитесь к своему администратору.') ?></div>
    </footer>
</div>
<?php ViewScript::js($this, '@frontend/modules/patient/assets/js/nav-toggle.js'); ?>
<?php $this->endBody() ?>
</body>
</html>
<?php $this->endPage() ?>
