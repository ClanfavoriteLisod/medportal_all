<?php
// namespace backend\views\video-source

use common\models\VideoSource;
use common\models\Workplace;
use yii\bootstrap5\ActiveForm;
use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var VideoSource $model */
/** @var Workplace[] $workplaces */
/** @var array<int, string> $disks сетевые диски (модуль «Сетевые диски» выключен — пусто) */

$this->title = $model->isNewRecord ? 'Новый источник видео' : 'Источник видео: ' . $model->title;
$this->params['breadcrumbs'][] = ['label' => 'Модули', 'url' => ['/module/index']];
$this->params['breadcrumbs'][] = ['label' => 'Видео процедур', 'url' => ['/module/view', 'id' => 'video']];
$this->params['breadcrumbs'][] = $this->title;
$selected = array_map('intval', (array) $model->workplaceIdsInput);
?>
<div class="video-source-form">
    <h1><?= Html::encode($this->title) ?></h1>

    <?php $form = ActiveForm::begin(); ?>
    <div class="card mb-3"><div class="card-body">
        <div class="row g-3">
            <div class="col-md-5"><?= $form->field($model, 'title')->textInput(['maxlength' => true, 'placeholder' => 'например Ендоскопія, каб. 205']) ?></div>
            <div class="col-md-4 pt-4"><?= $form->field($model, 'enabled')->checkbox()->hint('Выключенный не виден в «Додати відео».') ?></div>
        </div>
    </div></div>

    <div class="card mb-3"><div class="card-body">
        <h2 class="h6">Где файлы</h2>
        <?= $form->field($model, 'location')->radioList([
            VideoSource::LOCATION_DISK => 'Сетевой диск' . ($disks === [] ? ' (дисков нет — добавьте в «Модули → Сетевые диски»)' : ''),
            VideoSource::LOCATION_FOLDER => 'Папка на сервере клиники',
        ], ['id' => 'vs-location'])->label(false) ?>
        <div class="row g-3" data-vs-location="<?= VideoSource::LOCATION_DISK ?>">
            <div class="col-md-6"><?= $form->field($model, 'netshare_id')->dropDownList($disks, ['prompt' => '— выберите диск —'])
                ->hint(Html::a('Сетевые диски', ['/module/view', 'id' => 'netshare']) . ': общую папку подключает служба (лучше только чтение).') ?></div>
            <div class="col-md-6"><?= $form->field($model, 'subdir')->textInput(['maxlength' => true, 'placeholder' => 'RECORD'])->hint('Папка внутри диска; пусто — весь диск.') ?></div>
        </div>
        <div class="row g-3" data-vs-location="<?= VideoSource::LOCATION_FOLDER ?>">
            <div class="col-md-6"><?= $form->field($model, 'mount_path')->textInput(['maxlength' => true, 'placeholder' => '/mnt/video/205'])->hint('Внутри ' . implode(', ', VideoSource::MOUNT_ROOTS) . '; подключает её кто-то другой (не модуль «Сетевые диски»).') ?></div>
            <div class="col-md-6"><?= $form->field($model, 'share_path')->textInput(['maxlength' => true, 'placeholder' => '\\\\server\\205\\RECORD'])->hint('Для людей: откуда эта папка.') ?></div>
        </div>
    </div></div>

    <div class="card mb-3"><div class="card-body">
        <h2 class="h6">Файлы записей</h2>
        <div class="row g-3">
            <div class="col-md-6"><?= $form->field($model, 'extensions')->textInput(['maxlength' => true])->hint('Через запятую, без точки.') ?></div>
            <div class="col-md-6"><?= $form->field($model, 'min_age_minutes')->textInput(['type' => 'number', 'min' => 0, 'max' => 1440])->hint('Файл, изменённый позже, считается «ещё пишется» — выбрать его нельзя.') ?></div>
            <div class="col-12"><?= $form->field($model, 'name_patterns')->textarea(['rows' => 3, 'placeholder' => VideoSource::DEFAULT_PATTERNS])
                ->hint('По одному в строке; цифры групп в скобках — дата и время ГГГГММДДччммсс. Пусто — как у плат захвата: SDI20261201_125041… и REC-SDI-20261201125041…') ?></div>
        </div>
    </div></div>

    <div class="card mb-3"><div class="card-body">
        <h2 class="h6">Каким рабочим местам виден</h2>
        <div class="form-text mb-2">Ничего не отмечено — всем, у кого есть права видео.</div>
        <?php foreach ($workplaces as $w): ?>
            <label class="form-check"><?= Html::checkbox('VideoSource[workplaceIdsInput][]', in_array((int) $w->id, $selected, true), ['value' => $w->id, 'class' => 'form-check-input']) ?> <?= Html::encode($w->title) ?> <code class="small">/<?= Html::encode($w->code) ?></code></label>
        <?php endforeach; ?>
        <?php if ($workplaces === []): ?><p class="text-muted mb-0">Рабочих мест пока нет.</p><?php endif; ?>
    </div></div>

    <?= Html::submitButton('Сохранить', ['class' => 'btn btn-primary']) ?>
    <?= Html::a('Отмена', ['/module/view', 'id' => 'video'], ['class' => 'btn btn-link']) ?>
    <?php ActiveForm::end(); ?>
</div>
<?php
$this->registerJs(<<<'JS'
(function () {
    var box = document.getElementById('vs-location');
    if (!box) { return; }
    function sync() {
        var c = box.querySelector('input:checked'), v = c ? c.value : '';
        document.querySelectorAll('[data-vs-location]').forEach(function (el) { el.hidden = el.getAttribute('data-vs-location') !== v; });
    }
    box.addEventListener('change', sync);
    sync();
})();
JS);
