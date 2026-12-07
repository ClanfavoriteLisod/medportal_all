<?php
// namespace backend\views\backup

use common\components\security\PasswordConfirm;
use common\models\BackupCopy;
use common\models\SystemJob;
use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var BackupCopy[] $copies */
/** @var SystemJob[] $active заявки копий и проверок в очереди / в работе */
/** @var string|null $dir */
/** @var string|null $dirError */
/** @var bool $alive */
/** @var float|false|null $free */

$this->title = 'Резервные копии';
$this->params['breadcrumbs'][] = $this->title;
$fmt = Yii::$app->formatter;
$s = Yii::$app->settings;
?>
<div class="backup-index">
    <h1><?= Html::encode($this->title) ?></h1>
    <p class="text-muted">Копия — база данных и настройки (ключ шифрования секретов, подключения) одним архивом. Файлы исследований и документов в копию не входят: они в облаке.
        Расписание, каталог и сроки — <?= Html::a('настройки модуля', ['module/view', 'id' => 'backup']) ?>.</p>

    <?php foreach (['success', 'danger'] as $type): ?>
        <?php if (Yii::$app->session->hasFlash($type)): ?><div class="alert alert-<?= $type ?>"><?= Html::encode(Yii::$app->session->getFlash($type)) ?></div><?php endif; ?>
    <?php endforeach; ?>
    <?php if (!$alive): ?>
        <div class="alert alert-warning">Исполнитель заявок не отвечает — копии не создаются (и по расписанию тоже). Подробности — <?= Html::a('Система → Задания', ['ops/index']) ?>.</div>
    <?php endif; ?>
    <?php if ($dirError !== null): ?><div class="alert alert-danger"><?= Html::encode($dirError) ?></div><?php endif; ?>

    <div class="card mb-3"><div class="card-body d-flex flex-wrap justify-content-between align-items-end gap-2">
        <div class="small">
            <div>Каталог: <code><?= Html::encode($dir ?? '—') ?></code><?= $free ? ' · свободно ' . Html::encode($fmt->asShortSize((int) $free, 1)) : '' ?></div>
            <div>Расписание: <?= trim((string) $s->get('backup.schedule_time')) !== '' ? Html::encode((string) $s->get('backup.schedule_time')) . ', дни ' . Html::encode((string) $s->get('backup.schedule_days')) : 'выключено' ?>
                · хранить <?= (int) $s->get('backup.keep_local') ?> (+<?= (int) $s->get('backup.keep_extra') ?> перед обновлением/восстановлением)</div>
            <?php foreach ($active as $j): ?>
                <div class="text-primary">Заявка <?= Html::a('#' . $j->id, ['ops/view', 'id' => $j->id]) ?>: <?= Html::encode($j->type === 'verify' ? 'проверка' : 'копия') ?> — <?= Html::encode(SystemJob::statusLabels()[$j->status] ?? $j->status) ?><?= $j->step ? ', ' . Html::encode($j->step) : '' ?></div>
            <?php endforeach; ?>
        </div>
        <?= Html::beginForm(['copy-create'], 'post', ['class' => 'd-flex gap-2 align-items-end']) ?>
            <div><label class="form-label small mb-0">Метка (необязательно)</label><?= Html::textInput('label', '', ['class' => 'form-control form-control-sm', 'placeholder' => 'например before-import', 'maxlength' => 40, 'pattern' => '[A-Za-z0-9._-]*']) ?></div>
            <?= Html::submitButton('Создать копию', ['class' => 'btn btn-primary btn-sm']) ?>
        <?= Html::endForm() ?>
    </div></div>

    <div class="card"><div class="card-body p-0">
        <table class="table table-sm table-striped mb-0 align-middle">
            <thead><tr><th class="ps-3">Дата</th><th>Тип</th><th>Версия кода</th><th>Размер</th><th>Проверка</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($copies as $c): $v = $c->versionArray(); ?>
                <tr>
                    <td class="ps-3 text-nowrap"><?= Html::encode(date('d.m.Y H:i', (int) $c->created_at)) ?><div class="small text-muted"><?= Html::encode($c->name) ?></div></td>
                    <td class="small"><?= Html::encode(BackupCopy::kindLabels()[$c->kind] ?? $c->kind) ?><?= $c->label ? ' · <code>' . Html::encode($c->label) . '</code>' : '' ?><?= $c->creator ? '<div class="text-muted">' . Html::encode($c->creator->username) . '</div>' : '' ?></td>
                    <td class="small"><?= isset($v['version']['commit']) ? Html::encode(($v['version']['branch'] ?? '') . ' · ' . substr((string) $v['version']['commit'], 0, 8)) : '—' ?><div class="text-muted"><?= Html::encode((string) ($v['migration'] ?? '')) ?></div></td>
                    <td class="small text-nowrap"><?= Html::encode($fmt->asShortSize((int) $c->size, 1)) ?><?= $c->localExists() ? '' : ' <span class="badge text-bg-danger">файла нет</span>' ?></td>
                    <td class="small"><?php if ($c->verify_result === null): ?><span class="text-muted">не проверялась</span>
                        <?php elseif ($c->verify_result === 'ok'): ?><span class="badge text-bg-success">ок</span> <span class="text-muted"><?= Html::encode(date('d.m H:i', (int) $c->verified_at)) ?></span>
                        <?php else: ?><span class="badge text-bg-danger">ошибка</span> <?= Html::encode($c->verify_result) ?><?php endif; ?></td>
                    <td class="text-end text-nowrap">
                        <?= Html::beginForm(['copy-verify', 'id' => $c->id], 'post', ['class' => 'd-inline']) ?><?= Html::submitButton('Проверить', ['class' => 'btn btn-outline-secondary btn-sm py-0']) ?><?= Html::endForm() ?>
                        <?= Html::beginForm(['copy-verify', 'id' => $c->id], 'post', ['class' => 'd-inline']) ?><?= Html::hiddenInput('restore', 1) ?><?= Html::submitButton('Проверить восстановлением', ['class' => 'btn btn-outline-secondary btn-sm py-0', 'title' => 'Залить копию во временную базу, сверить таблицы и удалить её. Рабочую базу не трогает.']) ?><?= Html::endForm() ?>
                        <?php if ($c->localExists()): ?><?= Html::a('Восстановить', ['restore', 'id' => $c->id], ['class' => 'btn btn-outline-warning btn-sm py-0']) ?><?php endif; ?>
                        <?php if ($c->localExists()): ?>
                            <button type="button" class="btn btn-outline-primary btn-sm py-0" data-bs-toggle="collapse" data-bs-target="#dl-<?= (int) $c->id ?>">Скачать</button>
                        <?php endif; ?>
                        <?= Html::beginForm(['copy-delete', 'id' => $c->id], 'post', ['class' => 'd-inline']) ?><?= Html::submitButton('Удалить', ['class' => 'btn btn-outline-danger btn-sm py-0', 'data-confirm' => 'Удалить копию ' . $c->name . '? Файл будет удалён с сервера.']) ?><?= Html::endForm() ?>
                        <div class="collapse mt-1" id="dl-<?= (int) $c->id ?>">
                            <?= Html::beginForm(['copy-download', 'id' => $c->id], 'post', ['class' => 'd-flex gap-1 justify-content-end']) ?>
                                <?= PasswordConfirm::required() ? Html::passwordInput('password', '', ['class' => 'form-control form-control-sm', 'style' => 'max-width:14rem', 'placeholder' => 'ваш пароль', 'autocomplete' => 'current-password', 'required' => true]) : '' ?>
                                <?= Html::submitButton('Скачать', ['class' => 'btn btn-primary btn-sm', 'title' => 'В копии — вся база и ключ шифрования секретов. Храните файл как пароль.']) ?>
                            <?= Html::endForm() ?>
                        </div>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if ($copies === []): ?><tr><td colspan="6" class="ps-3 text-muted py-3">Копий пока нет.</td></tr><?php endif; ?>
            </tbody>
        </table>
    </div></div>
</div>
