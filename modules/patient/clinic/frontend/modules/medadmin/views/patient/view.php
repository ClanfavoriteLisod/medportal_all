<?php
// namespace frontend\modules\medadmin\views\patient

use common\components\web\ViewScript;
use common\modules\ModuleRegistry;
use frontend\modules\medadmin\Module;
use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var frontend\modules\medadmin\components\PatientCard $card данные карточки (загружаются по первому обращению блока) */

$patient = $card->patient;
$this->title = $patient->fullname ?: Yii::t('medadmin', 'Пациент {moid}', ['moid' => $patient->moid]);
$this->params['breadcrumbs'][] = ['label' => Yii::t('medadmin', 'Пациенты'), 'url' => ['index']];
$this->params['breadcrumbs'][] = $this->title;

// Вкладки — блоки включённых модулей (AppModule::blocks(), экран medadmin.patient) по порядку; у рабочего места — только выбранные; нет права действия блока
// (backend → Группы доступа) или блок сам не нужен (например, приём от пациентов выключен) — вкладки нет.
$blocks = [];
foreach (ModuleRegistry::blocks('medadmin.patient') as $key => $block) {
    $route = $block->route();
    if (($route === null || Module::can($route)) && $block->visible($card)) {
        $blocks[$key] = $block;
    }
}
$firstTab = (string) array_key_first($blocks);
?>
<div class="medadmin-patient-view ma-page">
<?= $this->render('_header', ['branches' => $card->branches(), 'patient' => $patient, 'primaryCard' => $card->primaryCard()]) ?>
<div id="pv-notice"><?= $this->render('_notice', ['notice' => \common\components\consent\ConsentGate::notice((int) $patient->id), 'tone' => \common\components\consent\ConsentGate::noticeTone((int) $patient->id)]) ?></div>

    <?php /* success и warning уже показывает общий макет (сверху страницы); здесь — только danger, которого в макете нет */ ?>
    <?php if (Yii::$app->session->hasFlash('danger')): ?>
        <div class="alert alert-danger ma-flash" role="alert"><?= Html::encode(Yii::$app->session->getFlash('danger')) ?></div>
    <?php endif; ?>

    <?php // опубликовано пациенту без кабинета, а сам кабинет не создаётся (удалён сотрудником / пациент против портала) — вопрос (CabinetAuto)
    $ask = Yii::$app->session->getFlash('cabinet-ask');
    if (is_array($ask) && (int) ($ask['patient'] ?? 0) === (int) $patient->id && $patient->cabinet === null && is_file(Yii::getAlias('@frontend/modules/medadmin/views/patient/_cabinet-ask.php'))): ?>
        <?= $this->render('_cabinet-ask', ['patient' => $patient, 'ask' => $ask]) ?>
    <?php endif; ?>

    <div class="card pv-tabsbar"><ul class="nav nav-tabs" id="pv-tabs">
        <?php foreach ($blocks as $key => $block): $badge = $block->badge($card); ?>
            <li class="nav-item"><a class="nav-link<?= $key === $firstTab ? ' active' : '' ?>" href="#pv-<?= Html::encode($key) ?>" data-pv-tab="<?= Html::encode($key) ?>"><?= Html::encode($block->label()) ?><?= $badge !== null ? ' <span class="badge text-bg-' . Html::encode($badge[1]) . '">' . Html::encode($badge[0]) . '</span>' : '' ?></a></li>
        <?php endforeach; ?>
        <li class="nav-item ms-auto align-self-center small text-muted" id="pv-live" title="<?= Yii::t('medadmin', 'Статусы на странице обновляются сами, перезагружать её не нужно') ?>"></li>
    </ul></div>

<?php foreach ($blocks as $block): ?>
<?= $block->render($this, $card) ?>

<?php endforeach; ?>
</div>
<div class="modal fade" id="booklet-modal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header py-2">
                <h5 class="modal-title"><?= Yii::t('medadmin', 'Печать буклета') ?></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?= Html::encode(Yii::t('medadmin', 'Закрыть')) ?>"></button>
            </div>
            <div class="modal-body p-0"><iframe id="booklet-frame" title="<?= Html::encode(Yii::t('medadmin', 'Печать буклета')) ?>" style="width:100%;height:75vh;border:0;display:block;background:#fff"></iframe></div>
            <div class="modal-footer py-2">
                <span id="booklet-msg" class="small me-auto" role="status"></span>
                <button type="button" class="btn btn-outline-secondary btn-sm" id="booklet-mail-me"><?= Yii::t('medadmin', 'Отправить на почту мне') ?></button>
                <button type="button" class="btn btn-outline-primary btn-sm" id="booklet-mail"><?= Yii::t('medadmin', 'Отправить на почту пациенту') ?></button>
            </div>
        </div>
    </div>
</div>
<?php
$pid = (int) $patient->id;
$fastMs = 1000 * max(1, min(60, (int) Yii::$app->settings->get('medadmin.refresh_seconds')));
$slowMs = max(10000, $fastMs * 5);
ViewScript::js($this, '@frontend/modules/medadmin/assets/js/datepicker.js'); // календарь полей даты
ViewScript::js($this, '@frontend/modules/medadmin/assets/js/live.js');
ViewScript::js($this, '@frontend/modules/medadmin/assets/js/patient-view.js', ['pid' => $pid, 'firstTab' => $firstTab, 'fastMs' => $fastMs, 'slowMs' => $slowMs, 'liveUrl' => \yii\helpers\Url::to(['live/ticket']), 'blockUrl' => \yii\helpers\Url::to(['patient/study-block']), 'feedUrl' => \yii\helpers\Url::to(['patient/feed'])]);
?>
