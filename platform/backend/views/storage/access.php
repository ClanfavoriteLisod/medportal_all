<?php
// namespace backend\views\storage

use common\components\storage\StorageProfileConfig;
use common\components\web\SecretField;
use common\models\StorageAccess;
use yii\bootstrap5\ActiveForm;
use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var common\models\StorageProfile $profile */
/** @var common\models\StorageAccess $model форма: новый или изменяемый доступ */
/** @var common\models\StorageAccess[] $accesses */

$this->title = 'Доступы: ' . $profile->name;
$this->params['breadcrumbs'][] = ['label' => 'Хранилища', 'url' => ['index']];
$this->params['breadcrumbs'][] = $this->title;
$local = StorageProfileConfig::driver((string) $profile->driver) === 'local';
?>
<div class="storage-access">
    <h1><?= Html::encode($this->title) ?></h1>
    <?php foreach (['success', 'danger'] as $type): ?>
        <?php if (Yii::$app->session->hasFlash($type)): ?>
            <div class="alert alert-<?= $type ?>"><?= Html::encode(Yii::$app->session->getFlash($type)) ?></div>
        <?php endif; ?>
    <?php endforeach; ?>

    <p class="text-muted">
        <?php if ($local): ?>
            У локального хранилища доступ — ключ подписи ссылок: им подписываются ссылки на скачивание, его же получает сервер, который выдаёт ссылки
            на этот диск. Ссылка всегда только на чтение.
        <?php else: ?>
            Ключи доступа к хранилищу. <strong>Основной</strong> — им работает само приложение. Остальные выбираются в «Назначениях» для другой стороны
            (например, ключ только на чтение для сайта, который выдаёт ссылки). Смена ключа без простоя: добавьте новый доступ, сделайте его основным
            (или выберите в назначении), проверьте и удалите старый.
        <?php endif; ?>
    </p>

    <div class="card mb-3"><div class="card-body p-0">
        <table class="table mb-0 align-middle">
            <thead><tr><th class="ps-3">Доступ</th><th>Режим</th><th>Ключ</th><th></th><th class="pe-3"></th></tr></thead>
            <tbody>
            <?php foreach ($accesses as $a): ?>
                <tr>
                    <td class="ps-3"><strong><?= Html::encode($a->name) ?></strong><?= $a->note ? '<div class="small text-muted">' . Html::encode($a->note) . '</div>' : '' ?></td>
                    <td class="small"><?= Html::encode(StorageAccess::MODES[$a->mode] ?? $a->mode) ?></td>
                    <td class="small"><code><?= Html::encode($a->access_key ?: ($local ? 'ключ подписи' : '—')) ?></code></td>
                    <td><?= (int) $profile->access_id === (int) $a->id ? '<span class="badge text-bg-success">основной</span>' : '' ?></td>
                    <td class="pe-3 text-nowrap">
                        <?= Html::beginForm(['access-test', 'id' => $a->id], 'post', ['class' => 'd-inline']) ?><?= Html::submitButton('Проверить', ['class' => 'btn btn-sm btn-outline-secondary']) ?><?= Html::endForm() ?>
                        <?php if ((int) $profile->access_id !== (int) $a->id): ?>
                            <?= Html::beginForm(['access-main', 'id' => $a->id], 'post', ['class' => 'd-inline']) ?><?= Html::submitButton('Сделать основным', ['class' => 'btn btn-sm btn-outline-success', 'data-confirm' => 'Приложение будет работать с хранилищем этим доступом. Продолжить?']) ?><?= Html::endForm() ?>
                        <?php endif; ?>
                        <?= Html::a('Изменить', ['access', 'id' => $profile->id, 'edit' => $a->id], ['class' => 'btn btn-sm btn-outline-primary']) ?>
                        <?= Html::beginForm(['access-delete', 'id' => $a->id], 'post', ['class' => 'd-inline']) ?><?= Html::submitButton('Удалить', ['class' => 'btn btn-sm btn-outline-danger', 'data-confirm' => 'Удалить доступ?']) ?><?= Html::endForm() ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if ($accesses === []): ?>
                <tr><td colspan="5" class="ps-3 text-muted"><?= $local ? 'Ключа подписи нет: ссылки подписываются файлом рядом с каталогом. Он создаётся сам, когда задан публичный адрес.' : 'Доступов нет: приложение работает с правами роли сервера (IAM role).' ?></td></tr>
            <?php endif; ?>
            </tbody>
        </table>
    </div></div>

    <h2 class="h5"><?= $model->isNewRecord ? 'Новый доступ' : 'Доступ: ' . Html::encode($model->name) ?></h2>
    <?php $form = ActiveForm::begin(); ?>
    <?php if ($model->hasErrors()): ?><div class="alert alert-danger"><?= Html::errorSummary($model, ['header' => false]) ?></div><?php endif; ?>
    <div class="card mb-3"><div class="card-body">
        <div class="row g-3">
            <div class="col-md-4"><?= $form->field($model, 'name')->textInput(['maxlength' => true])->hint('Например «Основной», «Портал (чтение)».') ?></div>
            <div class="col-md-3"><?= $form->field($model, 'mode')->dropDownList(StorageAccess::MODES)->hint('Какие права у ключа в самом хранилище: здесь только отметка, права задаются у провайдера.') ?></div>
            <div class="col-md-5"><?= $form->field($model, 'note')->textInput(['maxlength' => true]) ?></div>
            <?php if (!$local): ?>
                <div class="col-md-4"><?= $form->field($model, 'access_key')->textInput(['maxlength' => true, 'autocomplete' => 'off']) ?></div>
            <?php endif; ?>
            <div class="col-md-4"><?= SecretField::render($this, $form, $model, 'newSecret', 'storage', 'secret', [], $local ? 'Ключ подписи ссылок; тот же должен быть у сервера, который выдаёт ссылки.' : null) ?></div>
        </div>
    </div></div>
    <?= Html::submitButton('Сохранить', ['class' => 'btn btn-primary']) ?>
    <?php if (!$model->isNewRecord): ?><?= Html::a('Отмена', ['access', 'id' => $profile->id], ['class' => 'btn btn-link']) ?><?php endif; ?>
    <?php ActiveForm::end(); ?>
</div>
