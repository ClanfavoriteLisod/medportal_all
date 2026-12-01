<?php
// namespace frontend\views\layouts

use yii\helpers\Html;
use yii\helpers\Url;
use yii\widgets\Breadcrumbs;

/** @var yii\web\View $this */
/** @var string $content */

\frontend\assets\AppAsset::register($this);

$route = Yii::$app->controller->action->uniqueId; // полный маршрут с модулем: medadmin/patient/index

// Тема интерфейса — из профиля пользователя (БД), см. User::currentTheme().
// Ставится сервером прямо в <html>, поэтому страница приходит сразу в нужной
// теме: без мигания светлой и без зависимости от JS/localStorage.
$theme = \common\models\User::currentTheme();
$isDark = $theme === \common\models\UserProfile::THEME_DARK;

/** Пункт бокового меню; активный подсвечивается по точному маршруту. */
$navLink = static function (string $label, string $url, string $exactRoute) use ($route): string {
    return Html::a(
        Html::encode($label),
        Url::to([$url]),
        ['class' => 'fe-side-link' . ($route === $exactRoute ? ' active' : '')]
    );
};

$this->beginPage();
?>
<!DOCTYPE html>
<html lang="<?= Yii::$app->language ?>" data-bs-theme="<?= Html::encode($theme) ?>">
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
        if (localStorage.getItem('feSidebarCollapsed') === '1') {
            document.body.classList.add('fe-collapsed');
        }
    } catch (e) {}
</script>
<?php $this->beginBody() ?>

