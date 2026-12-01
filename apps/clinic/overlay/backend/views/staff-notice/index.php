<?php
// namespace backend\views\staff-notice

use common\components\notify\StaffNotice;
use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var common\models\StaffNotification[] $rows */
/** @var string $filter all | unread */
/** @var int $page */
/** @var int $pages */
/** @var int $unread */

$this->title = 'Уведомления';
$this->params['breadcrumbs'][] = $this->title;
$tone = ['info' => 'info', 'success' => 'success', 'warning' => 'warning', 'danger' => 'danger'];
?>
<div class="staff-notice-index">
    <h1><?= Html::encode($this->title) ?></h1>
    <?= $this->render('_tabs', ['active' => 'index', 'unread' => $unread]) ?>
    <p class="text-muted">
        О чём стоит знать, не дожидаясь жалоб: воркер завершил проход с ошибкой или молчит, нет связи с PACS, хранилищем, порталом, МИС или LDAP, мало места на диске, просрочены сроки хранения.
        Проверки делает воркер <code>staff-notifier</code> (<code>systemctl enable --now &lt;проект&gt;-worker@staff-notifier</code>); то же самое, пока причина не устранена, повторяется не чаще заданного
        в «Настройках системы» → «Уведомления сотрудникам». Письма идут на почту из LDAP. Куда присылать каждому сотруднику — на вкладке «Настройки».
    </p>

    <div class="mb-3">
        <?= Html::a('Все', ['index'], ['class' => 'btn btn-sm ' . ($filter === 'all' ? 'btn-primary' : 'btn-outline-secondary')]) ?>
        <?= Html::a('Непрочитанные <span class="badge text-bg-light">' . (int) $unread . '</span>', ['index', 'filter' => 'unread'], ['class' => 'btn btn-sm ' . ($filter === 'unread' ? 'btn-primary' : 'btn-outline-secondary')]) ?>
        <?php if ($unread > 0): ?>
            <?= Html::beginForm(['read-all'], 'post', ['class' => 'd-inline ms-2']) ?><?= Html::submitButton('Отметить все прочитанными', ['class' => 'btn btn-sm btn-outline-secondary']) ?><?= Html::endForm() ?>
        <?php endif; ?>
    </div>

    <div class="card mb-3"><div class="card-body">
        <?php if ($rows === []): ?><p class="text-muted mb-0">Уведомлений нет.</p><?php endif; ?>
        <?php foreach ($rows as $r): ?>
            <?php $t = StaffNotice::render($r->kind, $r->paramsArray()); $isNew = $r->read_at === null; ?>
            <div class="d-flex align-items-start gap-2 py-2 border-bottom">
                <span class="badge text-bg-<?= $tone[$r->severity] ?? 'secondary' ?> mt-1">&nbsp;</span>
                <div class="flex-grow-1">
                    <div class="<?= $isNew ? 'fw-bold' : '' ?>"><?= Html::encode($t['title']) ?></div>
                    <?php if ($t['text'] !== ''): ?><div class="small text-muted"><?= Html::encode($t['text']) ?></div><?php endif; ?>
                    <div class="small text-muted">
                        <?= Html::encode(date('d.m.Y H:i', (int) $r->created_at)) ?>
                        <?php if ($r->email_status === 'sent'): ?> · письмо отправлено<?php elseif ($r->email_status === 'queued'): ?> · письмо в очереди<?php elseif ($r->email_status === 'failed'): ?> · <span class="text-danger">письмо не отправлено: <?= Html::encode((string) $r->email_error) ?></span><?php endif; ?>
                    </div>
                </div>
                <?php if ($isNew): ?>
                    <?= Html::beginForm(['read'], 'post', ['class' => 'd-inline']) ?><?= Html::hiddenInput('id', $r->id) ?><?= Html::submitButton('Прочитано', ['class' => 'btn btn-sm btn-outline-secondary']) ?><?= Html::endForm() ?>
                <?php endif; ?>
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
</div>
