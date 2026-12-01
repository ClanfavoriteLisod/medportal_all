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

    
    <div class="adm-sidebar-section">
        <div class="adm-sidebar-title"><?= Yii::t('app', 'Система') ?></div>
        <?= $navLink(Yii::t('app', 'Настройки системы'), '/setting/index', 'setting/index') ?>
        <?= $navLink(Yii::t('app', 'Модули'), '/module/index', 'module/index') ?>
        <?= $navLink(Yii::t('app', 'Группы доступа'), '/access-group/index', 'access-group/index') ?>
        <?= $navLink(Yii::t('app', 'Права пользователей'), '/user-access/index', 'user-access/index') ?>
        <?= $navLink(Yii::t('app', 'Оформление портала'), '/branding/index', 'branding/index') ?>
        <?= $navLink(Yii::t('app', 'Хранилище'), '/storage/index', 'storage/index') ?>
    </div>
    <div class="adm-sidebar-section">
        <div class="adm-sidebar-title"><?= Yii::t('app', 'Клиника') ?></div>
        <?= $navLink(Yii::t('app', 'Подразделения'), '/branch/index', 'branch/index') ?>
        <?= $navLink(Yii::t('app', 'Пользователи МИС'), '/mis-user/index', 'mis-user/index') ?>
        <?= $navLink(Yii::t('app', 'Идентификаторы в МИС'), '/staff-identifier/index', 'staff-identifier/index') ?>
        <?= $navLink(Yii::t('app', 'Личные мед.администраторы'), '/medadmin-personal/index', 'medadmin-personal/index') ?>
    </div>
    <div class="adm-sidebar-section">
        <div class="adm-sidebar-title"><?= Yii::t('app', 'Интеграции') ?></div>
        <?= $navLink(Yii::t('app', 'PACS'), '/pacs/index', 'pacs/index') ?>
        <?= $navLink(Yii::t('app', 'Портал пациента'), '/portal/index', 'portal/index') ?>
    </div>
    <div class="adm-sidebar-section">
        <div class="adm-sidebar-title"><?= Yii::t('app', 'Мониторинг') ?></div>
        <?= $navLink(Yii::t('app', 'Воркеры и очереди'), '/worker-status/index', 'worker-status/index') ?>
        <?= $navLink(Yii::t('app', 'Уведомления') . (($staffN = \common\models\StaffNotification::unreadCount((int) Yii::$app->user->id)) > 0 ? ' (' . $staffN . ')' : ''), '/staff-notice/index', 'staff-notice/index') ?>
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
<?php
$this->registerCss(<<<'CSS'
body:not(.adm-collapsed) .adm-sidebar-title { cursor: pointer; user-select: none; display: flex; justify-content: space-between; align-items: center; }
body:not(.adm-collapsed) .adm-sidebar-title::after { content: ''; width: .45rem; height: .45rem; border: solid currentColor; border-width: 0 2px 2px 0; transform: rotate(45deg); transition: transform .15s; opacity: .7; margin-right: .25rem; }
body:not(.adm-collapsed) .adm-sidebar-section.adm-closed .adm-sidebar-title::after { transform: rotate(-45deg); }
body:not(.adm-collapsed) .adm-sidebar-section.adm-closed .adm-sidebar-link { display: none; }
CSS);
$this->registerJs(<<<'JS'
(function () {
    var secs = document.querySelectorAll('.adm-sidebar-section');
    var open = null;
    try { open = JSON.parse(localStorage.getItem('admSidebarOpen')); } catch (e) {}
    function save() {
        var o = [];
        secs.forEach(function (s) { if (!s.classList.contains('adm-closed')) { o.push(s.querySelector('.adm-sidebar-title').textContent.trim()); } });
        try { localStorage.setItem('admSidebarOpen', JSON.stringify(o)); } catch (e) {}
    }
    secs.forEach(function (s) {
        var t = s.querySelector('.adm-sidebar-title');
        if (!t) { return; }
        var keep = s.querySelector('.adm-sidebar-link.active') !== null || (Array.isArray(open) && open.indexOf(t.textContent.trim()) !== -1);
        if (!keep) { s.classList.add('adm-closed'); }
        t.addEventListener('click', function () { s.classList.toggle('adm-closed'); save(); });
    });
})();
JS);
?>
<?php $this->endBody() ?>
</body>
</html>
<?php $this->endPage() ?>