<div class="fe-topbar">
    <div class="fe-topbar-left">
        <button type="button" class="fe-toggle" id="fe-sidebar-toggle" title="<?= Html::encode(Yii::t('app', 'Свернуть/развернуть меню')) ?>" aria-label="<?= Html::encode(Yii::t('app', 'Меню')) ?>">&#9776;</button>
        <a class="fe-brand" href="<?= Html::encode(Url::to(['/site/index'])) ?>"><?= Html::encode(Yii::$app->name) ?></a>
    </div>
    <div class="fe-user">
        <?php if (Yii::$app->user->can('accessMedadmin')): ?>
            <?php
            \common\components\web\ViewScript::css($this, '@frontend/modules/medadmin/assets/css/bell.css');
            \common\components\web\ViewScript::js($this, '@frontend/modules/medadmin/assets/js/bell.js', ['url' => Url::to(['/medadmin/inbox/count'])]);
            $feBell = \common\models\StaffNotification::unreadCount((int) Yii::$app->user->id);
            ?>
            <a class="fe-bell" href="<?= Html::encode(Url::to(['/medadmin/inbox/index'])) ?>" title="<?= Html::encode(Yii::t('medadmin', 'Уведомления')) ?>" aria-label="<?= Html::encode(Yii::t('medadmin', 'Уведомления')) ?>"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M18 8a6 6 0 0 0-12 0c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.7 21a2 2 0 0 1-3.4 0"/></svg><span class="fe-bell-n" id="fe-bell-n"<?= $feBell > 0 ? '' : ' hidden' ?>><?= $feBell > 99 ? '99+' : $feBell ?></span></a>
            &nbsp;·&nbsp;
        <?php endif; ?>
        <?php if (!Yii::$app->user->isGuest): // тема хранится в профиле — у гостя профиля нет, переключать нечего ?>
            <button type="button" class="fe-theme-toggle" id="fe-theme-toggle"
                    data-url="<?= Html::encode(Url::to(['/site/set-theme'])) ?>"
                    data-label-dark="<?= Html::encode(Yii::t('app', 'Тёмная тема')) ?>"
                    data-label-light="<?= Html::encode(Yii::t('app', 'Светлая тема')) ?>"
                    title="<?= Html::encode($isDark ? Yii::t('app', 'Светлая тема') : Yii::t('app', 'Тёмная тема')) ?>"
                    aria-label="<?= Html::encode($isDark ? Yii::t('app', 'Светлая тема') : Yii::t('app', 'Тёмная тема')) ?>"
                    aria-pressed="<?= $isDark ? 'true' : 'false' ?>">
                <svg class="fe-icon-moon" viewBox="0 0 24 24" aria-hidden="true"><path d="M21 12.8A9 9 0 1 1 11.2 3a7 7 0 0 0 9.8 9.8z"/></svg>
                <svg class="fe-icon-sun" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="4.5"/><path d="M12 1.8v3M12 19.2v3M1.8 12h3M19.2 12h3M4.8 4.8l2.1 2.1M17.1 17.1l2.1 2.1M4.8 19.2l2.1-2.1M17.1 6.9l2.1-2.1" stroke="currentColor" stroke-width="2" stroke-linecap="round" fill="none"/></svg>
            </button>
            &nbsp;·&nbsp;
        <?php endif; ?>
        <?= \common\components\rbac\ViewAs::switcher() ?>
        <style>
            .ma-lang { display: inline-flex; gap: .15rem; }
            .ma-lang-item { padding: 0 .35rem; border-radius: 6px; font-size: 12px; text-decoration: none; opacity: .65; color: inherit; }
            .ma-lang-item:hover { opacity: 1; }
            .ma-lang-item.active { opacity: 1; font-weight: 600; color: var(--fe-accent-dark, #1f7a4d); background: rgba(31, 122, 77, .16); }
        </style>
        <span class="ma-lang">
        <?php foreach (\common\models\User::availableLanguages() as $langCode => $langLabel): ?>
            <?= Html::a(Html::encode(strtoupper(substr($langCode, 0, 2))), ['/site/set-language', 'lang' => $langCode], ['title' => $langLabel, 'class' => 'ma-lang-item' . ($langCode === Yii::$app->language ? ' active' : '')]) ?>
        <?php endforeach; ?>
        </span>
        <?php if (!Yii::$app->user->isGuest): ?>
            &nbsp;·&nbsp;<?= Html::encode(Yii::$app->user->identity->displayName) ?>
            &nbsp;·&nbsp;<?= Html::a(Yii::t('app', 'Выйти'), ['/site/logout'], ['data-method' => 'post']) ?>
        <?php endif; ?>
    </div>
</div>

<nav class="fe-sidebar" id="fe-sidebar">
    <div class="fe-side-title"><?= Yii::t('app', 'Разделы') ?></div>
    <?php if (!Yii::$app->user->can('accessMedadmin')): ?>
    <?= $navLink(Yii::t('app', 'Главная'), '/site/index', 'site/index') ?>
    <?php endif; ?>
    <?php foreach (\common\components\menu\MedadminMenu::items() as $menuItem): ?>
    <?= $navLink($menuItem['label'], '/' . $menuItem['route'], $menuItem['route']) ?>
    <?php endforeach; ?>
    <?php /* Разделы проекта добавляются сюда: $navLink(подпись, '/контроллер/действие', 'контроллер/действие'). */ ?>
</nav>

<main class="fe-main">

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

    <div class="fe-content-card">
        <?= $content ?>
    </div>

    <footer class="text-center text-muted py-4 mt-4" style="font-size: 12px;">
        <?= Html::encode(Yii::$app->name) ?>
    </footer>
</main>

<?php
$this->registerJs(<<<JS
document.getElementById('fe-sidebar-toggle').addEventListener('click', function () {
    if (window.matchMedia('(max-width: 767.98px)').matches) {
        // на узком экране меню выезжает поверх контента
        document.body.classList.toggle('fe-open');
        return;
    }
    var collapsed = document.body.classList.toggle('fe-collapsed');
    try { localStorage.setItem('feSidebarCollapsed', collapsed ? '1' : '0'); } catch (e) {}
});

// --- тёмная тема: выбор хранится в профиле пользователя (БД) ---
// Сервер уже отдал страницу в нужной теме (<html data-bs-theme>), здесь только
// переключение: сразу на экране + сохранение в профиль запросом на сервер.
(function () {
    var root = document.documentElement;
    var button = document.getElementById('fe-theme-toggle');

    function currentTheme() {
        return root.getAttribute('data-bs-theme') === 'dark' ? 'dark' : 'light';
    }

    // подпись кнопки — то, во что она переключит
    function syncButton() {
        if (!button) { return; }
        var dark = currentTheme() === 'dark';
        var label = dark ? button.dataset.labelLight : button.dataset.labelDark;
        button.title = label;
        button.setAttribute('aria-label', label);
        button.setAttribute('aria-pressed', dark ? 'true' : 'false');
    }

    function applyTheme(theme) {
        root.setAttribute('data-bs-theme', theme);
        syncButton();
    }

    // POST в профиль с CSRF-токеном. Не JSON в ответе (например, страница входа
    // после истёкшей сессии) или не 2xx — значит, не сохранилось.
    function saveTheme(theme) {
        var token = document.querySelector('meta[name="csrf-token"]');
        var param = document.querySelector('meta[name="csrf-param"]');
        var body = new URLSearchParams();
        body.set('theme', theme);
        if (token && param) { body.set(param.content, token.content); }

        return fetch(button.dataset.url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-Token': token ? token.content : '' },
            body: body
        }).then(function (response) {
            var type = response.headers.get('Content-Type') || '';
            if (!response.ok || type.indexOf('application/json') === -1) {
                throw new Error('Theme was not saved (HTTP ' + response.status + ')');
            }
        });
    }

    if (button) {
        button.addEventListener('click', function () {
            var previous = currentTheme();
            var next = previous === 'dark' ? 'light' : 'dark';

            applyTheme(next);               // мгновенно, не дожидаясь сервера
            button.disabled = true;         // пока идёт сохранение — повторные клики не нужны
            saveTheme(next)
                .catch(function (error) {
                    applyTheme(previous);   // не сохранилось — не показываем то, чего в профиле нет
                    console.error(error);
                })
                .finally(function () { button.disabled = false; });
        });
    }
    syncButton();

    // печать всегда светлая (белая бумага, ч/б принтер), даже при тёмной теме;
    // выбранная тема возвращается сразу после печати (в профиле она не менялась)
    var themeBeforePrint = null;
    window.addEventListener('beforeprint', function () {
        themeBeforePrint = currentTheme();
        root.setAttribute('data-bs-theme', 'light');
    });
    window.addEventListener('afterprint', function () {
        if (themeBeforePrint) { root.setAttribute('data-bs-theme', themeBeforePrint); }
        themeBeforePrint = null;
        syncButton();
    });
})();
JS);
?>
<?php $this->endBody() ?>
</body>
</html>
<?php $this->endPage() ?>
