<?php
// namespace backend\views\module

use common\components\ldap\LdapConfig;
use common\components\security\SecretBox;
use common\components\security\SystemSecret;
use yii\helpers\Html;

/** Блок модуля «AD / LDAP» на его странице: откуда сейчас вход, пароль служебной учётки, проверка настроек. */
/** @var yii\web\View $this */
/** @var common\modules\AppModule $module */
/** @var bool $enabled */

$source = LdapConfig::source();
$active = Yii::$app->has('ldap') ? Yii::$app->get('ldap') : null;
$hasFile = LdapConfig::fileDefinition() !== null;
$hasPassword = SystemSecret::has(LdapConfig::SECRET);
$test = Yii::$app->session->getFlash('ldapTest');
?>
<div class="card mb-3" id="ldap-check">
    <div class="card-header fw-semibold">Вход через домен сейчас</div>
    <div class="card-body">
        <p class="mb-2">
            Настройки берутся <?= $source === 'db' ? '<b>с этой страницы</b>' : '<b>из файла конфигурации сервера</b> (секция ldap в common/config/main-components.php)' ?>.
            Вход через домен: <?= $active !== null && $active->enabled ? '<span class="text-success">включён</span>, сервер ' . Html::encode($active->host) : '<span class="text-muted">выключен</span>' ?>.
            <?= $active !== null && $active->enabled && $active->ssoEnabled ? 'Вход без пароля (SSO) включён.' : '' ?>
        </p>
        <?php if ($source === 'db' && $hasFile): ?>
            <div class="alert alert-warning small mb-2">В файле конфигурации осталась секция <code>ldap</code> (с паролем служебной учётки). Она больше не используется — удалите её из файла.</div>
        <?php elseif ($source === 'file' && !$hasFile): ?>
            <div class="alert alert-secondary small mb-2">В файле секции <code>ldap</code> нет: заполните настройки ниже, проверьте и переключите «Откуда брать настройки» на «с этой страницы».</div>
        <?php endif; ?>
        <p class="small text-muted mb-0">
            Соответствие групп каталога ролям — в <?= Html::a('«Группах доступа»', ['/access-group/index']) ?>.
            Локальные учётки (admin) входят всегда. Если настройки с ошибкой, вход через домен выключается сам, причина — в журнале (категория ldap).
        </p>
    </div>
</div>

<div class="card mb-3">
    <div class="card-header fw-semibold">Пароль служебной учётки</div>
    <div class="card-body">
        <?= Html::beginForm(['/ldap/password'], 'post', ['class' => 'd-flex gap-2 align-items-center']) ?>
        <?= Html::passwordInput('password', $hasPassword ? SecretBox::MASK : '', ['class' => 'form-control', 'style' => 'max-width:20rem', 'autocomplete' => 'new-password']) ?>
        <?= Html::submitButton('Сохранить', ['class' => 'btn btn-primary']) ?>
        <?php if ($hasPassword): ?>
            <?= Html::submitButton('Удалить', ['class' => 'btn btn-outline-danger', 'name' => 'clear', 'value' => '1', 'data-confirm' => 'Удалить пароль служебной учётки?']) ?>
        <?php endif; ?>
        <?= Html::endForm() ?>
        <div class="form-text"><?= $hasPassword ? 'Пароль сохранён (зашифрован). Чтобы сменить — введите новый.' : 'Пароль не задан.' ?></div>
    </div>
</div>

<div class="card mb-3">
    <div class="card-header fw-semibold">Проверить настройки с этой страницы</div>
    <div class="card-body">
        <p class="small text-muted">Проверяются сохранённые настройки этой страницы, даже если сейчас вход идёт по файлу или выключен. Без логина — только подключение служебной учёткой.</p>
        <?= Html::beginForm(['/ldap/test'], 'post', ['class' => 'row g-2 align-items-end']) ?>
        <div class="col-md-4">
            <label class="form-label">Логин сотрудника (необязательно)</label>
            <?= Html::textInput('login', $test['login'] ?? '', ['class' => 'form-control', 'autocomplete' => 'off']) ?>
        </div>
        <div class="col-md-4">
            <label class="form-label">Пароль (необязательно)</label>
            <?= Html::passwordInput('password', '', ['class' => 'form-control', 'autocomplete' => 'new-password']) ?>
        </div>
        <div class="col-md-2"><?= Html::submitButton('Проверить', ['class' => 'btn btn-outline-primary w-100']) ?></div>
        <?= Html::endForm() ?>
        <?php if (is_array($test)): ?>
            <div class="alert alert-<?= $test['ok'] ? 'success' : 'danger' ?> mt-3 mb-0 small text-break">
                <?php foreach ($test['lines'] as $line): ?><div><?= Html::encode($line) ?></div><?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</div>
