<?php
// namespace frontend\views\patient

use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var common\models\Patient $patient */
/** @var array $pacs исследования PACS */
/** @var common\models\PortalServer|null $portal сервер портала */
/** @var common\models\PortalShare[] $shares ссылки на исследования: выданные клиникой и те, которыми пациент поделился */
?>
    <?php
    // два блока: ссылки клиники (по одной на подтверждённое исследование; срок — срок хранения архива) и ссылки, которыми пациент поделился (со своим сроком)
    $clinic = \common\components\cabinet\GuestLinks::rows((int) $patient->id, $pacs['studies'] ?? []);
    $labels = \common\components\patient\EventText::labels($patient->id, array_merge(array_map(static fn ($x) => (string) $x['share']->study_uid, $clinic), array_map(static fn ($x) => (string) $x->study_uid, $shares)));
    ?>
    <?php \common\components\web\ViewScript::js($this, '@frontend/assets/js/patient-qr.js'); // QR-коды ссылок (скрипт один и для входа в кабинет) ?>
    <div data-pv-block="portal-shares">
    <?php if (!empty($clinic)): ?>
        <div class="card mb-3"><div class="card-body">
            <h2 class="h6"><?= Yii::t('medadmin', 'Ссылки клиники на исследования') ?></h2>
            <div class="row g-3">
            <?php foreach ($clinic as $r): $sh = $r['share']; $shUrl = $portal !== null && $r['state'] === 'active' ? $sh->url((string) $portal->url) : null; ?>
                <div class="col-xxl-4 col-lg-6"><div class="pv-sub"><div class="row g-3"><div class="col-sm-6">
                    <div class="mb-1">
                        <?php if ($r['state'] === 'active' && $patient->cabinet !== null && !$patient->cabinet->isActive()): ?><span class="badge text-bg-warning"><?= Yii::t('medadmin', 'не работает: кабинет закрыт') ?></span>
                        <?php elseif ($r['state'] === 'active'): ?><span class="badge text-bg-success"><?= Yii::t('medadmin', 'действует') ?></span>
                        <?php elseif ($r['state'] === 'expired'): ?><span class="badge text-bg-secondary"><?= Yii::t('medadmin', 'срок хранения истёк') ?></span>
                        <?php else: ?><span class="badge text-bg-secondary"><?= Yii::t('medadmin', 'закрыта') ?></span><?php endif; ?>
                        <span class="small text-muted"><?= Yii::t('medadmin', 'открыто {n}', ['n' => (int) $sh->opens()]) ?></span></div>
                    <div class="text-break mb-2"><strong><?= Html::encode(trim((string) $r['modality'] . ' ' . (string) $r['description']) ?: Yii::t('medadmin', 'Исследование')) ?></strong></div>
                    <dl class="pv-kv">
                        <dt><?= Yii::t('medadmin', 'Дата исследования') ?></dt><dd><?= $r['date'] !== null ? Html::encode(date('d.m.Y', (int) strtotime((string) $r['date']))) : '—' ?></dd>
                        <dt><?= Yii::t('medadmin', 'Серий / снимков') ?></dt><dd><?= ($r['series'] ?? '—') . ' / ' . ($r['images'] ?? '—') ?></dd>
                        <dt><?= Yii::t('medadmin', 'Размер архива') ?></dt><dd><?= $r['archive_size'] !== null ? Html::encode(\common\components\study\StudyPipeline::bytes((int) $r['archive_size'])) : '—' ?></dd>
                        <dt><?= Yii::t('medadmin', 'Срок') ?></dt><dd><?= $r['until'] !== null ? Html::encode(Yii::$app->formatter->asDatetime($r['until'], 'php:d.m.Y')) : '—' ?></dd>
                        <dt><?= Yii::t('medadmin', 'Документы') ?></dt><dd><?php if ($r['docs'] === []): ?><span class="text-muted"><?= Yii::t('medadmin', 'нет') ?></span><?php else: ?><?= implode('<br>', array_map(static fn ($d) => Html::encode($d['filename']), $r['docs'])) ?><?php endif; ?></dd>
                    </dl>
                    </div>
                    <div class="col-sm-6">
                    <?php if ($shUrl !== null): ?>
                    <div class="pv-cred">
                        <div class="d-flex justify-content-center mb-2"><div class="pv-qr" data-qr="<?= Html::encode($shUrl) ?>" data-label="<?= Html::encode(Yii::t('medadmin', 'QR-код ссылки на исследование')) ?>" title="<?= Html::encode(Yii::t('medadmin', 'QR-код ссылки на исследование')) ?>"></div></div>
                        <div class="pv-cred-main pv-cred-val"><code class="small user-select-all"><?= Html::encode($shUrl) ?></code></div>
                        <div class="form-text text-center mt-2"><?= Yii::t('medadmin', 'QR-код ссылки на исследование') ?>: <?= Yii::t('medadmin', 'наведите камеру телефона — исследование откроется без регистрации') ?></div>
                        <div class="pv-foot">
                            <button type="button" class="btn btn-outline-secondary btn-sm" data-url="<?= Html::encode($shUrl) ?>" onclick="navigator.clipboard&&navigator.clipboard.writeText(this.dataset.url)"><?= Yii::t('medadmin', 'Копировать') ?></button>
                            <?= Html::a(Yii::t('medadmin', 'Печать буклета'), ['study/booklet', 'id' => $patient->id, 'iuid' => $sh->study_uid], ['class' => 'btn btn-outline-primary btn-sm', 'data-booklet' => '1', 'data-mail' => \yii\helpers\Url::to(['study/booklet-email', 'id' => $patient->id, 'iuid' => $sh->study_uid])]) ?>
                        </div>
                    </div>
                    <?php endif; ?>
                    </div></div>
                </div></div>
            <?php endforeach; ?>
            </div>
        </div></div>
    <?php endif; ?>
    <?php if (!empty($shares)): ?>
        <div class="card mb-3"><div class="card-body">
            <h2 class="h6"><?= Yii::t('medadmin', 'Ссылки, которыми пациент поделился') ?></h2>
            <div class="row g-3">
            <?php foreach ($shares as $sh): $shUrl = $portal !== null ? $sh->url((string) $portal->url) : null; ?>
                <div class="col-xl-4 col-md-6"><div class="pv-sub">
                    <div class="mb-1">
                        <?php if ($sh->isActive()): ?><span class="badge text-bg-success"><?= Yii::t('medadmin', 'действует') ?></span>
                        <?php elseif ($sh->revoked_at): ?><span class="badge text-bg-secondary"><?= Yii::t('medadmin', 'закрыта') ?></span>
                        <?php elseif ($sh->suspended_at): ?><span class="badge text-bg-warning" title="<?= Html::encode(Yii::t('medadmin', 'Исследование скрыто: на портале ссылки нет. Подтвердите исследование снова — ссылка заработает, если её срок не истёк.')) ?>"><?= Yii::t('medadmin', 'приостановлена') ?></span>
                        <?php else: ?><span class="badge text-bg-secondary"><?= Yii::t('medadmin', 'истёк срок') ?></span><?php endif; ?>
                        <span class="small text-muted"><?= Yii::t('medadmin', 'открыто {n}', ['n' => (int) $sh->opens()]) ?></span></div>
                    <div class="small"><?= Yii::t('medadmin', 'Создано {date}', ['date' => Html::encode(Yii::$app->formatter->asDatetime((int) $sh->created_at, 'php:d.m.Y H:i'))]) ?><br><?= Yii::t('medadmin', 'До {date}', ['date' => Html::encode(Yii::$app->formatter->asDatetime((int) $sh->expires_at, 'php:d.m.Y H:i'))]) ?></div>
                    <div class="small text-break mt-1"><strong><?= Html::encode($labels[$sh->study_uid] ?? Yii::t('medadmin', 'Исследование')) ?></strong></div>
                    <?php if ($sh->isActive()): ?>
                    <div class="pv-foot">
                        <?php if ($shUrl !== null): ?>
                            <button type="button" class="btn btn-sm btn-outline-secondary" data-url="<?= Html::encode($shUrl) ?>" onclick="navigator.clipboard&&navigator.clipboard.writeText(this.dataset.url)"><?= Yii::t('medadmin', 'Копировать') ?></button>
                        <?php endif; ?>
                        <?php if (\frontend\components\Cabinet::can('cabinet/share-close')): ?>
                        <?= Html::beginForm(['cabinet/share-close', 'id' => $patient->id, 'study' => $sh->study_uid, 'tag' => $sh->tag], 'post', ['class' => 'm-0', 'onsubmit' => 'return confirm(' . json_encode(Yii::t('medadmin', 'Закрыть эту ссылку? Врач больше не сможет по ней зайти.'), JSON_UNESCAPED_UNICODE | JSON_HEX_APOS | JSON_HEX_QUOT) . ')']) ?>
                            <button class="btn btn-sm btn-outline-danger"><?= Yii::t('medadmin', 'Закрыть') ?></button>
                        <?= Html::endForm() ?>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>
                </div></div>
            <?php endforeach; ?>
            </div>
        </div></div>
    <?php endif; ?>

    </div>