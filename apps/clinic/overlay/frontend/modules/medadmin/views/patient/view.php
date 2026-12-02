<?php
// namespace frontend\modules\medadmin\views\patient

use yii\helpers\Html;
use common\components\web\ViewScript;
use frontend\modules\medadmin\components\PatientViewHelper;

/** @var yii\web\View $this */
/** @var common\models\Patient $patient */
/** @var common\models\PatientMisCard[] $cards */
/** @var array<int,common\models\Branch> $branches */
/** @var array<int,array{staff_id:?string,user:?common\models\User,name:?string,mapped:bool}> $cardAdmins администратор по id карточки */
/** @var array<int,int> $viewerBranches подразделения текущего сотрудника */
/** @var array{configured:bool,ids:string[],studies:array,error:?string} $pacs */
/** @var array $docs документы пациента (PatientController::documentList) */
/** @var array $events история действий: ['cabinet'|'study'|'upload'|'doc' => ...] (PatientEvent::forPatient) */
/** @var common\models\PortalShare[] $shares ссылки на исследования, которыми пациент поделился */
/** @var common\models\PortalActivity[] $activity последние действия пациента на портале */
/** @var array<string,array{html:string,more:bool,next:int}> $feeds первые порции журналов вкладки «Активність» */
/** @var array $activityNames подписи исследований и документов для журнала */
/** @var int|null $lockedUntil до какого времени вход пациента заблокирован (null — не заблокирован) */
/** @var int $loginFailed24 неудачных попыток входа за сутки */
/** @var array{name:string,phone:string}|null $portalContact контакт, который видит пациент в кабинете */
/** @var string|null $myPhone мой телефон для пациентов */
/** @var array<string,string> $delivery study_iuid => queued|sent|dead|old (последняя команда исследования порталу) */
/** @var common\models\PacsDownloadJob[] $jobs задания скачивания из PACS этого пациента */
/** @var list<array> $notifications история SMS и email-уведомлений пациенту (NotificationHistory::forPatient) */
/** @var array<int,common\models\StudyArchive> $jobArchives */
/** @var common\models\PatientUpload[] $uploads отправки пациента (исследования и документы с портала) */
/** @var array{archive:array,doc:array} $avail наличие файлов в текущем хранилище: id => [ok|missing|unknown, ошибка] */

$primaryCard = null; // первичная карточка: её ИД совпадает с ИД персоны (адрес и e-mail — оттуда)
foreach ($cards as $c0) {
    if ((string) $c0->mis_moid === (string) $patient->moid) {
        $primaryCard = $c0;
        break;
    }
}

$this->title = $patient->fullname ?: Yii::t('medadmin', 'Пациент {moid}', ['moid' => $patient->moid]);
$this->params['breadcrumbs'][] = ['label' => Yii::t('medadmin', 'Пациенты'), 'url' => ['index']];
$this->params['breadcrumbs'][] = $this->title;
// подписи исследований для ссылок «прикреплено к исследованию» (по какому именно исследованию переходит ссылка)
$studyLabels = [];
foreach ($pacs['studies'] ?? [] as $st0) {
    $studyLabels[(string) $st0['study_iuid']] = trim(trim((string) ($st0['mods_in_study'] ?? '') . ' ' . (string) ($st0['study_desc'] ?? '')) . ' · ' . substr((string) ($st0['study_datetime'] ?? ''), 0, 16), ' ·');
}
$ui = new PatientViewHelper($studyLabels);
$me = (int) Yii::$app->user->id;
$openUploads = count(array_filter($uploads, static fn ($u) => in_array($u->status, ['uploaded', 'checking', 'review', 'accepted'], true)));
$tabs = [
    'studies' => [Yii::t('medadmin', 'Исследования'), count($pacs['studies'] ?? [])],
    'docs' => [Yii::t('medadmin', 'Документы'), (int) ($docs['total'] ?? 0)],
    'main' => [Yii::t('medadmin', 'Основное'), null],
    'portal' => [Yii::t('medadmin', 'Кабинет на портале'), null],
    'downloads' => [Yii::t('medadmin', 'Загрузки из PACS'), count($jobs)],
    'uploads' => [Yii::t('medadmin', 'От пациента'), $openUploads > 0 ? $openUploads . ' / ' . count($uploads) : count($uploads)],
    'notifications' => [Yii::t('medadmin', 'Уведомления'), count($notifications)],
    'activity' => [Yii::t('medadmin', 'Журнал'), null],
];
// приём от пациентов выключен — вкладки нет (кроме случая, когда у этого пациента остались нерассмотренные отправки)
$isIt = \frontend\modules\medadmin\Module::can('download/index'); // задания PACS и их журналы — право pacs.jobs (по умолчанию только IT)
$showUploads = (bool) Yii::$app->settings->get('upload.enabled') || $openUploads > 0;
if (!$showUploads) {
    unset($tabs['uploads']);
}
if (!$isIt) {
    unset($tabs['downloads']);
}
// вкладки по правам модулей (backend → Группы доступа): нет права — нет вкладки
$can = static fn (string $route): bool => \frontend\modules\medadmin\Module::can($route);
foreach (['studies' => 'patient/study-block', 'docs' => 'document/file', 'uploads' => 'upload/index', 'notifications' => 'patient/feed', 'activity' => 'patient/feed'] as $tab => $route) {
    if (!$can($route)) {
        unset($tabs[$tab]);
    }
}
$firstTab = (string) array_key_first($tabs);
?>
<div class="medadmin-patient-view ma-page">
<?= $this->render('_header', ['branches' => $branches, 'patient' => $patient, 'primaryCard' => $primaryCard]) ?>
<div id="pv-notice"><?= $this->render('_notice', ['notice' => \common\components\consent\ConsentGate::notice((int) $patient->id)]) ?></div>

    <?php /* success и warning уже показывает общий макет (сверху страницы); здесь — только danger, которого в макете нет */ ?>
    <?php if (Yii::$app->session->hasFlash('danger')): ?>
        <div class="alert alert-danger ma-flash" role="alert"><?= Html::encode(Yii::$app->session->getFlash('danger')) ?></div>
    <?php endif; ?>

    <div class="card pv-tabsbar"><ul class="nav nav-tabs" id="pv-tabs">
        <?php foreach ($tabs as $key => [$label, $count]): ?>
            <li class="nav-item"><a class="nav-link<?= $key === $firstTab ? ' active' : '' ?>" href="#pv-<?= $key ?>" data-pv-tab="<?= $key ?>"><?= Html::encode($label) ?><?= $count !== null && $count !== 0 ? ' <span class="badge text-bg-' . ($key === 'uploads' && $openUploads > 0 ? 'warning' : 'light border') . '">' . Html::encode((string) $count) . '</span>' : '' ?></a></li>
        <?php endforeach; ?>
        <li class="nav-item ms-auto align-self-center small text-muted" id="pv-live" title="<?= Yii::t('medadmin', 'Статусы на странице обновляются сами, перезагружать её не нужно') ?>"></li>
    </ul></div>

