<?php
// namespace backend\views\storage

use common\components\web\SecretField;
use common\components\web\ViewScript;
use yii\bootstrap5\ActiveForm;
use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var common\models\StorageProfile $model */
/** @var common\models\StorageAccess $access основной доступ (только при создании) */
/** @var array<string,string> $drivers */
/** @var array<string,string> $encryptions */

$this->title = $model->isNewRecord ? 'Новое хранилище' : 'Хранилище: ' . $model->name;
$this->params['breadcrumbs'][] = ['label' => 'Хранилища', 'url' => ['index']];
$this->params['breadcrumbs'][] = $this->title;
$keyHint = $model->isNewRecord ? 'Станет основным доступом (им работает приложение). Пусто — права роли сервера (IAM role). Другие ключи — потом, в «Доступах».' : null;
?>
<div class="storage-form">
    <h1><?= Html::encode($this->title) ?></h1>
    <?php $form = ActiveForm::begin(); ?>
    <?php if ($model->hasErrors()): ?><div class="alert alert-danger"><?= Html::errorSummary($model, ['header' => false]) ?></div><?php endif; ?>

    <div class="card mb-3"><div class="card-body">
        <div class="row g-3">
            <div class="col-md-4"><?= $form->field($model, 'name')->textInput(['maxlength' => true])->hint('Как хранилище называется в списках, например «R2 основное».') ?></div>
            <div class="col-md-3"><?= $form->field($model, 'code')->textInput(['maxlength' => true])->hint('Короткий код (латиница, цифры, «-», «_»). Попадает в записи; у записей с этим кодом файл ищется здесь.') ?></div>
            <div class="col-md-5"><?= $form->field($model, 'note')->textInput(['maxlength' => true]) ?></div>
        </div>
        <div class="row g-3">
            <div class="col-md-4"><?= $form->field($model, 'driver')->dropDownList($drivers, ['id' => 'sp-driver']) ?></div>
        </div>
    </div></div>

    <div class="card mb-3" id="sp-s3"><div class="card-body">
        <h2 class="h6">Amazon S3 (или совместимое)</h2>
        <div class="row g-3">
            <div class="col-md-4"><?= $form->field($model, 'bucket')->textInput(['maxlength' => true]) ?></div>
            <div class="col-md-3"><?= $form->field($model, 'region')->textInput(['maxlength' => true, 'placeholder' => 'eu-north-1']) ?></div>
            <div class="col-md-5"><?= $form->field($model, 'prefix')->textInput(['maxlength' => true])->hint('Необязательно: все ключи пойдут под этим префиксом (например, prod/).') ?></div>
            <?php if ($model->isNewRecord): ?>
                <div class="col-md-4"><?= $form->field($access, 'access_key')->textInput(['maxlength' => true, 'autocomplete' => 'off'])->hint($keyHint) ?></div>
                <div class="col-md-4"><?= SecretField::render($this, $form, $access, 'newSecret', 'storage', 'secret') ?></div>
            <?php endif; ?>
            <div class="col-md-4"><?= $form->field($model, 'encryption')->dropDownList($encryptions) ?></div>
            <div class="col-md-4"><?= $form->field($model, 'kms_key_id')->textInput(['maxlength' => true])->hint('Только для SSE-KMS.') ?></div>
            <div class="col-md-5"><?= $form->field($model, 'endpoint')->textInput(['maxlength' => true, 'placeholder' => 'https://…'])->hint('Только для S3-совместимых хранилищ (MinIO и т. п.); для Amazon S3 пусто.') ?></div>
            <div class="col-md-3 pt-4"><?= $form->field($model, 'path_style')->checkbox() ?></div>
        </div>
    </div></div>

    <div class="card mb-3" id="sp-r2"><div class="card-body">
        <h2 class="h6">Cloudflare R2</h2>
        <div class="row g-3">
            <div class="col-md-4"><?= $form->field($model, 'bucket', ['inputOptions' => ['id' => 'sp-r2-bucket']])->textInput(['maxlength' => true]) ?></div>
            <div class="col-md-8"><?= $form->field($model, 'endpoint', ['inputOptions' => ['id' => 'sp-r2-endpoint']])->textInput(['maxlength' => true, 'placeholder' => 'Account ID или https://<id>.r2.cloudflarestorage.com'])->hint('Account ID (R2 → Overview) или полный адрес; для юрисдикции ЕС — https://<id>.eu.r2.cloudflarestorage.com.') ?></div>
            <?php if ($model->isNewRecord): ?>
                <div class="col-md-4"><?= $form->field($access, 'access_key', ['inputOptions' => ['id' => 'sp-r2-key']])->textInput(['maxlength' => true, 'autocomplete' => 'off'])->hint('Access Key ID из R2 → Manage API tokens. Станет основным доступом.') ?></div>
                <div class="col-md-4"><?= SecretField::render($this, $form, $access, 'newSecret', 'storage', 'secret', ['id' => 'sp-r2-secret'], 'Secret Access Key; хранится зашифрованным.') ?></div>
            <?php endif; ?>
            <div class="col-md-4"><?= $form->field($model, 'prefix', ['inputOptions' => ['id' => 'sp-r2-prefix']])->textInput(['maxlength' => true])->hint('Необязательно: префикс ключей (например, prod/).') ?></div>
        </div>
        <p class="small text-muted mb-0">R2 шифрует данные сам, регион — auto. Если браузер пользователя загружает файлы прямо в бакет, нужно CORS-правило (PUT, заголовок Content-Type, ETag в ответе) с адреса сайта.</p>
    </div></div>

    <div class="card mb-3" id="sp-local"><div class="card-body">
        <h2 class="h6">Локальный диск</h2>
        <div class="alert alert-info small">
            Файлы лежат на диске этого сервера. Чтобы другой сервер (например, сайт на внешнем хостинге) мог выдавать на них ссылки, укажите адрес этого
            сервера, доступный из интернета: тот сервер выдаст пользователю подписанную ссылку на этот адрес, и файл отдаст этот сервер. Наружу достаточно
            открыть только путь <code>/storage-local/download</code>; ссылка действует ограниченное время и защищена подписью. Ключ подписи создаётся сам
            (доступ «Ключ подписи»).
        </div>
        <?= $form->field($model, 'local_root')->textInput(['maxlength' => true, 'placeholder' => '@core-runtime/storage_disk/storage/data'])->hint('Абсолютный путь или алиас, например @core-runtime/storage_disk/storage/data (на диске данных; без диска запись ждёт его подключения).') ?>
        <?= $form->field($model, 'endpoint', ['inputOptions' => ['id' => 'sp-local-endpoint']])->textInput(['maxlength' => true, 'placeholder' => 'https://files.example.com'])->hint('Публичный адрес для скачивания, https://хост[:порт]. Пусто — ссылки выдаёт только этот сервер.') ?>
    </div></div>

    <?= Html::submitButton('Сохранить', ['class' => 'btn btn-primary']) ?>
    <?= Html::a('Отмена', ['index'], ['class' => 'btn btn-link']) ?>
    <?php ActiveForm::end(); ?>
</div>
<?php ViewScript::js($this, '@core-pkg/backend/assets/js/storage-form.js'); ?>
