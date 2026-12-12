<?php
// namespace frontend\views\study_export

use common\models\StudyExport;
use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var common\models\Patient $patient */
/** @var array{configured:bool,ids:string[],studies:array,error:?string,warnings?:string[]} $pacs исследования PACS по всем MOID пациента */
/** @var StudyExport[] $exports прежние выгрузки пациента */
/** @var array<int,string> $recipients кому можно отправить письмо */

$this->title = Yii::t('medadmin', 'Выгрузка для описания');
$this->params['breadcrumbs'][] = ['label' => Yii::t('medadmin', 'Мои выгрузки'), 'url' => ['index']];
$this->params['breadcrumbs'][] = $this->title;
$fmt = Yii::$app->formatter;
$date = static function (?string $v): string {
    return preg_match('/^(\d{4})-?(\d{2})-?(\d{2})/', (string) $v, $m) === 1 ? "$m[3].$m[2].$m[1]" : '';
};
$exported = []; // study_iuid => последняя выгрузка с этим исследованием
foreach (array_reverse($exports) as $e0) {
    foreach ($e0->items as $it0) {
        $exported[$it0->study_iuid] = $e0;
    }
}
?>
<div class="medadmin-study-export-patient ma-page">
    <div class="card ma-head mb-3"><div class="card-body">
        <h1 class="mb-1"><?= Html::encode((string) $patient->fullname ?: ('#' . $patient->id)) ?></h1>
        <div class="text-muted">MOID <?= Html::encode((string) $patient->moid) ?><?= $patient->dob ? ' · ' . Yii::t('medadmin', 'Рождение') . ' ' . Html::encode($date((string) $patient->dob)) : '' ?>
            <?php if (\frontend\components\Cabinet::can('study/study-decision')): ?> · <?= Html::a(Yii::t('medadmin', 'Карточка пациента'), ['/patient/view', 'id' => $patient->id]) ?><?php endif; ?></div>
    </div></div>

    <?php foreach (['success' => 'success', 'danger' => 'danger'] as $k => $cls): ?>
        <?php if (Yii::$app->session->hasFlash($k)): ?><div class="alert alert-<?= $cls ?> ma-flash" role="alert"><?= Html::encode(Yii::$app->session->getFlash($k)) ?></div><?php endif; ?>
    <?php endforeach; ?>

    <?php if (!$pacs['configured']): ?>
        <div class="card"><div class="card-body text-muted"><?= Yii::t('medadmin', 'Подключение к PACS не настроено (backend → Интеграции → PACS).') ?></div></div>
    <?php elseif ($pacs['error'] !== null): ?>
        <div class="card"><div class="card-body text-danger"><?= Html::encode(\common\components\i18n\Tr::out($pacs['error'])) ?></div></div>
    <?php elseif ($pacs['studies'] === []): ?>
        <div class="card"><div class="card-body text-muted"><?= Yii::t('medadmin', 'Исследований не найдено.') ?></div></div>
    <?php else: ?>
        <?php foreach ($pacs['warnings'] ?? [] as $w): ?><div class="alert alert-warning py-2"><?= Html::encode($w) ?></div><?php endforeach; ?>
        <?= Html::beginForm(['create', 'patient' => $patient->id], 'post', ['id' => 'se-form']) ?>
        <div class="card mb-3"><div class="card-body">
            <div class="table-responsive"><table class="table table-sm table-hover align-middle mb-0">
                <thead><tr>
                    <th style="width:2rem"><input type="checkbox" class="form-check-input" id="se-all" title="<?= Html::encode(Yii::t('medadmin', 'Все')) ?>"></th>
                    <th><?= Yii::t('medadmin', 'Дата') ?></th><th><?= Yii::t('medadmin', 'Модальность') ?></th><th><?= Yii::t('medadmin', 'Описание') ?></th>
                    <th class="text-end"><?= Yii::t('medadmin', 'Серий / снимков') ?></th><th>Patient ID</th><th><?= Yii::t('medadmin', 'Выгружалось') ?></th>
                </tr></thead>
                <tbody>
                <?php foreach ($pacs['studies'] as $st): $iuid = (string) $st['study_iuid']; ?>
                    <tr>
                        <td><input type="checkbox" class="form-check-input se-row" name="iuids[]" value="<?= Html::encode($iuid) ?>" id="se-<?= md5($iuid) ?>"></td>
                        <td class="text-nowrap"><label for="se-<?= md5($iuid) ?>" class="mb-0"><?= Html::encode($date((string) ($st['study_datetime'] ?? ''))) ?></label></td>
                        <td><?= Html::encode(str_replace('\\', ', ', (string) ($st['mods_in_study'] ?? ''))) ?></td>
                        <td><?= Html::encode((string) ($st['study_desc'] ?? '')) ?></td>
                        <td class="text-end text-nowrap small"><?= (int) ($st['num_series'] ?? 0) ?> / <?= (int) ($st['num_instances'] ?? 0) ?></td>
                        <td class="small"><code><?= Html::encode((string) ($st['pat_id'] ?? '')) ?></code>
                            <?php if (!empty($st['external'])): ?><span class="badge text-bg-secondary"><?= Yii::t('medadmin', 'чужое') ?></span><?php endif; ?>
                            <?php if (!empty($st['internal'])): ?><span class="badge text-bg-info"><?= Html::encode(Yii::t('medadmin', 'внутреннее ({tail})', ['tail' => (string) ($st['moid_tail'] ?? '')])) ?></span><?php endif; ?></td>
                        <td class="small text-muted"><?= isset($exported[$iuid]) ? $fmt->asDatetime((int) $exported[$iuid]->created_at, 'php:d.m.Y') : '' ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
        </div></div>
        <div class="card mb-3"><div class="card-body"><div class="row g-2 align-items-end">
            <div class="col-lg-4"><label class="form-label small mb-1"><?= Yii::t('medadmin', 'Кому письмо') ?></label>
                <?= Html::dropDownList('recipient', (int) Yii::$app->user->id, $recipients, ['class' => 'form-select']) ?></div>
            <div class="col-lg-5"><label class="form-label small mb-1"><?= Yii::t('medadmin', 'Комментарий в письме') ?></label>
                <input type="text" name="comment" maxlength="500" class="form-control"></div>
            <div class="col-lg-3"><button type="submit" class="btn btn-primary w-100" id="se-submit" disabled><?= Yii::t('medadmin', 'Выгрузить для описания') ?></button></div>
            <div class="col-12 form-text"><?= Yii::t('medadmin', 'Отметьте исследования галочками: они соберутся в один архив, получатель получит письмо со ссылкой.') ?></div>
        </div></div></div>
        <?= Html::endForm() ?>
    <?php endif; ?>

    <?php if ($exports !== []): ?>
    <div class="card"><div class="card-body">
        <h2 class="h6"><?= Yii::t('medadmin', 'Выгрузки этого пациента') ?></h2>
        <table class="table table-sm align-middle mb-0"><tbody>
        <?php foreach ($exports as $e): ?>
            <tr>
                <td class="small text-nowrap"><?= $fmt->asDatetime((int) $e->created_at, 'php:d.m.Y H:i') ?></td>
                <td class="small"><?= Html::encode(implode('; ', array_map(static fn ($it) => $it->line(), $e->items))) ?></td>
                <td class="small"><?= Html::encode((string) $e->recipient_email) ?></td>
                <td><span class="badge text-bg-<?= ['sent' => 'success', 'error' => 'danger', 'expired' => 'secondary', 'deleted' => 'secondary'][$e->status] ?? 'info' ?>"><?= Html::encode($e->statusLabel()) ?></span></td>
                <td class="small"><?= $e->status === StudyExport::SENT && $e->link ? Html::a(Yii::t('medadmin', 'скачать'), $e->link, ['target' => '_blank', 'rel' => 'noopener']) : '' ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody></table>
    </div></div>
    <?php endif; ?>
</div>
<?php
$this->registerJs(<<<'JS'
(function () {
  var all = document.getElementById('se-all'), btn = document.getElementById('se-submit');
  if (!btn) { return; }
  var rows = Array.prototype.slice.call(document.querySelectorAll('.se-row'));
  function sync() { var n = rows.filter(function (r) { return r.checked; }).length; btn.disabled = n === 0; if (all) { all.checked = n > 0 && n === rows.length; all.indeterminate = n > 0 && n < rows.length; } }
  rows.forEach(function (r) { r.addEventListener('change', sync); });
  if (all) { all.addEventListener('change', function () { rows.forEach(function (r) { r.checked = all.checked; }); sync(); }); }
  sync();
})();
JS);
