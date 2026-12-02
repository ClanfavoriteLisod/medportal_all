<?php
// namespace backend\views\storage

use common\components\storage\StorageProfileConfig;
use common\components\storage\StorageRegistry;
use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var common\models\StorageProfile[] $profiles */
/** @var array<string,array<string,int>> $usage код => [подпись => число записей] */
/** @var array<int,string[]> $used id хранилища => подписи назначений */
/** @var bool $legacy задан ли прежний компонент `storage` (common/config/storage-local.php) */
/** @var int $legacyAdoptable записей без хранилища, которые можно привязать */

$this->title = 'Хранилища';
$this->params['breadcrumbs'][] = $this->title;
$counts = static function (array $u): string {
    if ($u === []) {
        return '<span class="text-muted">нет</span>';
    }
    $out = [];
    foreach ($u as $label => $n) {
        $out[] = (int) $n . ' ' . Html::encode($label);
    }

    return implode('<br>', $out);
};
$legacyUse = $usage[StorageRegistry::LEGACY] ?? [];
?>
<div class="storage-index">
    <h1><?= Html::encode($this->title) ?></h1>
    <?= $this->render('_tabs', ['active' => 'index']) ?>

    <p class="text-muted">
        Хранилище — где лежат файлы (бакет S3 или R2, каталог на диске). Ключи — в «Доступах» хранилища; <strong>основной</strong> доступ — тот, которым
        работает само приложение. Для чего какое хранилище — во вкладке «Назначения». Каждая запись помнит, в какое хранилище выгружена, поэтому после
        смены назначения прежние записи продолжают скачиваться, проверяться и удаляться. Хранилище с записями или в назначениях удалить нельзя.
    </p>
    <p><?= Html::a('Новое хранилище', ['create'], ['class' => 'btn btn-primary']) ?></p>

    <div class="card mb-3"><div class="card-body p-0">
        <table class="table mb-0 align-middle">
            <thead><tr><th class="ps-3">Хранилище</th><th>Где</th><th>Основной доступ</th><th>Записей</th><th>Назначения</th><th class="pe-3"></th></tr></thead>
            <tbody>
            <?php foreach ($profiles as $p): ?>
                <?php $remote = StorageProfileConfig::driver((string) $p->driver) === StorageProfileConfig::REMOTE_DRIVER; ?>
                <tr>
                    <td class="ps-3"><strong><?= Html::encode($p->name) ?></strong><div class="small text-muted"><code><?= Html::encode($p->code) ?></code><?= $p->note ? ' · ' . Html::encode($p->note) : '' ?></div></td>
                    <td class="small">
                        <?= Html::encode(StorageProfileConfig::DRIVERS[$p->driver] ?? ($remote ? 'Файлы другого сервера (ссылки)' : $p->driver)) ?>
                        <div class="text-muted"><?= in_array($p->driver, ['s3', 'r2'], true) ? Html::encode($p->bucket . ($p->prefix ? ' / ' . $p->prefix : '') . ' · ' . ($p->driver === 'r2' ? 'Cloudflare R2' : ($p->region ?: '—'))) : Html::encode($remote ? $p->endpoint : $p->local_root . ($p->endpoint ? ' · ссылки: ' . $p->endpoint : '')) ?></div>
                    </td>
                    <td class="small"><?= $p->access !== null ? Html::encode($p->access->label()) : '<span class="text-muted">' . ($p->driver === 'local' ? 'ключ подписи — файл рядом с каталогом' : 'права роли сервера') . '</span>' ?><div class="text-muted">всего доступов: <?= count($p->accesses) ?></div></td>
                    <td class="small"><?= $counts($usage[$p->code] ?? []) ?></td>
                    <td class="small"><?= isset($used[$p->id]) ? Html::encode(implode(', ', array_unique($used[$p->id]))) : '<span class="text-muted">—</span>' ?></td>
                    <td class="pe-3 text-nowrap">
                        <?php if (!$remote): ?>
                            <?= Html::beginForm(['test', 'id' => $p->id], 'post', ['class' => 'd-inline']) ?><?= Html::submitButton('Проверить', ['class' => 'btn btn-sm btn-outline-secondary', 'title' => 'Основным доступом: запись, чтение, ссылка, удаление тестового объекта']) ?><?= Html::endForm() ?>
                        <?php endif; ?>
                        <?= Html::a('Доступы', ['access', 'id' => $p->id], ['class' => 'btn btn-sm btn-outline-primary']) ?>
                        <?php if ($legacyAdoptable > 0 && !$remote): ?>
                            <?= Html::beginForm(['adopt', 'id' => $p->id], 'post', ['class' => 'd-inline']) ?><?= Html::submitButton('Привязать прежние записи', ['class' => 'btn btn-sm btn-outline-primary', 'title' => 'Записи, созданные до хранилищ в backend (хранилище из файла настроек), — отнести к этому хранилищу. Только если оно описывает то же место.', 'data-confirm' => 'Отнести ' . $legacyAdoptable . ' прежних записей к этому хранилищу? Делайте это, только если оно описывает ТО ЖЕ место, где они лежат.']) ?><?= Html::endForm() ?>
                        <?php endif; ?>
                        <?= Html::a('Изменить', ['update', 'id' => $p->id], ['class' => 'btn btn-sm btn-outline-primary']) ?>
                        <?= Html::beginForm(['delete', 'id' => $p->id], 'post', ['class' => 'd-inline']) ?><?= Html::submitButton('Удалить', ['class' => 'btn btn-sm btn-outline-danger', 'data-confirm' => 'Удалить хранилище?']) ?><?= Html::endForm() ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if ($legacy || $legacyUse !== []): ?>
                <tr class="table-light">
                    <td class="ps-3"><strong>Прежнее (storage-local.php)</strong><div class="small text-muted"><code>default</code> · хранилище из файла настроек</div></td>
                    <td class="small"><?= $legacy ? 'настроено в common/config/storage-local.php' : '<span class="text-danger">файл настроек хранилище не задаёт</span>' ?></td>
                    <td class="small text-muted">из файла</td>
                    <td class="small"><?= $counts($legacyUse) ?></td>
                    <td class="small"><?= $profiles === [] ? 'все (хранилищ в backend нет)' : '<span class="text-muted">только прежние записи</span>' ?></td>
                    <td class="pe-3 small text-muted">Создайте хранилище и выберите его в «Назначениях», чтобы управлять им отсюда.</td>
                </tr>
            <?php endif; ?>
            <?php if ($profiles === [] && !$legacy): ?>
                <tr><td colspan="6" class="ps-3 text-muted">Хранилищ нет. Создайте хранилище («Новое хранилище»).</td></tr>
            <?php endif; ?>
            </tbody>
        </table>
    </div></div>
    <p class="text-muted small">«Проверить» кладёт тестовый объект, читает его, выдаёт подписанную ссылку и удаляет объект — основным доступом хранилища.</p>
</div>
