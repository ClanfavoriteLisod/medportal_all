<?php
// namespace backend\views\storage

use yii\bootstrap5\ActiveForm;
use yii\helpers\Html;
use common\components\web\SecretField;
use common\components\web\ViewScript;

/** @var yii\web\View $this */
/** @var common\models\StorageProfile $model */
/** @var array<string,string> $drivers */
/** @var array<string,string> $purposes */
/** @var array<string,string> $encryptions */

$this->title = $model->isNewRecord ? 'Новый профиль хранилища' : 'Профиль: ' . $model->name;
$this->params['breadcrumbs'][] = ['label' => 'Хранилище', 'url' => ['index']];
$this->params['breadcrumbs'][] = $this->title;
?>
<div class="storage-form">
    <h1><?= Html::encode($this->title) ?></h1>
    <?php $form = ActiveForm::begin(); ?>
    <?php if ($model->hasErrors()): ?><div class="alert alert-danger"><?= Html::errorSummary($model, ['header' => false]) ?></div><?php endif; ?>

    <div class="card mb-3"><div class="card-body">
        <div class="row g-3">
            <div class="col-md-4"><?= $form->field($model, 'name')->textInput(['maxlength' => true])->hint('Как профиль называется в списках, например «S3 основной».') ?></div>
            <div class="col-md-3"><?= $form->field($model, 'code')->textInput(['maxlength' => true])->hint('Короткий код (латиница, цифры, «-», «_»). Попадает в записи и в команды порталу; на портале профиль заводится с тем же кодом.') ?></div>
            <div class="col-md-5"><?= $form->field($model, 'note')->textInput(['maxlength' => true]) ?></div>
        </div>
        <div class="row g-3">
            <div class="col-md-5"><?= $form->field($model, 'purpose')->dropDownList($purposes)->hint('Основное — архивы исследований и документы. Буфер — отправки от пациентов. У каждого назначения свой активный профиль.') ?></div>
            <div class="col-md-4"><?= $form->field($model, 'driver')->dropDownList($drivers, ['id' => 'sp-driver']) ?></div>
        </div>
    </div></div>

    <div class="card mb-3" id="sp-s3"><div class="card-body">
        <h2 class="h6">Amazon S3</h2>
        <div class="row g-3">
            <div class="col-md-4"><?= $form->field($model, 'bucket')->textInput(['maxlength' => true]) ?></div>
            <div class="col-md-3"><?= $form->field($model, 'region')->textInput(['maxlength' => true, 'placeholder' => 'eu-north-1']) ?></div>
            <div class="col-md-5"><?= $form->field($model, 'prefix')->textInput(['maxlength' => true])->hint('Необязательно: все ключи пойдут под этим префиксом (например, prod/).') ?></div>
            <div class="col-md-4"><?= $form->field($model, 'access_key')->textInput(['maxlength' => true, 'autocomplete' => 'off'])->hint('Пусто — права берутся из роли сервера (IAM role).') ?></div>
            <div class="col-md-4"><?= SecretField::render($this, $form, $model, 'newSecret', 'storage', 'secret') ?></div>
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
            <div class="col-md-4"><?= $form->field($model, 'access_key', ['inputOptions' => ['id' => 'sp-r2-key']])->textInput(['maxlength' => true, 'autocomplete' => 'off'])->hint('Access Key ID из R2 → Manage API tokens.') ?></div>
            <div class="col-md-4"><?= SecretField::render($this, $form, $model, 'newSecret', 'storage', 'secret', ['id' => 'sp-r2-secret'], $model->secret ? null : 'Secret Access Key; хранится зашифрованным.') ?></div>
            <div class="col-md-4"><?= $form->field($model, 'prefix', ['inputOptions' => ['id' => 'sp-r2-prefix']])->textInput(['maxlength' => true])->hint('Необязательно: префикс ключей (например, prod/).') ?></div>
        </div>
        <p class="small text-muted mb-0">R2 шифрует данные сам, регион — auto. Для буфера пациентов в бакете нужно CORS-правило (PUT, заголовок Content-Type, ETag в ответе) с адреса портала — docs/CLOUDFLARE-R2.md.</p>
    </div></div>

    <div class="card mb-3" id="sp-local"><div class="card-body">
        <h2 class="h6">Локальный диск</h2>
        <div class="alert alert-info small">
            Файлы лежат на диске сервера клиники. Чтобы пациент мог скачивать их с портала (в том числе на внешнем хостинге), укажите ниже адрес клиники, доступный из
            интернета: портал выдаст пациенту подписанную ссылку на этот адрес, и файл отдаст клиника. К клинике портал не обращается — по ссылке идёт браузер пациента.
            Наружу достаточно открыть только путь <code>/storage-local/download</code>; ссылка действует ограниченное время и защищена подписью.
            Ключ подписи создаётся и передаётся порталу автоматически.
        </div>
        <?= $form->field($model, 'local_root')->textInput(['maxlength' => true, 'placeholder' => '@core-runtime/storage_disk/storage/data'])->hint('Абсолютный путь или алиас, например @core-runtime/storage_disk/storage/data (на диске данных; без диска запись ждёт его подключения).') ?>
        <?= $form->field($model, 'endpoint', ['inputOptions' => ['id' => 'sp-local-endpoint']])->textInput(['maxlength' => true, 'placeholder' => 'https://medportal.example.com'])->hint('Адрес клиники для скачивания пациентом, https://хост[:порт]. Пусто — портал не сможет выдать ссылку (годится, только если портал стоит на этом же сервере и видит тот же каталог). Только для основного хранилища.') ?>
    </div></div>

    <div class="card mb-3"><div class="card-body">
        <h2 class="h6">Доступ портала пациента</h2>
        <p class="small text-muted">Портал сам ничего не настраивает: профиль и ключ передаются ему отсюда. Для основного хранилища порталу нужен отдельный ключ <strong>только на чтение</strong> (IAM-пользователь <code>portal-storage</code>, см. docs/AWS-S3.md); для буфера — ключ с записью только в этот бакет (пациенты загружают туда файлы; для докачки больших ZIP ключу нужны ещё <code>s3:AbortMultipartUpload</code> и <code>s3:ListMultipartUploadParts</code>). Ключ клиники с правом записи порталу не передаётся. Пустой ключ — портал использует права своей роли сервера.</p>
        <div class="row g-3">
            <div class="col-md-3 pt-4"><?= $form->field($model, 'portal_sync')->checkbox() ?></div>
            <div class="col-md-4"><?= $form->field($model, 'portal_access_key')->textInput(['maxlength' => true, 'autocomplete' => 'off']) ?></div>
            <div class="col-md-4"><?= SecretField::render($this, $form, $model, 'newPortalSecret', 'storage', 'portal_secret') ?></div>
        </div>
    </div></div>

    <?= Html::submitButton('Сохранить', ['class' => 'btn btn-primary']) ?>
    <?= Html::a('Отмена', ['index'], ['class' => 'btn btn-link']) ?>
    <?php ActiveForm::end(); ?>
</div>
<?php ViewScript::js($this, '@backend/assets/js/storage-form.js'); ?>
