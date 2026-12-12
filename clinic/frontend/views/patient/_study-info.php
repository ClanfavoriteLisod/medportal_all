<?php
// namespace frontend\views\patient

use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var common\models\Patient $patient */
/** @var array $st исследование из PACS (строка $pacs['studies']) */
$mis = static fn($v): string => preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2}))?/', (string)$v, $m) ? $m[3] . '.' . $m[2] . '.' . $m[1] . (($m[4] ?? '') !== '' ? ' ' . $m[4] . ':' . $m[5] : '') : ((string)$v !== '' ? (string)$v : '—');
?>
<?php $internalBadge = !empty($st['internal']) ? ' <span class="badge text-bg-info" title="' . Html::encode(Yii::t('medadmin', 'Внутреннее исследование клиники: хвост после MOID (например КТ-симуляция)')) . '">' . Html::encode(Yii::t('medadmin', 'внутреннее ({tail})', ['tail' => (string) ($st['moid_tail'] ?? '')])) . '</span>' : ''; ?>
<?php $internalBadge .= !empty($st['not_primary']) ? ' <span class="badge text-bg-warning" title="' . Html::encode(Yii::t('medadmin', 'По правилам исследования хранятся в PACS под первичным MOID {moid}; это отправлено под MOID другого подразделения', ['moid' => (string) $patient->moid])) . '">' . Html::encode(Yii::t('medadmin', 'под MOID {moid}', ['moid' => (string) ($st['moid_base'] ?? '')])) . '</span>' : ''; ?>
<div class="col-xl-3 col-md-6">
    <div class="pv-sub<?= ($st['dob_state'] ?? '') === 'diff' ? ' warn' : '' ?>">
        <div class="pv-cap"><?= Yii::t('medadmin', 'Исследование') ?></div>
        <div class="pv-study-title"><?php if (\frontend\components\Cabinet::can('study-export/create')): ?><input type="checkbox" class="form-check-input me-2" name="iuids[]" form="pv-export-form" value="<?= Html::encode((string) $st['study_iuid']) ?>" title="<?= Html::encode(Yii::t('medadmin', 'Отметить для выгрузки для описания')) ?>"><?php endif; ?><?= Html::encode(trim((string)($st['mods_in_study'] ?? '') . ' ' . (string)($st['study_desc'] ?? '')) ?: Yii::t('medadmin', 'Исследование')) ?><?= $internalBadge ?></div>
        <dl class="pv-kv">

            <dt><?= Yii::t('medadmin', 'Дата исследования') ?></dt>
            <dd><?= Html::encode($mis($st['study_datetime'] ?? null)) ?></dd>
            <dt><?= Yii::t('medadmin', 'Добавлено в PACS') ?></dt>
            <dd><?= Html::encode($mis($st['created_time'] ?? null)) ?></dd>
            <?php // «Кем добавлено» и «Сервер PACS» — только IT (manageSystem) ?>
            <?php if (!empty($st['added_by']) && Yii::$app->user->can('manageSystem')): ?>
                <dt><?= Yii::t('medadmin', 'Кем добавлено') ?></dt>
                <dd><?= Html::encode(implode(', ', $st['added_by'])) ?></dd><?php endif; ?>
            <?php if (!empty($st['institution'])): ?>
                <dt><?= Yii::t('medadmin', 'Учреждение') ?></dt>
                <dd><?= Html::encode(implode('; ', $st['institution'])) ?></dd><?php endif; ?>
            <dt><?= Yii::t('medadmin', 'Patient ID в PACS') ?></dt>
            <dd>
                <code><?= Html::encode($st['pat_id']) ?></code><?= !empty($st['external']) ? ' <span class="badge text-bg-secondary" title="' . Yii::t('medadmin', 'Сделано не в нашей клинике: принесено пациентом на диске или прислано') . '">' . Yii::t('medadmin', 'чужое') . '</span>' : '' ?><?= $internalBadge ?>
            </dd>
            <dt><?= Yii::t('medadmin', 'ФИО в PACS') ?></dt>
            <dd>
                <?php // ФИО и дату — одним выводом: если форматтер IDE перенесёт «, дата» на новую строку, в браузере будет «ФИО , дата» ?>
                <?= Html::encode((trim((string)($st['pat_name'] ?? '')) ?: '—') . ', ' . ($st['pat_birthdate'] ?: '—')) ?>
                <?php if (($st['dob_state'] ?? '') === 'diff'): ?>
                    <div><span
                                class="badge text-bg-warning"><?= Yii::t('medadmin', 'дата рождения не совпадает — возможно, чужое исследование') ?></span>
                    </div>
                <?php elseif (($st['dob_state'] ?? '') === 'unknown'): ?>
                    <div><span
                            class="badge text-bg-light border"><?= Yii::t('medadmin', 'дата рождения не сверена') ?></span>
                    </div><?php endif; ?>
            </dd>
            <?php foreach (['body_part' => Yii::t('medadmin', 'Область')] as $xk => $xl): ?>
                <?php $xv = $st[$xk] ?? null;
                if (is_array($xv)) {
                    $xv = implode('; ', $xv);
                } ?>
                <?php if ($xv !== null && trim((string)$xv) !== ''): ?>
                    <dt><?= Html::encode($xl) ?></dt>
                    <dd><?= Html::encode((string)$xv) ?></dd><?php endif; ?>
            <?php endforeach; ?>
            <?php if (!empty($st['servers']) && Yii::$app->user->can('manageSystem')): ?>
                <dt><?= Yii::t('medadmin', 'Сервер PACS') ?></dt>
                <dd><?= Html::encode(implode(', ', array_column($st['servers'], 'name'))) ?></dd><?php endif; ?>
            <dt><?= Yii::t('medadmin', 'Серий / снимков') ?></dt>
            <dd><?= (int)$st['num_series'] ?> / <?= (int)$st['num_instances'] ?></dd>
            <?php if (!empty($st['size'])): ?>
                <dt><?= Yii::t('medadmin', 'Размер') ?></dt>
                <dd>
                <?= Html::encode(\common\components\pacs\StudyPipeline::bytes((int)$st['size']->bytes)) ?>
                · <?= Yii::t('medadmin', 'файлов {n}', ['n' => (int)$st['size']->files_count]) ?>
                </dd><?php endif; ?>

            <?php if (Yii::$app->user->can('manageSystem')): ?>
                <dt>UID</dt>
                <dd><code class="small"><?= Html::encode($st['study_iuid']) ?></code></dd>
            <?php endif; ?>
        </dl>
    </div>
</div>
