<?php
// namespace frontend\views\patient-import-issue

use common\components\mis\PatientRecord;
use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var array $issue строка patient_import_issue */
/** @var PatientRecord $card снимок карточки из МИС */
/** @var string $branchName */
/** @var array<int,array> $persons найденные персоны: id, row, cards, cabinet, studies, documents, links, distinct, canLink (проверка личности пройдена) */
/** @var array|null $operation строка patient_merge_operation */
/** @var string|null $decider кто принял решение */
/** @var bool $open можно принять решение */

$labels = require __DIR__ . '/_labels.php';
$this->title = Yii::t('medadmin', 'Проблемная карточка МИС');
$this->params['breadcrumbs'][] = ['label' => Yii::t('medadmin', 'Проблемные карточки МИС'), 'url' => ['index']];
$this->params['breadcrumbs'][] = $this->title;
$st = $labels['status'][$issue['status']] ?? [$issue['status'], 'secondary'];
$word = static fn (?string $s, int $i): string => mb_strtolower((string) (preg_split('/\s+/u', trim((string) $s))[$i] ?? ''), 'UTF-8');
// отличие от карточки из МИС — красным (фамилия, имя, отчество, дата рождения, пол)
$diff = static function (array $c) use ($card, $word): array {
    return [
        'name' => $word($c['fullname'], 0) !== $word($card->fullname, 0) || $word($c['fullname'], 1) !== $word($card->fullname, 1) || $word($c['fullname'], 2) !== $word($card->fullname, 2),
        'dob' => (string) $c['dob'] !== (string) $card->dob,
        'sex' => $c['sex'] !== null && $card->sex !== null && $c['sex'] !== '' && $card->sex !== '' && $c['sex'] !== $card->sex,
    ];
};
$red = static fn (bool $bad, string $text): string => $bad ? '<span class="text-danger fw-semibold">' . $text . '</span>' : $text;
?>
<div class="ma-page">
    <div class="card ma-head mb-3"><div class="card-body">
        <h1><?= Html::encode($this->title) ?> <span class="badge text-bg-<?= $st[1] ?> align-middle fs-6"><?= Html::encode($st[0]) ?></span></h1>
        <?php $reasons = \common\components\mis\PatientImportIssueView::differences($issue); // что не совпало — вместо общей подписи причины ?>
        <?php if ($reasons === []): ?><div><?= Html::encode($labels['type'][$issue['issue_type']] ?? $issue['issue_type']) ?></div><?php endif; ?>
        <?php foreach ($reasons as $d): ?><div class="text-warning"><?= Html::encode($d) ?></div><?php endforeach; ?>
        <?php if ($issue['error_message']): ?><div class="small text-muted mt-1"><?= Html::encode((string) $issue['error_message']) ?></div><?php endif; ?>
        <?php if ($issue['decision']): ?>
            <div class="small mt-2"><?= Yii::t('medadmin', 'Решение: {decision}', ['decision' => Html::encode($labels['decision'][$issue['decision']] ?? $issue['decision'])]) ?>
                · <?= Html::encode(trim(($decider ?? '') . ' ' . date('d.m.Y H:i', (int) $issue['decided_at']))) ?>
                <?= $issue['decision_note'] ? '· «' . Html::encode((string) $issue['decision_note']) . '»' : '' ?></div>
        <?php endif; ?>
        <?php if ($operation !== null): ?>
            <div class="small mt-1"><?= Yii::t('medadmin', 'Объединение персон: {status}', ['status' => Html::encode($labels['operation'][$operation['status']] ?? (string) $operation['status'])]) ?><?= $operation['error_code'] ? ' · ' . Html::encode((string) $operation['error_code']) : '' ?></div>
        <?php endif; ?>
    </div></div>

    <?php if (Yii::$app->session->hasFlash('danger')): ?>
        <div class="alert alert-danger ma-flash" role="alert"><?= Html::encode(Yii::$app->session->getFlash('danger')) ?></div>
    <?php endif; ?>

    <div class="row g-3 mb-3">
        <div class="col-lg-4"><div class="card h-100"><div class="card-body">
            <div class="pv-cap"><?= Yii::t('medadmin', 'Карточка из МИС') ?></div>
            <?php if ((string) $card->misMoid === ''): ?>
                <div class="text-muted"><?= Yii::t('medadmin', 'Снимок карточки удалён после решения; карточка — в МИС, № {id}.', ['id' => Html::encode((string) $issue['mis_pt_id'])]) ?></div>
            <?php else: ?>
            <div class="fw-semibold"><?= Html::encode((string) $card->fullname) ?: '—' ?></div>
            <div><?= Html::encode(trim($card->dob . ' ' . $card->sex)) ?></div>
            <div class="small text-muted mt-2">
                <?= Html::encode($branchName) ?> · № <?= Html::encode((string) $card->misMoid) ?>
                <?php if ($card->branchMoid): ?><br><?= Yii::t('medadmin', 'связь в МИС: № {moid}', ['moid' => Html::encode((string) $card->branchMoid)]) ?><?php endif; ?>
                <?php if ($card->isTest): ?><br><span class="text-warning"><?= Yii::t('medadmin', 'тестовый') ?></span><?php endif; ?>
                <?php if (!$card->alive): ?><br><?= Yii::t('medadmin', 'умер') ?><?php endif; ?>
                <?php if ($card->email): ?><br><?= Html::encode((string) $card->email) ?><?php endif; ?>
            </div>
            <?php endif; ?>
        </div></div></div>

        <?php foreach ($persons as $p): ?>
        <div class="col-lg-4"><div class="card h-100"><div class="card-body">
            <div class="pv-cap"><?= Yii::t('medadmin', 'Персона #{id}', ['id' => $p['id']]) ?></div>
            <?php if ($p['row'] === null): ?>
                <div class="text-muted"><?= Yii::t('medadmin', 'Персона не найдена.') ?></div>
            <?php else: ?>
                <div class="small text-muted mb-2">
                    <?= Yii::t('medadmin', 'создана {date}', ['date' => date('d.m.Y', (int) $p['row']['created_at'])]) ?>
                    <?php if ($p['row']['merged_into_id']): ?> · <span class="text-danger"><?= Yii::t('medadmin', 'объединена в #{id}', ['id' => (int) $p['row']['merged_into_id']]) ?></span><?php endif; ?>
                    <?php if (!empty($p['row']['any_test'])): ?> · <span class="text-warning"><?= Yii::t('medadmin', 'тестовый') ?></span><?php endif; ?>
                </div>
                <?php foreach ($p['cards'] as $c): ?>
                    <?php $d = $diff($c); ?>
                    <div class="mb-2">
                        <div><?= $red($d['name'], Html::encode((string) $c['fullname'])) ?></div>
                        <div class="small"><?= $red($d['dob'], Html::encode((string) $c['dob'])) ?> <?= $red($d['sex'], Html::encode((string) $c['sex'])) ?></div>
                        <div class="small text-muted"><?= Html::encode((string) $c['branch_name']) ?> · № <?= Html::encode((string) $c['moid']) ?><?= $c['branch_moid'] ? ' → ' . Html::encode((string) $c['branch_moid']) : '' ?><?= (int) $c['is_test'] ? ' · ' . Yii::t('medadmin', 'тестовый') : '' ?></div>
                    </div>
                <?php endforeach; ?>
                <div class="small">
                    <?= Yii::t('medadmin', 'Кабинет: {yes}', ['yes' => $p['cabinet'] ? Yii::t('medadmin', 'есть') : Yii::t('medadmin', 'нет')]) ?><br>
                    <?= Yii::t('medadmin', 'Исследований: {n}', ['n' => (int) $p['studies']]) ?> · <?= Yii::t('medadmin', 'документов: {n}', ['n' => (int) $p['documents']]) ?> · <?= Yii::t('medadmin', 'ссылок: {n}', ['n' => (int) $p['links']]) ?>
                </div>
                <?php foreach ($p['distinct'] as $dd): ?>
                    <div class="small mt-1"><?= Yii::t('medadmin', 'Разные люди с персоной #{id}', ['id' => $dd['other']]) ?>
                        <?= Html::beginForm(['undistinct', 'id' => $issue['id']], 'post', ['class' => 'd-inline']) ?><?= Html::hiddenInput('a', $p['id']) ?><?= Html::hiddenInput('b', $dd['other']) ?>
                        <?= Html::submitButton(Yii::t('medadmin', 'снять отметку'), ['class' => 'btn btn-link btn-sm p-0 align-baseline', 'data-confirm' => Yii::t('medadmin', 'Снять отметку «разные люди»? Импорт снова сможет предложить их объединить.')]) ?>
                        <?= Html::endForm() ?></div>
                <?php endforeach; ?>
                <div class="mt-2"><?= Html::a(Yii::t('medadmin', 'Карточка пациента'), ['patient/view', 'id' => $p['id']]) ?></div>
            <?php endif; ?>
        </div></div></div>
        <?php endforeach; ?>
    </div>

    <?php if ($open): ?>
    <div class="card"><div class="card-body">
        <div class="pv-cap"><?= Yii::t('medadmin', 'Решение') ?></div>
        <?= Html::beginForm(['skip', 'id' => $issue['id']], 'post') ?>
        <?= Html::textarea('note', '', ['class' => 'form-control mb-2', 'rows' => 2, 'maxlength' => 1000, 'placeholder' => Yii::t('medadmin', 'Комментарий (попадёт в историю решения)')]) ?>
        <div class="d-flex flex-wrap gap-2">
            <?php foreach ($persons as $p): ?>
                <?php if ($p['canLink']): ?>
                    <?= Html::submitButton(Yii::t('medadmin', 'Привязать к персоне #{id}', ['id' => $p['id']]), ['class' => 'btn btn-primary btn-sm', 'name' => 'patient_id', 'value' => $p['id'], 'formaction' => \yii\helpers\Url::to(['link', 'id' => $issue['id']])]) ?>
                <?php endif; ?>
            <?php endforeach; ?>
            <?= Html::submitButton(Yii::t('medadmin', 'Отдельная персона'), ['class' => 'btn btn-outline-primary btn-sm', 'formaction' => \yii\helpers\Url::to(['separate', 'id' => $issue['id']]), 'data-confirm' => Yii::t('medadmin', 'Создать отдельную персону из этой карточки и отметить её «разные люди» с найденными персонами?')]) ?>
            <?= Html::submitButton(Yii::t('medadmin', 'Пропустить'), ['class' => 'btn btn-outline-secondary btn-sm']) ?>
            <?= Html::submitButton(Yii::t('medadmin', 'Повторить'), ['class' => 'btn btn-outline-secondary btn-sm', 'formaction' => \yii\helpers\Url::to(['retry', 'id' => $issue['id']])]) ?>
        </div>
        <div class="small text-muted mt-2">
            <?= Yii::t('medadmin', '«Привязать» — карточка МИС переходит к персоне, только если совпадают фамилия, имя, дата рождения и отчество (если оно есть в обеих карточках) как написаны — Іван и Иван разные, — а пол не противоречит.') ?><br>
            <?= Yii::t('medadmin', '«Отдельная персона» — близнецы, однофамильцы: импорт больше не будет предлагать объединить эту пару.') ?><br>
            <?= Yii::t('medadmin', '«Пропустить» — карточка не импортируется; изменится в МИС — будет обработана снова.') ?><br>
            <?= Yii::t('medadmin', '«Повторить» — после исправления данных в МИС: карточка обрабатывается заново по обычным правилам.') ?>
        </div>
        <?= Html::endForm() ?>
    </div></div>
    <?php elseif ($issue['status'] === \common\components\mis\PatientImportIssueStore::STATUS_SKIPPED): ?>
        <?= Html::beginForm(['retry', 'id' => $issue['id']], 'post') ?><?= Html::submitButton(Yii::t('medadmin', 'Повторить'), ['class' => 'btn btn-outline-secondary btn-sm']) ?><?= Html::endForm() ?>
    <?php endif; ?>
</div>
