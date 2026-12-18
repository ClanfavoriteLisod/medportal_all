<?php
// namespace backend\views\video-source

use common\models\VideoSource;
use yii\bootstrap5\ActiveForm;
use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var VideoSource $model */
/** @var \Medportal\Core\Models\AccessGroup[] $groups группы доступа */
/** @var array<int, string> $disks сетевые диски (модуль «Сетевые диски» выключен — пусто) */

$this->title = $model->isNewRecord ? 'Новый источник видео' : 'Источник видео: ' . $model->title;
$this->params['breadcrumbs'][] = ['label' => 'Модули', 'url' => ['/module/index']];
$this->params['breadcrumbs'][] = ['label' => 'Видео процедур', 'url' => ['/module/view', 'id' => 'video']];
$this->params['breadcrumbs'][] = $this->title;
$selected = array_map('intval', (array) $model->groupIdsInput);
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
            VideoSource::LOCATION_DISK => 'Сетевой диск' . ($disks === [] ? ' (дисков нет — добавьте в «Система → Сетевые диски»)' : ''),
            VideoSource::LOCATION_FOLDER => 'Папка на сервере клиники',
        ], ['id' => 'vs-location'])->label(false) ?>
        <div class="row g-3" data-vs-location="<?= VideoSource::LOCATION_DISK ?>">
            <div class="col-md-6"><?= $form->field($model, 'netshare_id')->dropDownList($disks, ['prompt' => '— выберите диск —'])
                ->hint(Html::a('Сетевые диски', ['/netshare/index']) . ': общую папку подключает служба (лучше только чтение).') ?></div>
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
        <h2 class="h6">Отделение: кто пользуется источником</h2>
        <div class="form-text mb-2">Группы доступа (группы AD), которые видят этот источник в «Додати відео» и его записи в «Записях». Ничего не отмечено — все, у кого есть право «Додати відео». Сотрудники с правом «Видео: все записи» (мед.администраторы) видят все источники.</div>
        <?php foreach ($groups as $g): ?>
            <label class="form-check"><?= Html::checkbox('VideoSource[groupIdsInput][]', in_array((int) $g->id, $selected, true), ['value' => $g->id, 'class' => 'form-check-input']) ?> <?= Html::encode($g->title) ?> <code class="small"><?= Html::encode($g->name) ?></code></label>
        <?php endforeach; ?>
        <?php if ($groups === []): ?><p class="text-muted mb-0">Групп доступа пока нет.</p><?php endif; ?>
        <div class="mt-3"><?= $form->field($model, 'publish_policy')->dropDownList(VideoSource::POLICIES)->hint('«Коллега» — другой сотрудник из групп источника, не тот, кто привязал, и не врач записи.') ?></div>
    </div></div>

    <?php if (\Medportal\Core\Lists\Lists::enabled() && !$model->isNewRecord && ($slots = \Medportal\Core\Lists\Lists::slots('video', 'video_source')) !== []): ?>
    <div class="card mb-3"><div class="card-body">
        <h2 class="h6">Списки этого источника</h2>
        <div class="form-text mb-2">Частые названия процедур и врачи в «Додати відео» при выборе этой папки. Один список можно выбрать у нескольких источников; правится в «Система → Списки».</div>
        <?= $this->render('@backend/views/lists/_slots', ['slots' => $slots, 'scope' => $model->listScope()]) ?>
    </div></div>
    <?php endif; ?>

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
