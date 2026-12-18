<?php
// namespace backend\views\module

use common\models\VideoSource;
use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var \Medportal\Core\Modules\AppModule $module */
/** @var bool $enabled */

$sources = VideoSource::find()->orderBy(['title' => SORT_ASC])->all();
$groupTitles = \Medportal\Core\Models\AccessGroup::find()->select(['title', 'id'])->indexBy('id')->column();
$check = Yii::$app->session->getFlash('video-check');
$fmt = Yii::$app->formatter;
$icon = ['ok' => '<span class="text-success">✓</span>', 'warn' => '<span class="text-warning">!</span>', 'fail' => '<span class="text-danger">✗</span>'];
?>
<div class="card mb-3" id="video-sources">
    <div class="card-header d-flex justify-content-between align-items-center">
        <strong>Источники</strong>
        <?= Html::a('Добавить источник', ['/video-source/create'], ['class' => 'btn btn-sm btn-primary']) ?>
    </div>
    <div class="card-body">
        <p class="small text-muted mb-2">
            Общие папки кабинетов, куда плата захвата пишет записи (<code>\\server\205\RECORD</code>). Общую папку добавьте в
            <?= Html::a('Система → Сетевые диски', ['/netshare/index']) ?> (только чтение) — служба подключит её сама; затем источник здесь:
            диск и подпапка (или любая папка на сервере) и «Проверить доступ».
        </p>
        <?php if ($sources === []): ?>
            <p class="text-muted mb-0">Источников пока нет.</p>
        <?php else: ?>
            <table class="table table-sm align-middle mb-0">
                <thead><tr><th>Название</th><th>Папка</th><th>Группы</th><th>Публикует</th><th>Проверка</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($sources as $s): $ids = $s->groupIds(); ?>
                    <tr id="video-source-<?= $s->id ?>" class="<?= $s->enabled ? '' : 'text-muted' ?>">
                        <td><?= Html::encode($s->title) ?><?= $s->enabled ? '' : ' <span class="badge text-bg-secondary">выкл.</span>' ?></td>
                        <td class="small"><code><?= Html::encode($s->path() ?: '—') ?></code><?= $s->sourceLabel() !== '' ? '<br><span class="text-muted">' . Html::encode(($s->netshare_id !== null ? 'диск «' . ($s->netshare->title ?? '?') . '»: ' : '') . $s->sourceLabel()) . '</span>' : '' ?></td>
                        <td class="small"><?= $ids === [] ? 'все' : Html::encode(implode(', ', array_map(static fn ($id) => $groupTitles[$id] ?? ('#' . $id), $ids))) ?></td>
                        <td class="small"><?= Html::encode(VideoSource::POLICIES[$s->publish_policy] ?? $s->publish_policy) ?></td>
                        <td class="small">
                            <?php if ($s->checked_at === null): ?>
                                <span class="text-muted">не проверялся</span>
                            <?php else: ?>
                                <?= $s->check_ok ? $icon['ok'] : $icon['fail'] ?> <?= Html::encode((string) $s->check_message) ?>
                                <div class="text-muted"><?= $fmt->asDatetime($s->checked_at, 'php:d.m.Y H:i') ?></div>
                            <?php endif; ?>
                        </td>
                        <td class="text-end text-nowrap">
                            <?= Html::beginForm(['/video-source/check', 'id' => $s->id], 'post', ['class' => 'd-inline']) ?>
                            <?= Html::submitButton('Проверить доступ', ['class' => 'btn btn-outline-primary btn-sm']) ?>
                            <?= Html::endForm() ?>
                            <?= Html::a('Изменить', ['/video-source/update', 'id' => $s->id], ['class' => 'btn btn-outline-secondary btn-sm']) ?>
                            <?= Html::beginForm(['/video-source/delete', 'id' => $s->id], 'post', ['class' => 'd-inline']) ?>
                            <?= Html::submitButton('Удалить', ['class' => 'btn btn-outline-danger btn-sm', 'data-confirm' => 'Удалить источник «' . $s->title . '»? Файлы в общей папке не трогаются.']) ?>
                            <?= Html::endForm() ?>
                        </td>
                    </tr>
                    <?php if (is_array($check) && ($check['id'] ?? null) === $s->id): ?>
                        <tr><td colspan="6" class="bg-light small">
                            <?php foreach ($check['lines'] as [$level, $text]): ?>
                                <div><?= $icon[$level] ?? '' ?> <?= Html::encode($text) ?></div>
                            <?php endforeach; ?>
                            <?php if ($check['files'] !== []): ?>
                                <div class="mt-2 fw-semibold">Последние записи</div>
                                <table class="table table-sm mb-0">
                                    <thead><tr><th>Файл</th><th>Время записи</th><th>Размер</th><th></th></tr></thead>
                                    <tbody>
                                    <?php foreach ($check['files'] as $f): ?>
                                        <tr>
                                            <td><code><?= Html::encode($f['path']) ?></code></td>
                                            <td class="text-nowrap"><?= $f['recorded_at'] !== null ? $fmt->asDatetime($f['recorded_at'], 'php:d.m.Y H:i:s') : '<span class="text-muted">' . $fmt->asDatetime($f['mtime'], 'php:d.m.Y H:i') . ' (время файла)</span>' ?></td>
                                            <td class="text-nowrap"><?= $fmt->asShortSize($f['size'], 1) ?></td>
                                            <td><?= $f['writing'] ? '<span class="badge text-bg-warning">ещё пишется</span>' : '' ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                    </tbody>
                                </table>
                            <?php endif; ?>
                        </td></tr>
                    <?php endif; ?>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>
</div>
