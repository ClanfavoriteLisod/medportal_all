<?php
// namespace frontend\views\inbox

use common\components\notify\StaffNotice;
use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var common\models\StaffNotification[] $rows */
/** @var array<int,string> $names ФИО пациентов */
/** @var string $filter all | unread */
/** @var int $page */
/** @var int $pages */
/** @var int $total */
/** @var int $unread */
/** @var array{default:string,channels:array<string,string>,kinds:list<array>,email:?string,email_global:bool} $prefs настройки: куда присылать */

$this->title = Yii::t('medadmin', 'Уведомления');
$this->params['breadcrumbs'][] = $this->title;
$tone = ['info' => 'info', 'success' => 'success', 'warning' => 'warning', 'danger' => 'danger'];
?>
<div class="medadmin-inbox-index ma-page">
    <div class="card ma-head mb-3"><div class="card-body">
        <h1><?= Html::encode($this->title) ?></h1>
        <p class="text-muted"><?= Yii::t('medadmin', 'Что произошло с исследованиями и документами ваших пациентов: выгрузка архива, ошибки, присланное пациентом. Если вы подтверждали исследование или регистрировали кабинет, уведомления приходят вам; если такого сотрудника нет — всем мед.администраторам.') ?></p>
        <div class="ma-pills">
            <?= Html::a(Yii::t('medadmin', 'Все'), ['index'], ['class' => 'btn btn-sm ' . ($filter === 'all' ? 'btn-primary' : 'btn-outline-secondary')]) ?>
            <?= Html::a(Yii::t('medadmin', 'Непрочитанные') . ' <span class="badge text-bg-light">' . (int) $unread . '</span>', ['index', 'filter' => 'unread'], ['class' => 'btn btn-sm ' . ($filter === 'unread' ? 'btn-primary' : 'btn-outline-secondary')]) ?>
            <?php if ($unread > 0): ?>
                <?= Html::beginForm(['read-all'], 'post', ['class' => 'd-inline ms-2']) ?><?= Html::submitButton(Yii::t('medadmin', 'Отметить все прочитанными'), ['class' => 'btn btn-sm btn-outline-secondary']) ?><?= Html::endForm() ?>
            <?php endif; ?>
        </div>
    </div></div>

    <div class="card mb-3"><div class="card-body">
        <?php if ($rows === []): ?>
            <p class="text-muted mb-0"><?= Yii::t('medadmin', 'Уведомлений нет.') ?></p>
        <?php endif; ?>
        <?php foreach ($rows as $r): ?>
            <?php $t = StaffNotice::render($r->kind, $r->paramsArray()); $unreadRow = $r->read_at === null; ?>
            <div class="d-flex align-items-start gap-2 py-2 border-bottom">
                <span class="badge text-bg-<?= $tone[$r->severity] ?? 'secondary' ?> mt-1">&nbsp;</span>
                <div class="flex-grow-1">
                    <div class="<?= $unreadRow ? 'fw-bold' : '' ?>">
                        <?php if ($r->patient_id): ?><span class="text-muted"><?= Html::encode($names[(int) $r->patient_id] ?? ('MOID ' . \common\components\patient\PatientMoid::of((int) $r->patient_id))) ?> · </span><?php endif; ?><?= Html::encode($t['title']) ?>
                    </div>
                    <?php if ($t['text'] !== ''): ?><div class="small text-muted"><?= Html::encode($t['text']) ?></div><?php endif; ?>
                    <div class="small text-muted"><?= Html::encode(date('d.m.Y H:i', (int) $r->created_at)) ?></div>
                </div>
                <div class="text-nowrap">
                    <?php if ($r->patient_id || $unreadRow): ?>
                        <?= Html::beginForm(['read'], 'post', ['class' => 'd-inline']) ?><?= Html::hiddenInput('id', $r->id) ?><?= Html::submitButton($r->patient_id ? Yii::t('medadmin', 'К пациенту') : Yii::t('medadmin', 'Прочитано'), ['class' => 'btn btn-sm btn-outline-primary']) ?><?= Html::endForm() ?>
                    <?php endif; ?>
                </div>
            </div>
        <?php endforeach; ?>
        <?php if ($pages > 1): ?>
            <nav class="mt-3"><ul class="pagination pagination-sm mb-0">
                <?php for ($i = 1; $i <= $pages; $i++): ?>
                    <li class="page-item<?= $i === $page ? ' active' : '' ?>"><?= Html::a((string) $i, ['index', 'filter' => $filter, 'page' => $i], ['class' => 'page-link']) ?></li>
                <?php endfor; ?>
            </ul></nav>
        <?php endif; ?>
    </div></div>

    <div class="card"><div class="card-body">
        <h2 class="h6"><?= Yii::t('medadmin', 'Какие уведомления присылать') ?></h2>
        <?php if (!$prefs['email_global']): ?>
            <p class="text-muted small"><?= Yii::t('medadmin', 'Письма об уведомлениях в системе выключены.') ?></p>
        <?php elseif ($prefs['email'] === null): ?>
            <p class="text-warning small"><?= Yii::t('medadmin', 'Адрес вашей почты в каталоге (LDAP) не найден, поэтому письма не приходят.') ?></p>
        <?php else: ?>
            <p class="text-muted small"><?= Yii::t('medadmin', 'Адрес для писем') ?>: <?= Html::encode($prefs['email']) ?></p>
        <?php endif; ?>
        <?= Html::beginForm(['prefs'], 'post') ?>
        <table class="table table-sm align-middle mb-3">
            <tbody>
            <tr>
                <th><?= Yii::t('medadmin', 'По умолчанию') ?></th>
                <td><?= Html::dropDownList('default', $prefs['default'], $prefs['channels'], ['class' => 'form-select form-select-sm']) ?></td>
            </tr>
            <?php foreach ($prefs['kinds'] as $k): ?>
                <tr>
                    <td><?= Html::encode($k['title']) ?></td>
                    <td><?= Html::dropDownList('kinds[' . $k['kind'] . ']', $k['channel'], ['' => '— ' . Yii::t('medadmin', 'Как по умолчанию') . ' —'] + $prefs['channels'], ['class' => 'form-select form-select-sm']) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?= Html::submitButton(Yii::t('medadmin', 'Сохранить'), ['class' => 'btn btn-sm btn-outline-primary']) ?>
        <?= Html::endForm() ?>
    </div></div>
</div>