<?= $this->render('_main', ['branches' => $branches, 'cardAdmins' => $cardAdmins, 'cards' => $cards, 'events' => $events, 'me' => $me, 'patient' => $patient, 'portalContact' => $portalContact, 'primaryCard' => $primaryCard, 'ui' => $ui]) ?>

<?= $this->render('_portal', ['lockedUntil' => $lockedUntil, 'patient' => $patient, 'shares' => $shares, 'pacs' => $pacs]) ?>

<?php if (isset($tabs['docs'])): ?><?= $this->render('_docs', ['avail' => $avail, 'docs' => $docs, 'events' => $events, 'patient' => $patient, 'studyLabels' => $studyLabels, 'ui' => $ui]) ?><?php endif; ?>

<?php if (isset($tabs['studies'])): ?><?= $this->render('_studies', ['avail' => $avail, 'delivery' => $delivery, 'docs' => $docs, 'events' => $events, 'pacs' => $pacs, 'patient' => $patient, 'studyLabels' => $studyLabels, 'ui' => $ui]) ?><?php endif; ?>

    <?php if ($isIt): ?>
    <div class="pv-pane d-none" id="pv-downloads">
        <div class="card ma-intro mb-3"><div class="card-body">
            <h2 class="h6"><?= Yii::t('medadmin', 'Загрузки из') ?> PACS</h2>
            <div class="form-text"><?= Yii::t('medadmin', 'Задания загрузки подтверждённых исследований этого пациента: ход, архив, пароль, выгрузка в хранилище. Общая очередь — «Загрузки».') ?></div>
        </div></div>
            <div data-pv-block="downloads"><?= $this->render('/download/_table', ['jobs' => $jobs, 'names' => [], 'archives' => $jobArchives, 'labels' => $studyLabels, 'showPatient' => false, 'back' => (int) $patient->id]) ?></div>
    </div>
    <?php endif; ?>

    <?php if (isset($tabs['uploads'])): ?>
    <div class="pv-pane d-none" id="pv-uploads">
        <div class="card ma-intro mb-3"><div class="card-body">
            <h2 class="h6"><?= Yii::t('medadmin', 'Отправлено пациентом') ?></h2>
            <div class="form-text"><?= Yii::t('medadmin', 'Исследования (ZIP) и документы, которые пациент прислал через портал: проверка, пароль архива (если указан), решение. Общий список — «От пациентов».') ?></div>
        </div></div>
            <div data-pv-block="uploads"><?= $this->render('/upload/_table', ['rows' => $uploads, 'names' => [], 'showPatient' => false, 'back' => (int) $patient->id]) ?></div>
    </div>
    <?php endif; ?>

<?php if (isset($tabs['notifications'])): ?><?= $this->render('_notifications', ['notifications' => $notifications]) ?><?php endif; ?>

<?php if (isset($tabs['activity'])): ?><?= $this->render('_activity', ['feeds' => $feeds, 'activity' => $activity, 'activityNames' => $activityNames, 'loginFailed24' => $loginFailed24, 'patient' => $patient]) ?><?php endif; ?>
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
ViewScript::js($this, '@frontend/modules/medadmin/assets/js/patient-view.js', ['pid' => $pid, 'firstTab' => $firstTab, 'fastMs' => $fastMs, 'slowMs' => $slowMs, 'liveUrl' => \yii\helpers\Url::to(['/medadmin/live/ticket']), 'blockUrl' => \yii\helpers\Url::to(['/medadmin/patient/study-block']), 'feedUrl' => \yii\helpers\Url::to(['/medadmin/patient/feed'])]);
?>
