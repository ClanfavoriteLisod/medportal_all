<?php
// namespace backend\views\pacs

use yii\bootstrap5\ActiveForm;
use yii\helpers\Html;
use common\components\web\SecretField;
use common\components\web\ViewScript;

/** @var yii\web\View $this */
/** @var \Medportal\Pacs\Models\PacsServer $model */

$this->title = $model->isNewRecord ? 'Новый сервер PACS' : 'Сервер PACS: ' . $model->name;
$this->params['breadcrumbs'][] = ['label' => 'PACS', 'url' => ['index']];
$this->params['breadcrumbs'][] = $this->title;
?>
<div class="pacs-update">
    <h1><?= Html::encode($this->title) ?></h1>
    <p class="text-muted">
        Подключение к базе PACS (dcm4chee 2.x) для списка исследований пациента. Создайте в MySQL PACS отдельного пользователя только с правом
        <code>SELECT</code> на <code>pacsdb</code>, разрешённого с адреса этого сервера. Пароль хранится зашифрованным.
        Приёмники DICOM — свои у каждого сервера; AE title и порты не должны повторяться и между серверами.
    </p>

    <?php foreach (['success', 'danger'] as $type): ?>
        <?php if (Yii::$app->session->hasFlash($type)): ?>
            <div class="alert alert-<?= $type ?>"><?= Html::encode(Yii::$app->session->getFlash($type)) ?></div>
        <?php endif; ?>
    <?php endforeach; ?>

    <?php $form = ActiveForm::begin(); ?>
    <div class="card mb-3"><div class="card-body">
        <div class="row g-3">
            <div class="col-md-4"><?= $form->field($model, 'name')->textInput(['maxlength' => 64]) ?></div>
            <div class="col-md-2"><?= $form->field($model, 'priority')->textInput(['type' => 'number'])->hint('Меньше — раньше') ?></div>
            <div class="col-md-3"><?= $form->field($model, 'download_threads')->textInput(['type' => 'number', 'min' => 1, 'max' => 32])->hint('Не больше числа приёмников') ?></div>
            <div class="col-md-3 pt-4"><?= $form->field($model, 'active')->checkbox() ?></div>
            <div class="col-md-8"><?= $form->field($model, 'dsn')->textInput(['maxlength' => true, 'placeholder' => 'mysql:host=192.168.1.201;dbname=pacsdb'])->hint('Пример: mysql:host=192.168.1.201;dbname=pacsdb') ?></div>
            <div class="col-md-4"><?= $form->field($model, 'username')->textInput(['maxlength' => true, 'autocomplete' => 'off']) ?></div>
            <div class="col-md-4"><?= SecretField::render($this, $form, $model, 'newPassword', 'pacs', 'password') ?></div>
        </div>
    </div></div>

    <div class="card mb-3"><div class="card-body">
        <h2 class="h6">Версия PACS</h2>
        <div class="row g-3"><div class="col-md-6"><?= $form->field($model, 'db_schema')->dropDownList(['2' => 'dcm4chee 2.x', '5' => 'dcm4chee-arc 5.x'])->hint('От версии зависит, как читается база PACS (поиск, размер исследования). Неверный выбор даёт ошибку «таблица или столбец не найдены» — кнопка «Проверить» покажет, подходит ли выбор. Загрузки в PACS нет ни в одной версии.') ?></div></div>
    </div></div>

    <div class="card mb-3"><div class="card-body">
        <h2 class="h6">Способ скачивания исследований</h2>
        <div class="row g-3 mb-2"><div class="col-md-6"><?= $form->field($model, 'engine')->dropDownList(['python' => 'C-MOVE: Python dicomtools cmove', 'dicomweb' => 'DICOMweb: Python dicomtools wado (нужен PACS с DICOMweb)'])->hint('Выбор действует только для этого сервера. Параметры выбранного способа — на вкладке ниже.') ?></div></div>
        <p class="text-muted small mb-0">
            Python-утилита <code>dicomtools</code> (пакет <code>medportal/dicomtools</code>) принимает исследование в папку задания; Java не нужна. DICOMDIR (если включён в «Настройках системы» → <code>archive.make_dicomdir</code>) создаёт та же утилита.
            Число одновременных скачиваний с этого сервера — поле «Одновременных скачиваний» выше (не больше числа включённых приёмников).
            Каталоги скачивания и готовых архивов общие для всех серверов — в «Настройках системы» (<code>pacs.spool_dir</code>, <code>pacs.archive_dir</code>); по умолчанию — на диске данных (<code>runtime/storage_disk</code>).
        </p>
    </div></div>

    <div class="card mb-3" id="dl-tabs" data-engine="<?= Html::encode($model->engine) ?>">
        <div class="card-header">
            <ul class="nav nav-tabs card-header-tabs">
                <li class="nav-item"><button type="button" class="nav-link" data-tab="python">C-MOVE</button></li>
                <li class="nav-item"><button type="button" class="nav-link" data-tab="dicomweb">DICOMweb</button></li>
            </ul>
        </div>
        <div class="card-body">
            <div class="dl-pane" data-pane="python">
                <p class="text-muted small">PACS присылает файлы на наш приёмник (команда C-MOVE): нужны адрес, порт и AE title PACS, а также приёмники ниже.</p>
                <div class="row g-3">
                    <div class="col-md-4"><?= $form->field($model, 'dicom_host')->textInput(['placeholder' => '192.168.1.201']) ?></div>
                    <div class="col-md-2"><?= $form->field($model, 'dicom_port')->textInput() ?></div>
                    <div class="col-md-3"><?= $form->field($model, 'dicom_aet')->textInput(['maxlength' => 16]) ?></div>
                </div>
            </div>
            <div class="dl-pane" data-pane="dicomweb">
                <p class="text-muted small">Нужен PACS с DICOMweb (например, dcm4chee-arc 5.x), запросы WADO-RS. Пароль и токен хранятся зашифрованными и в форме не показываются; если токен задан, логин и пароль не используются.</p>
                <?= $form->field($model, 'web_url')->textInput(['placeholder' => 'http://192.168.1.201:8080/dcm4chee-arc/aets/DCM4CHEE/rs']) ?>
                <div class="row g-2">
                    <div class="col-md-4"><?= $form->field($model, 'web_user')->textInput(['autocomplete' => 'off']) ?></div>
                    <div class="col-md-4"><?= SecretField::render($this, $form, $model, 'newWebPassword', 'pacs', 'web_password') ?></div>
                    <div class="col-md-4"><?= SecretField::render($this, $form, $model, 'newWebToken', 'pacs', 'web_token') ?></div>
                </div>
            </div>
        </div>
    </div>

    <div class="card mb-3"><div class="card-body">
        <h2 class="h6">Приёмники (AE title и порт)</h2>
        <p class="text-muted small">
            Каждое скачивание занимает один приёмник из списка. При C-MOVE зарегистрируйте в PACS каждый приёмник: AE title, адрес этого сервера и порт; порты должны быть открыты для сервера PACS.
            При DICOMweb регистрация в PACS не нужна — приёмник служит только слотом, ограничивающим число одновременных скачиваний.
        </p>
        <div id="receivers">
            <?php foreach ($receivers as $i => $r): ?>
                <div class="row g-2 mb-2 receiver-row">
                    <div class="col-md-3"><?= Html::textInput("receivers[$i][aet]", $r['aet'], ['class' => 'form-control', 'placeholder' => 'AE title', 'maxlength' => 16]) ?></div>
                    <div class="col-md-2"><?= Html::textInput("receivers[$i][port]", $r['port'], ['class' => 'form-control', 'placeholder' => 'порт']) ?></div>
                    <div class="col-md-3 pt-1"><?= Html::checkbox("receivers[$i][active]", !empty($r['active']), ['label' => 'включён', 'value' => 1, 'uncheck' => 0]) ?><?= !empty($r['busy']) ? ' <span class="badge text-bg-info">занят</span>' : '' ?></div>
                    <div class="col-md-2"><button type="button" class="btn btn-outline-danger btn-sm remove-receiver">Удалить</button></div>
                </div>
            <?php endforeach; ?>
        </div>
        <button type="button" class="btn btn-outline-secondary btn-sm" id="add-receiver">Добавить приёмник</button>
    </div></div>

    <div class="card mb-3"><div class="card-body">
        <h2 class="h6">Быстрый просмотр (WADO)</h2>
        <p class="text-muted small mb-2">Только для просмотра изображений в браузере; на способ скачивания не влияет.</p>
        <?= $form->field($model, 'wado_url')->textInput(['placeholder' => 'http://192.168.1.201:8080/wado']) ?>
    </div></div>

    <?= Html::submitButton('Сохранить', ['class' => 'btn btn-primary']) ?>
    <?= Html::a('К списку', ['index'], ['class' => 'btn btn-link']) ?>
    <?php ActiveForm::end(); ?>

</div>
<?php
ViewScript::js($this, '@backend/assets/js/pacs-index.js');

