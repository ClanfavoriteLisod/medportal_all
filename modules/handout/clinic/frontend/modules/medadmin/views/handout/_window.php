<?php
// namespace frontend\modules\medadmin\views\handout
// Окно «Печать и отправка» карточки пациента: фрейм со страницей документа и панель отправки на почту (заполняет и отправляет handout.js).

use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var common\models\Patient $patient */
?>
<div class="modal fade" id="handout-modal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header py-2">
                <h5 class="modal-title"><?= Yii::t('medadmin', 'Печать буклета') ?></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?= Html::encode(Yii::t('medadmin', 'Закрыть')) ?>"></button>
            </div>
            <div class="modal-body p-0"><iframe id="handout-frame" title="<?= Html::encode(Yii::t('medadmin', 'Печать буклета')) ?>" style="width:100%;height:75vh;border:0;display:block;background:#fff"></iframe></div>
            <div class="modal-footer py-2 d-block">
                <div class="d-flex align-items-center gap-2" id="handout-actions">
                    <span id="handout-msg" class="small me-auto" role="status"></span>
                    <button type="button" class="btn btn-outline-secondary btn-sm" id="handout-mail-me"><?= Yii::t('medadmin', 'Отправить на почту мне') ?></button>
                    <button type="button" class="btn btn-outline-primary btn-sm" id="handout-mail"><?= Yii::t('medadmin', 'Отправить на почту пациенту') ?></button>
                </div>
                <?php // панель отправки (кнопки выше): формат и, для пациента, адрес; заполняет и отправляет handout.js
                $hoEmails = $patient->cabinet?->emails() ?? [];
                $hoActive = array_column(array_filter($hoEmails, static fn ($r) => $r['on']), 'email'); ?>
                <form class="d-none border rounded p-2" id="handout-send" autocomplete="off">
                    <div class="fw-semibold small mb-2" id="handout-send-title"></div>
                    <div class="d-flex flex-wrap align-items-center gap-3 mb-2">
                        <span class="small text-muted"><?= Yii::t('medadmin', 'Отправить как') ?>:</span>
                        <?php foreach (['letter' => Yii::t('medadmin', 'письмо'), 'pdf' => Yii::t('medadmin', 'письмо + PDF'), 'jpg' => Yii::t('medadmin', 'письмо + JPG')] as $code => $label): ?>
                            <label class="form-check form-check-inline mb-0"><input class="form-check-input" type="radio" name="format" value="<?= $code ?>"<?= $code === 'letter' ? ' checked' : '' ?>> <?= Html::encode($label) ?></label>
                        <?php endforeach; ?>
                    </div>
                    <div class="small text-muted mb-2" id="handout-hint"><?= Yii::t('medadmin', 'В письме — текст буклета и ссылка; PDF или JPG — тот же буклет файлом во вложении.') ?></div>
                    <div id="handout-send-attach" class="d-none mb-2"></div><?php // приложения (инструкция): галочки строит handout.js из данных страницы документа ?>
                    <div id="handout-send-to" class="mb-2">
                        <?php if ($hoEmails !== []): ?>
                            <label class="form-label small mb-1"><?= Yii::t('medadmin', 'Кому') ?></label>
                            <select class="form-select form-select-sm" name="recipient">
                                <?php if ($hoActive !== []): ?><option value="all"><?= Html::encode(Yii::t('medadmin', 'На все адреса для писем: {list}', ['list' => implode(', ', $hoActive)])) ?></option><?php endif; ?>
                                <?php foreach ($hoEmails as $r): ?><option value="<?= Html::encode($r['email']) ?>"><?= Html::encode($r['email'] . ($r['on'] ? '' : ' — ' . Yii::t('medadmin', 'письма на него не присылаются'))) ?></option><?php endforeach; ?>
                                <option value="new"><?= Yii::t('medadmin', 'Другой адрес…') ?></option>
                            </select>
                        <?php else: ?>
                            <input type="hidden" name="recipient" value="new">
                            <div class="small text-muted mb-1"><?= Yii::t('medadmin', 'В карточке пациента нет адресов электронной почты: укажите адрес.') ?></div>
                        <?php endif; ?>
                        <div class="mt-2<?= $hoEmails !== [] ? ' d-none' : '' ?>" data-ho-new>
                            <input type="email" class="form-control form-control-sm" name="email" placeholder="<?= Html::encode(Yii::t('medadmin', 'новый адрес, например name@example.com')) ?>">
                            <?php if ($patient->cabinet !== null): ?>
                                <label class="form-check mt-1 mb-0 small"><input class="form-check-input" type="checkbox" name="save" value="1"<?= (bool) Yii::$app->settings->get('cabinet.booklet_save_email') ? ' checked' : '' ?>> <?= Yii::t('medadmin', 'Сохранить адрес в карточке пациента (письма будут приходить и на него)') ?></label>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="d-flex gap-2 justify-content-end">
                        <button type="button" class="btn btn-outline-secondary btn-sm" id="handout-send-cancel"><?= Yii::t('medadmin', 'Отмена') ?></button>
                        <button type="submit" class="btn btn-primary btn-sm" id="handout-send-go"><?= Yii::t('medadmin', 'Отправить') ?></button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>
