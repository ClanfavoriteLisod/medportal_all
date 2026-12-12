<?php
// namespace frontend\modules\medadmin\views\pacs-study

use common\components\pacs\PacsStudySearch;
use common\models\PacsServer;
use common\components\web\ViewScript;
use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var array<string,string> $f фильтры (PacsStudySearch::normalize) */
/** @var array{rows:list<array<string,mixed>>,has_more:bool,page:int} $result */
/** @var string|null $failure */
/** @var array<int,string> $serverErrors */

$this->title = Yii::t('medadmin', 'Исследования в PACS');
$this->params['breadcrumbs'][] = $this->title;
$page = (int) $result['page'];
$query = array_filter($f, static fn (string $v): bool => $v !== '');
$dt = static fn (?string $v): string => $v ? date('d.m.Y H:i', (int) strtotime($v)) : '—';
?>
<div class="medadmin-pacs-study-index ma-page">
    <div class="card ma-head mb-3"><div class="card-body">
        <h1><?= Html::encode($this->title) ?></h1>
        <p class="text-muted mb-0"><?= Yii::t('medadmin', 'Поиск исследований прямо в PACS. MOID ищется по началу (12345 найдёт и 12345-P, 12345a — какие хвосты показывать, задаёт настройка). ФИО можно вводить кириллицей: ищется и латиницей (Скляренко найдёт SKLYARENKO), достаточно части фамилии и имени. Без фильтров показываются последние исследования.') ?></p>
    </div></div>

    <?= Html::beginForm(['index'], 'get', ['class' => 'card card-body mb-3']) ?>
    <div class="row g-2 align-items-end">
        <div class="col-md-3">
            <label class="form-label" for="name"><?= Yii::t('medadmin', 'ФИО') ?></label>
            <?= Html::textInput('name', $f['name'], ['id' => 'name', 'class' => 'form-control', 'placeholder' => Yii::t('medadmin', 'Фамилия Имя'), 'autocomplete' => 'off']) ?>
        </div>
        <div class="col-md-2">
            <label class="form-label" for="pid"><?= Yii::t('medadmin', 'MOID') ?></label>
            <?= Html::textInput('pid', $f['pid'], ['id' => 'pid', 'class' => 'form-control', 'autocomplete' => 'off']) ?>
        </div>
        <div class="col-md-2">
            <label class="form-label" for="modality"><?= Yii::t('medadmin', 'Модальность') ?></label>
            <?= Html::dropDownList('modality', $f['modality'], PacsStudySearch::MODALITIES, ['id' => 'modality', 'class' => 'form-select', 'prompt' => Yii::t('medadmin', '— любая —')]) ?>
        </div>
        <div class="w-100"></div>
        <div class="col-md-3">
            <label class="form-label" for="study_date"><?= Yii::t('medadmin', 'Дата исследования') ?></label>
            <?= Html::input('date', 'study_date', $f['study_date'], ['id' => 'study_date', 'class' => 'form-control']) ?>
        </div>
        <div class="col-md-2">
            <label class="form-label" for="added_from"><?= Yii::t('medadmin', 'Добавлено в PACS: с') ?></label>
            <?= Html::input('date', 'added_from', $f['added_from'], ['id' => 'added_from', 'class' => 'form-control']) ?>
        </div>
        <div class="col-md-2">
            <label class="form-label" for="added_to"><?= Yii::t('medadmin', 'по') ?></label>
            <?= Html::input('date', 'added_to', $f['added_to'], ['id' => 'added_to', 'class' => 'form-control']) ?>
        </div>
        <div class="col-12 d-flex gap-2">
            <?= Html::submitButton(Yii::t('medadmin', 'Найти'), ['class' => 'btn btn-primary']) ?>
            <?= Html::a(Yii::t('medadmin', 'Сбросить'), ['index'], ['class' => 'btn btn-outline-secondary']) ?>
        </div>
    </div>
    <?= Html::endForm() ?>

    <?php if ($failure !== null): ?>
        <div class="alert alert-danger"><?= Yii::t('medadmin', 'PACS недоступен.') ?><?= Yii::$app->user->can('manageSystem') ? ' ' . Html::encode($failure) : '' ?></div>
    <?php else: ?>
        <?php if ($serverErrors !== []): ?>
            <?php $names = PacsServer::find()->select('name')->where(['id' => array_keys($serverErrors)])->indexBy('id')->column(); ?>
            <div class="alert alert-warning"><?php foreach ($serverErrors as $id => $err): ?>
                <div><?= Yii::t('medadmin', 'PACS {name} недоступен: результат неполный.', ['name' => Html::encode($names[$id] ?? ('#' . $id))]) ?><?= Yii::$app->user->can('manageSystem') ? ' ' . Html::encode($err) : '' ?></div>
            <?php endforeach; ?></div>
        <?php endif; ?>
        <div class="card"><div class="card-body">
            <div class="table-responsive"><table class="table table-sm align-middle">
                <thead><tr>
                    <th><?= Yii::t('medadmin', 'Дата исследования') ?></th><th><?= Yii::t('medadmin', 'Добавлено в PACS') ?></th><th><?= Yii::t('medadmin', 'Кем добавлено') ?></th><th><?= Yii::t('medadmin', 'Patient ID') ?></th><th><?= Yii::t('medadmin', 'ФИО') ?></th>
                    <th><?= Yii::t('medadmin', 'Дата рождения') ?></th><th><?= Yii::t('medadmin', 'Модальность') ?></th><th><?= Yii::t('medadmin', 'Описание') ?></th><th><?= Yii::t('medadmin', 'Серии / снимки') ?></th><th><?= Yii::t('medadmin', 'PACS') ?></th>
                </tr></thead>
                <tbody>
                <?php foreach ($result['rows'] as $r): ?>
                    <tr>
                        <td class="text-nowrap"><?= Html::encode($dt($r['study_datetime'])) ?></td>
                        <td class="text-nowrap"><?= Html::encode($dt($r['created_time'])) ?></td>
                        <td class="small"><?= Html::encode($r['added_by'] === [] ? '—' : implode(', ', $r['added_by'])) ?></td>
                        <td><code><?= Html::encode($r['pat_id']) ?></code><?= !empty($r['internal']) ? ' <span class="badge text-bg-info" title="' . Html::encode(Yii::t('medadmin', 'Внутреннее исследование клиники: хвост после MOID (например КТ-симуляция)')) . '">' . Html::encode(Yii::t('medadmin', 'внутреннее ({tail})', ['tail' => (string) $r['moid_tail']])) . '</span>' : '' ?></td>
                        <td><?= $r['patient_id'] !== null ? Html::a(Html::encode($r['pat_name'] ?: '—'), ['patient/view', 'id' => $r['patient_id']]) : Html::encode($r['pat_name'] ?: '—') ?></td>
                        <td class="text-nowrap"><?= Html::encode($r['pat_birthdate'] ?? '—') ?></td>
                        <td><?= Html::encode($r['modality'] ?? '—') ?></td>
                        <td class="small"><?= Html::encode($r['description'] ?? '—') ?></td>
                        <td class="text-nowrap"><?= (int) $r['num_series'] ?> / <?= (int) $r['num_instances'] ?></td>
                        <td class="small text-muted"><?= Html::encode(implode(', ', $r['servers'])) ?></td>
                    </tr>
                <?php endforeach; ?>
                <?php if ($result['rows'] === []): ?><tr><td colspan="10" class="text-muted py-3"><?= Yii::t('medadmin', 'Ничего не найдено.') ?></td></tr><?php endif; ?>
                </tbody>
            </table></div>
            <?php if ($page > 1 || $result['has_more']): ?>
                <div class="d-flex gap-2 align-items-center">
                    <?php if ($page > 1): ?><?= Html::a(Yii::t('medadmin', '‹ Назад'), ['index'] + $query + ['page' => $page - 1], ['class' => 'btn btn-outline-secondary btn-sm']) ?><?php endif; ?>
                    <span class="text-muted small"><?= Yii::t('medadmin', 'Страница {n}', ['n' => $page]) ?></span>
                    <?php if ($result['has_more'] && $page < PacsStudySearch::MAX_PAGE): ?><?= Html::a(Yii::t('medadmin', 'Далее ›'), ['index'] + $query + ['page' => $page + 1], ['class' => 'btn btn-outline-secondary btn-sm']) ?><?php elseif ($result['has_more']): ?><span class="text-muted small"><?= Yii::t('medadmin', 'Уточните фильтры: дальше листать нельзя.') ?></span><?php endif; ?>
                </div>
            <?php endif; ?>
        </div></div>
    <?php endif; ?>
</div>
<?php ViewScript::js($this, '@frontend/modules/medadmin/assets/js/datepicker.js'); // календарь полей даты ?>
