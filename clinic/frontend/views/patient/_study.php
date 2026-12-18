<?php
// namespace frontend\views\patient

use yii\helpers\Html;

/** @var \Medportal\Documents\Models\Document[] $docs документы пациента (PatientCard::documents) */
/** @var yii\web\View $this */
/** @var array{archive:array,doc:array} $avail наличие файлов в текущем хранилище: id => [ok|missing|unknown, ошибка] */
/** @var array<string,string> $delivery study_iuid => queued|sent|dead|old (последняя команда исследования порталу) */
/** @var array $events история действий: ['cabinet'|'study'|'upload'|'doc' => ...] (PatientEvent::forPatient) */
/** @var common\models\Patient $patient */
/** @var array $st исследование из PACS (строка $pacs['studies']) */
/** @var array<string,string> $studyLabels study_iuid => подпись исследования («тип · дата») */
/** @var frontend\components\PatientViewHelper $ui общие куски разметки (диалоги, формы) */
?>
                <div class="card pv-study" id="study-<?= Html::encode($st['study_iuid']) ?>" data-sd="<?= Html::encode(substr((string) ($st['study_datetime'] ?? ''), 0, 10)) ?>" data-ad="<?= Html::encode(substr((string) ($st['created_time'] ?? ''), 0, 10)) ?>" data-mod="<?= Html::encode('|' . implode('|', array_filter(array_map('trim', explode('\\', (string) ($st['mods_in_study'] ?? ''))))) . '|') ?>" data-pv-block="study-<?= Html::encode($st['study_iuid']) ?>"><div class="card-body"><div class="row g-3">
<?php
$ar = $st['archive'] ?? null;
$pipe = \common\components\study\StudyPipeline::steps(isset($st['job']) ? $st['job']->attributes : null, $ar !== null ? $ar->attributes : null, ($delivery[$st['study_iuid']] ?? null) === 'old' ? null : ($delivery[$st['study_iuid']] ?? null), ($st['decision'] ?? null) === 'approved', $ar !== null && isset($avail['archive'][(int) $ar->id]) ? $avail['archive'][(int) $ar->id][0] !== 'missing' : null, $ar !== null && ($avail['archive'][(int) $ar->id][0] ?? '') === 'unknown' ? (Yii::$app->user->can('manageSystem') ? (string) ($avail['archive'][(int) $ar->id][1] ?: Yii::t('medadmin', 'причина неизвестна')) : '') : null);
$pipeErr = \common\components\study\StudyPipeline::firstError(isset($st['job']) ? $st['job']->attributes : null, $ar !== null ? $ar->attributes : null);
// архив можно скачать: готов, выгружен, не скрыт от пациента, не просрочен и файл на месте
$canDl = false;
if ($ar !== null && $ar->status === 'ready' && $ar->upload_status === 'uploaded' && $ar->retention_state !== 'hidden') {
    $gone = \common\components\archive\ArchiveRetention::isExpired($ar->expires_at !== null ? (int) $ar->expires_at : null, time());
    $avh = $avail['archive'][(int) $ar->id] ?? null;
    $canDl = !$gone && !($avh !== null && $avh[0] === 'missing');
}
?>
<?= $this->render('_study-info', ['patient' => $patient, 'st' => $st]) ?>
<?= $this->render('_study-decision', ['canDl' => $canDl, 'events' => $events, 'patient' => $patient, 'pipe' => $pipe, 'st' => $st, 'ui' => $ui]) ?>
<?= $this->render('_study-archive', ['ar' => $ar, 'patient' => $patient, 'pipe' => $pipe, 'pipeErr' => $pipeErr, 'st' => $st]) ?>
<?php if (\Medportal\Core\Modules\ModuleRegistry::isEnabled('document')): ?>
<?= $this->render('_doc-links', ['patient' => $patient, 'docs' => $docs, 'target' => 'study', 'targetId' => (string) $st['study_iuid'], 'ui' => $ui,
    'hint' => Yii::t('medadmin', 'Исследование: {label}', ['label' => '<strong>' . yii\helpers\Html::encode($studyLabels[(string) $st['study_iuid']] ?? '') . '</strong>'])]) ?>
<?php endif; ?>
                </div></div></div>
