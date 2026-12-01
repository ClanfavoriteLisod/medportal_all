<?php
// namespace backend\views\layouts

use yii\helpers\Html;
use yii\helpers\Url;
use yii\widgets\Breadcrumbs;

/** @var yii\web\View $this */
/** @var string $content */

\backend\assets\AppAsset::register($this);

$route = Yii::$app->controller->id . '/' . Yii::$app->controller->action->id;

/** Пункт бокового меню: активен только при точном совпадении маршрута. */
$navLink = static function (string $label, string $url, string $exactRoute) use ($route) {
    return Html::a(
        Html::encode($label),
        Url::to([$url]),
        ['class' => 'adm-sidebar-link' . ($exactRoute === $route ? ' active' : '')]
    );
};

$this->beginPage();
?>
<!DOCTYPE html>
<html lang="<?= Yii::$app->language ?>">
<head>
    <meta charset="<?= Yii::$app->charset ?>">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?= Html::csrfMetaTags() ?>
    <title><?= Html::encode($this->title ? $this->title . ' — ' . Yii::$app->name : Yii::$app->name) ?></title>
    <?php $this->head() ?>
</head>
<body>
<script>
    // применяем сохранённое состояние меню сразу, чтобы не мигало при загрузке
    try {
        if (localStorage.getItem('admSidebarCollapsed') === '1') {
            document.body.classList.add('adm-collapsed');
        }
    } catch (e) {}
</script>
<?php $this->beginBody() ?>

<div class="adm-topbar">
    <div class="adm-topbar-left">
        <button type="button" class="adm-toggle" id="adm-sidebar-toggle" title="<?= Html::encode(Yii::t('app', 'Свернуть/развернуть меню')) ?>" aria-label="<?= Html::encode(Yii::t('app', 'Меню')) ?>">&#9776;</button>
        <a class="adm-topbar-brand" href="<?= Html::encode(Url::to(['/dashboard/index'])) ?>"><?= Html::encode(Yii::$app->name) ?></a>
    </div>
    <div class="adm-topbar-right">
        <?= Yii::$app->formatter->asDatetime('now', 'php:d.m.Y H:i') ?>
        &nbsp;·&nbsp;
        <?php foreach (\common\models\User::availableLanguages() as $langCode => $langLabel): ?>
            <?php if ($langCode === Yii::$app->language): ?>
                <strong><?= Html::encode(substr($langCode, 0, 2)) ?></strong>
            <?php else: ?>
                <?= Html::a(Html::encode(substr($langCode, 0, 2)), ['/site/set-language', 'lang' => $langCode], ['title' => $langLabel, 'class' => 'text-muted']) ?>
            <?php endif; ?>
        <?php endforeach; ?>
        <?php if (!Yii::$app->user->isGuest): ?>
            &nbsp;·&nbsp;<?= Html::encode(Yii::$app->user->identity->displayName) ?>
            &nbsp;·&nbsp;<?= Html::a(Yii::t('app', 'Выйти'), ['/site/logout'], ['data-method' => 'post']) ?>
        <?php endif; ?>
    </div>
</div>

<div class="adm-sidebar">

    <div class="adm-sidebar-section">
        <div class="adm-sidebar-title"><?= Yii::t('app', 'Панель') ?></div>
        <?= $navLink(Yii::t('app', 'Дашборд'), '/dashboard/index', 'dashboard/index') ?>
    </div>

    <?php /* Разделы проекта добавляются сюда — по одному <div class="adm-sidebar-section"> на раздел, ссылки через $navLink(). */ ?>

    <div class="adm-sidebar-section">
        <div class="adm-sidebar-title"><?= Yii::t('app', 'Администрирование') ?></div>
        <?= $navLink(Yii::t('app', 'Пользователи'), '/user/index', 'user/index') ?>
        <?= $navLink(Yii::t('app', 'Роли'), '/role/index', 'role/index') ?>
        <?= $navLink(Yii::t('app', 'Права'), '/permission/index', 'permission/index') ?>
        <?= $navLink(Yii::t('app', 'Журнал аудита'), '/audit-log/index', 'audit-log/index') ?>
    </div>

</div>

<div class="adm-content-wrap">
    <div class="adm-content">

        <?= Breadcrumbs::widget([
            'links' => $this->params['breadcrumbs'] ?? [],
            'itemTemplate' => "<li class=\"breadcrumb-item\">{link}</li>\n",
            'activeItemTemplate' => "<li class=\"breadcrumb-item active\" aria-current=\"page\">{link}</li>\n",
        ]) ?>

        <?php foreach (['success', 'error', 'warning', 'info'] as $flashType): ?>
            <?php if (Yii::$app->session->hasFlash($flashType)): ?>
                <div class="alert alert-<?= $flashType === 'error' ? 'danger' : $flashType ?> alert-dismissible" role="alert">
                    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                    <?= Html::encode(Yii::$app->session->getFlash($flashType)) ?>
                </div>
            <?php endif; ?>
        <?php endforeach; ?>

        <div class="adm-content-card">
            <?= $content ?>
        </div>

    </div>
</div>

<?php
$this->registerJs(<<<JS
document.getElementById('adm-sidebar-toggle').addEventListener('click', function () {
    if (window.matchMedia('(max-width: 767.98px)').matches) {
        // на узком экране меню выезжает поверх контента
        document.body.classList.toggle('adm-open');
        return;
    }
    var collapsed = document.body.classList.toggle('adm-collapsed');
    try { localStorage.setItem('admSidebarCollapsed', collapsed ? '1' : '0'); } catch (e) {}
});
JS);
?>
<?php $this->endBody() ?>
</body>
</html>
<?php $this->endPage() ?>
