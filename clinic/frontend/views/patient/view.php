<?php
// namespace frontend\views\patient

use Medportal\Core\Web\ViewScript;
use Medportal\Core\Modules\ModuleRegistry;
use frontend\components\Cabinet;
use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var frontend\components\PatientCard $card данные карточки (загружаются по первому обращению блока) */

$patient = $card->patient;
$this->title = $patient->fullname ?: Yii::t('medadmin', 'Пациент {moid}', ['moid' => $patient->moid]);
$this->params['breadcrumbs'][] = ['label' => Yii::t('medadmin', 'Пациенты'), 'url' => ['index']];
$this->params['breadcrumbs'][] = $this->title;

// Вкладки — блоки включённых модулей (AppModule::blocks(), экран medadmin.patient) по порядку; нет права действия блока
// (backend → Группы доступа) или блок сам не нужен (например, приём от пациентов выключен) — вкладки нет.
$blocks = [];
foreach (ModuleRegistry::blocks('medadmin.patient') as $key => $block) {
    $route = $block->route();
    if (($route === null || Cabinet::can($route)) && $block->visible($card)) {
        $blocks[$key] = $block;
    }
}
$firstTab = (string) array_key_first($blocks);
?>
<div class="medadmin-patient-view ma-page">
<?= $this->render('_header', ['branches' => $card->branches(), 'patient' => $patient, 'primaryCard' => $card->primaryCard()]) ?>
<div id="pv-notice"><?= $this->render('_notice', ['notice' => \common\components\consent\ConsentGate::notice((int) $patient->id), 'tone' => \common\components\consent\ConsentGate::noticeTone((int) $patient->id)]) ?></div>
<?= $this->render('_email-route', ['patient' => $patient]) ?>

    <?php /* success и warning уже показывает общий макет (сверху страницы); здесь — только danger, которого в макете нет */ ?>
    <?php if (Yii::$app->session->hasFlash('danger')): ?>
        <div class="alert alert-danger ma-flash" role="alert"><?= Html::encode(Yii::$app->session->getFlash('danger')) ?></div>
    <?php endif; ?>

    <?php // опубликовано пациенту без кабинета, а сам кабинет не создаётся (удалён сотрудником / пациент против портала) — вопрос (CabinetAuto)
    $ask = Yii::$app->session->getFlash('cabinet-ask');
    if (is_array($ask) && (int) ($ask['patient'] ?? 0) === (int) $patient->id && $patient->cabinet === null && is_file(Yii::getAlias('@frontend/views/patient/_cabinet-ask.php'))): ?>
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
<?php // дополнения карточки от модулей (точка patient.card-extra), напр. окно «Печать и отправка»
foreach (ModuleRegistry::extensions(\common\components\patient\PatientCardExtra::POINT) as $ext) {
    if ($ext['enabled'] && is_subclass_of($ext['class'], \common\components\patient\PatientCardExtra::class)) {
        echo (new $ext['class']())->render($this, $patient);
    }
} ?>
<?php
$pid = (int) $patient->id;
$fastMs = 1000 * max(1, min(60, (int) Yii::$app->settings->get('medadmin.refresh_seconds')));
$slowMs = max(10000, $fastMs * 5);
ViewScript::js($this, '@frontend/assets/js/datepicker.js'); // календарь полей даты
ViewScript::js($this, '@frontend/assets/js/live.js');
ViewScript::js($this, '@frontend/assets/js/steps-render.js'); // ход по шагам из живых обновлений
if (\frontend\components\Cabinet::can('study-export/create')) {
    ViewScript::js($this, '@frontend/assets/js/study-export.js'); // вкладка «Выгрузка для описания»: галочки
}
ViewScript::js($this, '@frontend/assets/js/patient-view.js', ['pid' => $pid, 'firstTab' => $firstTab, 'fastMs' => $fastMs, 'slowMs' => $slowMs, 'liveUrl' => \yii\helpers\Url::to(['patient/live-ticket']), 'liveVideo' => \frontend\components\Cabinet::can('video/index'), 'liveExport' => \frontend\components\Cabinet::can('study-export/create'), 'blockUrl' => \yii\helpers\Url::to(['patient/study-block']), 'feedUrl' => \yii\helpers\Url::to(['patient/feed'])]);
?>
