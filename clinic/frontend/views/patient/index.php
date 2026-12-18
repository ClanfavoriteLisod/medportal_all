<?php
// namespace frontend\views\patient

use yii\bootstrap5\LinkPager;
use yii\helpers\Html;
use yii\helpers\Url;
use Medportal\Core\Web\ViewScript;

/** @var yii\web\View $this */
/** @var yii\data\ActiveDataProvider $provider */
/** @var array $filter */
/** @var common\models\Branch[] $branches */
/** @var array<int,string> $admins */
/** @var array<int,string> $branchNames id подразделения => название */
/** @var array<int,array{staff_id:?string,user:?\Medportal\Core\Models\User,name:?string,mapped:bool}> $cardAdmins администратор по id карточки */
/** @var array<int,int> $viewerBranches подразделения текущего сотрудника (ИД показывается по ним) */

$this->title = Yii::t('medadmin', 'Пациенты');
$this->params['breadcrumbs'][] = $this->title;
$f = $filter;
?>
<div class="medadmin-patient-index ma-page">
    <div class="card ma-head mb-3"><div class="card-body d-flex flex-wrap align-items-center justify-content-between gap-2">
        <h1 class="mb-0"><?= Html::encode($this->title) ?></h1>
        <?php if (\frontend\components\Cabinet::can('patient/activity')): ?><?= Html::a(Yii::t('medadmin', 'Журнал активности на портале'), ['activity'], ['class' => 'btn btn-outline-secondary btn-sm']) ?><?php endif; ?>
    </div></div>

    <?php $intakeLate = \frontend\components\Cabinet::can('portal-intake-file/index') ? \Medportal\PortalIntake\File\Retention::overdue() : 0; ?>
    <?php if ($intakeLate > 0): ?>
        <div class="alert alert-warning py-2"><?= Yii::t('medadmin', 'Файлы от пациентов ждут решения дольше {days} дн.: {n}.', ['days' => (int) Yii::$app->settings->get('portal_intake.file.remind_days'), 'n' => $intakeLate]) ?>
            <?= Html::a(Yii::t('medadmin', 'Открыть'), ['portal-intake-file/index', 'filter' => 'review'], ['class' => 'alert-link']) ?></div>
    <?php endif; ?>

    <?= Html::beginForm(['index'], 'get', ['class' => 'card card-body mb-3']) ?>
    <div class="row g-2 align-items-end">
        <div class="col-md-3">
            <label class="form-label" for="q"><?= Yii::t('medadmin', 'Поиск') ?></label>
            <div class="position-relative" id="q-wrap" data-url="<?= Html::encode(Url::to(['suggest'])) ?>" data-recent-url="<?= Html::encode(Url::to(['recent'])) ?>">
                <?= Html::textInput('q', $f['q'], ['id' => 'q', 'class' => 'form-control', 'placeholder' => Yii::t('medadmin', 'ФИО, часть MOID, телефон'), 'autocomplete' => 'off', 'role' => 'combobox', 'aria-expanded' => 'false', 'aria-controls' => 'q-list']) ?>
                <div id="q-list" class="list-group position-absolute shadow w-100 mt-1" style="z-index: 1050; min-width: 26rem; max-height: 22rem; overflow-y: auto" role="listbox" hidden></div>
            </div>
        </div>
        <div class="col-md-2">
            <label class="form-label" for="admin"><?= Yii::t('medadmin', 'Чьи пациенты') ?></label>
            <?= Html::dropDownList('admin', $f['admin'], ['mine' => Yii::t('medadmin', 'Мои'), 'none' => Yii::t('medadmin', 'Без администратора в МИС'), 'all' => Yii::t('medadmin', 'Все')], ['id' => 'admin', 'class' => 'form-select', 'title' => Yii::t('medadmin', 'При поиске по ФИО, MOID или телефону не учитывается: ищем среди всех пациентов')]) ?>
        </div>
        <div class="col-md-2">
            <label class="form-label" for="adminId"><?= Yii::t('medadmin', 'Администратор') ?></label>
            <?= Html::dropDownList('adminId', $f['adminId'], $admins, ['id' => 'adminId', 'class' => 'form-select', 'prompt' => Yii::t('medadmin', '— любой —')]) ?>
        </div>
        <div class="col-md-2">
            <label class="form-label" for="branch"><?= Yii::t('medadmin', 'Подразделение') ?></label>
            <?= Html::dropDownList('branch', $f['branch'], array_column(array_map(static fn($b) => ['id' => $b->id, 'name' => $b->name], $branches), 'name', 'id'), ['id' => 'branch', 'class' => 'form-select', 'prompt' => Yii::t('medadmin', '— все —')]) ?>
        </div>
        <div class="col-md-2">
            <div class="form-check"><?= Html::checkbox('deceased', (bool) $f['deceased'], ['value' => 1, 'id' => 'deceased', 'class' => 'form-check-input']) ?><label class="form-check-label" for="deceased"><?= Yii::t('medadmin', 'только умершие') ?></label></div>
            <div class="form-check"><?= Html::checkbox('cabinet', !empty($f['cabinet']), ['value' => 1, 'id' => 'cabinet', 'class' => 'form-check-input']) ?><label class="form-check-label" for="cabinet"><?= Yii::t('medadmin', 'кабинет зарегистрирован') ?></label></div>
            <div class="form-check"><?= Html::checkbox('test', (bool) $f['test'], ['value' => 1, 'id' => 'test', 'class' => 'form-check-input']) ?><label class="form-check-label" for="test"><?= Yii::t('medadmin', 'только тестовые') ?></label></div>
        </div>
        <div class="col-md-1"><?= Html::submitButton(Yii::t('medadmin', 'Найти'), ['class' => 'btn btn-primary w-100']) ?></div>
    </div>
    <?= Html::endForm() ?>

    <div class="card"><div class="card-body">
    <div class="text-muted small mb-2"><?= Yii::t('medadmin', 'Найдено:') ?> <?= (int) $provider->getTotalCount() ?></div>
    <div class="table-responsive"><table class="table table-sm align-middle">
        <thead>
        <tr><th><?= Yii::t('medadmin', 'MOID') ?></th><th><?= Yii::t('medadmin', 'ФИО') ?></th><th><?= Yii::t('medadmin', 'Дата рождения') ?></th><th><?= Yii::t('medadmin', 'Портал') ?></th><th><?= Yii::t('medadmin', 'Первичный') ?></th><th><?= Yii::t('medadmin', 'Администратор') ?></th><th><?= Yii::t('medadmin', 'Пометки') ?></th></tr>
        </thead>
        <tbody>
        <?php foreach ($provider->getModels() as $p): /** @var common\models\Patient $p */ ?>
            <tr>
                <td>
                    <?php $ids = \common\components\mis\PatientAdmins::idsFor($p, $p->cards, $viewerBranches); ?>
                    <?php foreach ($ids as $i): ?>
                        <div><code><?= Html::encode($i['id']) ?></code><?= count($ids) > 1 && $i['branch_id'] !== null ? ' <span class="text-muted small">' . Html::encode($branchNames[$i['branch_id']] ?? '') . '</span>' : '' ?></div>
                    <?php endforeach; ?>
                </td>
                <td><?= Html::a(Html::encode($p->fullname ?: Yii::t('medadmin', '— без имени —')), ['view', 'id' => $p->id]) ?></td>
                <td><?= Html::encode($p->dob ?? '') ?></td>
                <td>
                    <?php if ($p->cabinet === null): ?>
                        <span class="text-muted small"><?= Yii::t('medadmin', 'не зарегистрирован') ?></span>
                    <?php elseif ($p->cabinet->isActive()): ?>
                        <span class="badge text-bg-success"><?= Yii::t('medadmin', 'зарегистрирован') ?></span>
                    <?php else: ?>
                        <span class="badge text-bg-danger"><?= Yii::t('medadmin', 'кабинет закрыт') ?></span>
                    <?php endif; ?>
                </td>
                <td class="small">
                    <?php $primary = $p->displayCards()[0] ?? null; ?>
                    <?= $primary === null ? '—' : Html::encode($branchNames[$primary->branch_id] ?? '#' . $primary->branch_id) ?>
                </td>
                <td class="small">
                    <?php $shown = 0; foreach ($p->cards as $c): $a = $cardAdmins[(int) $c->id] ?? null; if ($a === null || $a['staff_id'] === null) { continue; } $shown++; ?>
                        <div>
                            <?= Html::encode($a['name']) ?> — <?= Html::encode($branchNames[$c->branch_id] ?? '#' . $c->branch_id) ?>
                        </div>
                    <?php endforeach; ?>
                    <?php if ($shown === 0): ?><span class="text-warning"><?= Yii::t('medadmin', 'без администратора') ?></span><?php endif; ?>
                </td>
                <td>
                    <?= $p->is_deceased ? '<span class="badge text-bg-secondary">' . Yii::t('medadmin', 'умер') . '</span> ' : '' ?>
                    <?= $p->is_test ? '<span class="badge text-bg-info">' . Yii::t('medadmin', 'тест') . '</span>' : '' ?>
                </td>
            </tr>
        <?php endforeach; ?>
        <?php if ($provider->getCount() === 0): ?>
            <tr><td colspan="7" class="text-muted"><?= Yii::t('medadmin', 'Никого не найдено. Переключите «Чьи пациенты» на «Все» или проверьте импорт из МИС.') ?></td></tr>
        <?php endif; ?>
        </tbody>
    </table></div>
    <?= LinkPager::widget(['pagination' => $provider->getPagination()]) ?>
    </div></div>
</div>
<?php ViewScript::js($this, '@frontend/assets/js/patient-index.js'); ?>
