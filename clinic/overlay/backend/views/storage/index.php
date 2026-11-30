<?php
// namespace backend\views\storage

use common\components\storage\StorageProfileConfig;
use common\components\storage\StorageRegistry;
use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var common\models\StorageProfile[] $profiles */
/** @var array<string,array{archives:int,documents:int}> $usage код => число записей */
/** @var bool $legacy задан ли прежний компонент `storage` (common/config/storage-local.php) */

$this->title = 'Хранилище';
$this->params['breadcrumbs'][] = $this->title;
$legacyUse = $usage[StorageRegistry::LEGACY] ?? ['archives' => 0, 'documents' => 0];
$hasActive = ['main' => false, 'buffer' => false];
$hasAny = ['main' => false, 'buffer' => false];
foreach ($profiles as $p) {
    $hasAny[$p->purpose] = true;
    $hasActive[$p->purpose] = ($hasActive[$p->purpose] ?? false) || (int) $p->is_active === 1;
}
?>
<div class="storage-index">
    <h1><?= Html::encode($this->title) ?></h1>
    <?php foreach (['success', 'danger'] as $type): ?>
        <?php if (Yii::$app->session->hasFlash($type)): ?>
            <div class="alert alert-<?= $type ?>"><?= Html::encode(Yii::$app->session->getFlash($type)) ?></div>
        <?php endif; ?>
    <?php endforeach; ?>

    <p class="text-muted">
        Куда выгружаются архивы исследований и документы пациентов. <strong>Активный</strong> профиль принимает новые выгрузки. Каждый архив и документ помнит, в какое
        хранилище выгружен, поэтому после смены активного прежние записи продолжают скачиваться, проверяться и удаляться из своих хранилищ. Профиль, к которому
        привязаны записи, удалить нельзя. Секретный ключ хранится зашифрованным и нигде не показывается.
        Профили передаются порталу автоматически (с отдельным ключом портала <em>только на чтение</em>); на самом портале хранилище только показывается.
    </p>
    <p><?= Html::a('Новый профиль', ['create'], ['class' => 'btn btn-primary']) ?></p>

    <?php foreach (StorageProfileConfig::PURPOSES as $purpose => $purposeTitle): ?>
    <h2 class="h5 mt-4"><?= Html::encode($purposeTitle) ?></h2>
    <p class="small text-muted"><?= $purpose === 'main' ? 'Сюда выгружаются архивы исследований и документы пациентов; отсюда пациент их скачивает.' : 'Промежуточное хранилище: сюда пациенты загружают свои файлы через портал (запрос на отправку исследования), затем клиника забирает их. Ключу портала для буфера нужна запись.' ?></p>
    <div class="card mb-3"><div class="card-body p-0">
        <table class="table mb-0 align-middle">
            <thead><tr><th class="ps-3">Профиль</th><th>Где</th><th>Записей</th><th>Состояние</th><th class="pe-3"></th></tr></thead>
            <tbody>
            <?php foreach ($profiles as $p): ?>
                <?php if ($p->purpose !== $purpose) { continue; } ?>
                <?php $u = $usage[$p->code] ?? ['archives' => 0, 'documents' => 0]; ?>
                <tr>
                    <td class="ps-3"><strong><?= Html::encode($p->name) ?></strong><div class="small text-muted"><code><?= Html::encode($p->code) ?></code><?= $p->note ? ' · ' . Html::encode($p->note) : '' ?></div></td>
                    <td class="small">
                        <?= Html::encode(StorageProfileConfig::DRIVERS[$p->driver] ?? $p->driver) ?>
                        <div class="text-muted"><?= in_array($p->driver, ['s3', 'r2'], true) ? Html::encode($p->bucket . ($p->prefix ? ' / ' . $p->prefix : '') . ' · ' . ($p->driver === 'r2' ? 'Cloudflare R2' : ($p->region ?: '—'))) : Html::encode($p->local_root) ?></div>
                    </td>
                    <td class="small"><?= (int) $u['archives'] ?> архивов<br><?= (int) $u['documents'] ?> документов</td>
                    <td><?= (int) $p->is_active === 1 ? '<span class="badge text-bg-success">' . ($purpose === 'buffer' ? 'активный буфер: сюда идут отправки пациентов' : 'активное: сюда идут новые выгрузки') . '</span>' : '<span class="badge text-bg-secondary">' . ($hasActive[$purpose] ? 'не активное' : 'выключено') . '</span>' ?></td>
                    <td class="pe-3 text-nowrap">
                        <?= Html::beginForm(['test', 'id' => $p->id], 'post', ['class' => 'd-inline']) ?><?= Html::submitButton('Проверить', ['class' => 'btn btn-sm btn-outline-secondary']) ?><?= Html::endForm() ?>
                        <?php if ((int) $p->is_active === 1): ?>
                            <?= Html::beginForm(['deactivate', 'id' => $p->id], 'post', ['class' => 'd-inline']) ?><?= Html::submitButton('Выключить', ['class' => 'btn btn-sm btn-outline-warning', 'data-confirm' => $purpose === 'buffer' ? 'Выключить буфер? Пациенты не смогут отправлять свои файлы, пока не будет включён профиль.' : 'Выключить хранилище? Новые выгрузки завершатся ошибкой, пока не будет включён профиль. Прежние записи продолжат работать.']) ?><?= Html::endForm() ?>
                        <?php else: ?>
                            <?= Html::beginForm(['activate', 'id' => $p->id], 'post', ['class' => 'd-inline']) ?><?= Html::submitButton('Сделать активным', ['class' => 'btn btn-sm btn-outline-success', 'data-confirm' => 'Новые выгрузки пойдут в это хранилище. Прежние записи останутся в своих. Продолжить?']) ?><?= Html::endForm() ?>
                        <?php endif; ?>
                        <?php if ($purpose === 'main' && $legacyUse['archives'] + $legacyUse['documents'] > 0): ?>
                            <?= Html::beginForm(['adopt', 'id' => $p->id], 'post', ['class' => 'd-inline']) ?><?= Html::submitButton('Привязать прежние записи', ['class' => 'btn btn-sm btn-outline-primary', 'title' => 'Записи, созданные до профилей (хранилище из файла настроек), — отнести к этому профилю. Только если профиль описывает то же хранилище.', 'data-confirm' => 'Отнести ' . ($legacyUse['archives'] + $legacyUse['documents']) . ' прежних записей к этому профилю? Делайте это, только если он описывает ТО ЖЕ хранилище, где они лежат.']) ?><?= Html::endForm() ?>
                        <?php endif; ?>
                        <?= Html::a('Изменить', ['update', 'id' => $p->id], ['class' => 'btn btn-sm btn-outline-primary']) ?>
                        <?= Html::beginForm(['delete', 'id' => $p->id], 'post', ['class' => 'd-inline']) ?><?= Html::submitButton('Удалить', ['class' => 'btn btn-sm btn-outline-danger', 'data-confirm' => 'Удалить профиль?']) ?><?= Html::endForm() ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if ($purpose === 'main' && ($legacy || $legacyUse['archives'] + $legacyUse['documents'] > 0)): ?>
                <tr class="table-light">
                    <td class="ps-3"><strong>Прежнее (storage-local.php)</strong><div class="small text-muted"><code>default</code> · хранилище из файла настроек</div></td>
                    <td class="small"><?= $legacy ? 'настроено в common/config/storage-local.php' : '<span class="text-danger">файл настроек хранилище не задаёт</span>' ?></td>
                    <td class="small"><?= (int) $legacyUse['archives'] ?> архивов<br><?= (int) $legacyUse['documents'] ?> документов</td>
                    <td><?= !$hasActive['main'] ? ($hasAny['main'] ? '<span class="badge text-bg-warning">выключено: новые выгрузки не идут</span>' : '<span class="badge text-bg-success">используется для новых выгрузок</span>') : '<span class="badge text-bg-secondary">только для прежних записей</span>' ?></td>
                    <td class="pe-3 small text-muted">Создайте профиль и сделайте его активным, чтобы управлять хранилищем из этой страницы.</td>
                </tr>
            <?php endif; ?>
            <?php if (!array_filter($profiles, static fn($x) => $x->purpose === $purpose) && !($purpose === 'main' && $legacy)): ?>
                <tr><td colspan="5" class="ps-3 text-muted">Профилей нет. Создайте профиль («Новый профиль») с этим назначением.</td></tr>
            <?php endif; ?>
            </tbody>
        </table>
    </div></div>
    <?php endforeach; ?>
    <p class="text-muted small">«Проверить» кладёт тестовый объект, читает его, выдаёт подписанную ссылку и удаляет объект. Активным можно сделать только профиль, прошедший проверку.</p>
</div>
