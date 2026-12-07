<?php
// namespace backend\views\module

use common\components\ops\JobRunner;
use common\models\NetShare;
use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var common\modules\AppModule $module */
/** @var bool $enabled */

$disks = NetShare::find()->orderBy(['title' => SORT_ASC])->all();
$check = Yii::$app->session->getFlash('netshare-check');
$notice = Yii::$app->session->getFlash('netshare');
$fmt = Yii::$app->formatter;
$icon = ['ok' => '<span class="text-success">✓</span>', 'warn' => '<span class="text-warning">!</span>', 'fail' => '<span class="text-danger">✗</span>'];
?>
<?php if ($notice): ?>
    <div class="alert alert-info"><?= $notice /* собран в NetshareController с Html::encode */ ?></div>
<?php endif; ?>
<div class="card mb-3" id="netshares">
    <div class="card-header d-flex justify-content-between align-items-center">
        <strong>Диски</strong>
        <?= Html::a('Добавить диск', ['/netshare/create'], ['class' => 'btn btn-sm btn-primary']) ?>
    </div>
    <div class="card-body">
        <p class="small text-muted mb-2">
            Общие папки файловых серверов (SMB/CIFS). После сохранения служба <code><?= Html::encode(\common\components\backup\BackupStore::projectName()) ?>-ops</code>
            подключает диск сама в <code><?= Html::encode(NetShare::base()) ?>/&lt;код&gt;</code> (подключается при обращении и после перезагрузки сервера);
            удалённый или выключенный — отключает. Пароль хранится зашифрованным. Ход — в «Задания».
            <?php if (!JobRunner::runnerAlive()): ?>
                <br><span class="text-danger">Исполнитель заявок сейчас не отвечает — диски не подключатся, пока служба не запущена.</span>
            <?php endif; ?>
        </p>
        <?php if ($disks === []): ?>
            <p class="text-muted mb-0">Дисков пока нет.</p>
        <?php else: ?>
            <table class="table table-sm align-middle mb-0">
                <thead><tr><th>Название</th><th>Общая папка</th><th>На сервере</th><th>Доступ</th><th>Проверка</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($disks as $d): ?>
                    <tr id="netshare-<?= $d->id ?>" class="<?= $d->enabled ? '' : 'text-muted' ?>">
                        <td><?= Html::encode($d->title) ?><?= $d->enabled ? '' : ' <span class="badge text-bg-secondary">выкл.</span>' ?></td>
                        <td class="small"><code><?= Html::encode($d->windowsPath()) ?></code>
                            <div class="text-muted"><?= $d->username !== '' ? Html::encode(($d->domain !== '' ? $d->domain . '\\' : '') . $d->username) : 'гость' ?></div></td>
                        <td class="small"><code><?= Html::encode($d->mountPoint()) ?></code></td>
                        <td class="small"><?= Html::encode(NetShare::modes()[$d->mode] ?? $d->mode) ?></td>
                        <td class="small">
                            <?php if ($d->checked_at === null): ?>
                                <span class="text-muted">не проверялся</span>
                            <?php else: ?>
                                <?= $d->check_ok ? $icon['ok'] : $icon['fail'] ?> <?= Html::encode((string) $d->check_message) ?>
                                <div class="text-muted"><?= $fmt->asDatetime($d->checked_at, 'php:d.m.Y H:i') ?></div>
                            <?php endif; ?>
                        </td>
                        <td class="text-end text-nowrap">
                            <?php if ($d->enabled): ?>
                                <?= Html::beginForm(['/netshare/check', 'id' => $d->id], 'post', ['class' => 'd-inline']) ?>
                                <?= Html::submitButton('Проверить', ['class' => 'btn btn-outline-primary btn-sm']) ?>
                                <?= Html::endForm() ?>
                                <?= Html::beginForm(['/netshare/remount', 'id' => $d->id], 'post', ['class' => 'd-inline']) ?>
                                <?= Html::submitButton('Подключить заново', ['class' => 'btn btn-outline-secondary btn-sm']) ?>
                                <?= Html::endForm() ?>
                            <?php endif; ?>
                            <?= Html::a('Изменить', ['/netshare/update', 'id' => $d->id], ['class' => 'btn btn-outline-secondary btn-sm']) ?>
                            <?= Html::beginForm(['/netshare/delete', 'id' => $d->id], 'post', ['class' => 'd-inline']) ?>
                            <?= Html::submitButton('Удалить', ['class' => 'btn btn-outline-danger btn-sm', 'data-confirm' => 'Удалить диск «' . $d->title . '»? Служба отключит его от сервера; файлы на файловом сервере не трогаются.']) ?>
                            <?= Html::endForm() ?>
                        </td>
                    </tr>
                    <?php if (is_array($check) && ($check['id'] ?? null) === $d->id): ?>
                        <tr><td colspan="6" class="bg-light small">
                            <?php foreach ($check['lines'] as [$level, $text]): ?>
                                <div><?= $icon[$level] ?? '' ?> <?= Html::encode($text) ?></div>
                            <?php endforeach; ?>
                        </td></tr>
                    <?php endif; ?>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>
</div>
