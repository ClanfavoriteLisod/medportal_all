<?php
// namespace frontend\modules\medadmin\views\patient

use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var common\models\PatientCabinet|null $cab кабинет пациента */
/** @var common\models\Patient $patient */
?>
    <div class="col-xl-4 col-md-6"><div class="pv-sub d-flex flex-column h-100">
        <div class="pv-cap"><?= Yii::t('medadmin', 'Кабинет') ?></div>
                <div class="mb-2"><?= $cab->isActive() ? '<span class="badge text-bg-success">' . Yii::t('medadmin', 'Открыт') . '</span>' : '<span class="badge text-bg-danger">' . Yii::t('medadmin', 'Закрыт') . '</span>' ?></div>
                <dl class="pv-kv">
                    <dt><?= Yii::t('medadmin', 'Зарегистрирован') ?></dt><dd><?= Html::encode($cab->created_at ? Yii::$app->formatter->asDatetime((int) $cab->created_at, 'php:d.m.Y H:i') : '—') ?></dd>
                    <dt><?= Yii::t('medadmin', 'Пароль выдан') ?></dt><dd><?= Html::encode($cab->password_at ? Yii::$app->formatter->asDatetime((int) $cab->password_at, 'php:d.m.Y H:i') : '—') ?></dd>
                    <dt><?= Yii::t('medadmin', 'Пациент сменил пароль') ?></dt><dd><?= Html::encode($cab->password_changed_at ? Yii::$app->formatter->asDatetime((int) $cab->password_changed_at, 'php:d.m.Y H:i') : '—') ?></dd>
                    <dt><?= Yii::t('medadmin', 'Ссылка выдана') ?></dt><dd><?= Html::encode($cab->link_at ? Yii::$app->formatter->asDatetime((int) $cab->link_at, 'php:d.m.Y H:i') : '—') ?></dd>
                </dl>
                <div class="form-text mb-2"><?= (bool) Yii::$app->settings->get('cabinet.allow_block') ? Yii::t('medadmin', 'Закрытый кабинет не пускает пациента: открытые сеансы закрываются. Удаление убирает кабинет, архивы, документы и отправки пациента из хранилищ и с портала; PACS и МИС не затрагиваются.') : Yii::t('medadmin', 'Удаление убирает кабинет, архивы, документы и отправки пациента из хранилищ и с портала; PACS и МИС не затрагиваются. Удалённый кабинет сам заново не создаётся.') ?></div>
                <div class="pv-foot">
                    <?php if (\frontend\modules\medadmin\Module::can('cabinet/portal-open')): ?>
                    <?= Html::beginForm(['cabinet/portal-open', 'id' => $patient->id], 'post', ['target' => '_blank']) ?>
                    <?= Html::submitButton(Yii::t('medadmin', 'Открыть как пациент'), ['class' => 'btn btn-outline-primary btn-sm', 'disabled' => !$cab->isActive(), 'title' => $cab->isActive() ? Yii::t('medadmin', 'Откроется в новой вкладке; вход записывается в журнал действий') : Yii::t('medadmin', 'Кабинет закрыт')]) ?>
                    <?= Html::endForm() ?>
                    <?php endif; ?>
                    <?php if (\frontend\modules\medadmin\Module::can('cabinet/cabinet-status') && (!$cab->isActive() || (bool) Yii::$app->settings->get('cabinet.allow_block'))): // закрывать — если разрешено настройкой; закрытый открыть можно всегда ?>
                    <?= Html::beginForm(['cabinet/cabinet-status', 'id' => $patient->id], 'post') ?>
                    <?= Html::hiddenInput('status', $cab->isActive() ? 'blocked' : 'active') ?>
                    <?= Html::submitButton($cab->isActive() ? Yii::t('medadmin', 'Закрыть кабинет') : Yii::t('medadmin', 'Открыть кабинет'), ['class' => 'btn btn-outline-warning btn-sm', 'data-confirm' => $cab->isActive() ? Yii::t('medadmin', 'Закрыть кабинет? Пациент не сможет войти, открытые сеансы закроются.') : Yii::t('medadmin', 'Открыть кабинет?')]) ?>
                    <?= Html::endForm() ?>
                    <?php endif; ?>
                    <?php if (\frontend\modules\medadmin\Module::can('cabinet/cabinet-delete')): ?>
                    <?= Html::beginForm(['cabinet/cabinet-delete', 'id' => $patient->id], 'post') ?>
                    <?= Html::submitButton(Yii::t('medadmin', 'Удалить'), ['class' => 'btn btn-outline-danger btn-sm', 'data-confirm' => Yii::t('medadmin', 'Удалить кабинет? Будет удалён кабинет пациента на портале и всё, что для него подготовлено: архивы исследований, документы и файлы, присланные пациентом, — из хранилищ и с портала. Исследования в PACS и данные в МИС не затрагиваются. Это необратимо.')]) ?>
                    <?= Html::endForm() ?>
                    <?php endif; ?>
                </div>
    </div></div>
