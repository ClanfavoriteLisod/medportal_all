<?php
// namespace frontend\views\layouts

use yii\helpers\Html;
use yii\helpers\Url;

/** @var yii\web\View $this */

// Колокольчик уведомлений сотрудника в шапке frontend (подключает layouts/main.php основы).
if (!Yii::$app->user->can('staff.cabinet') || !Yii::$app->user->can('staff.inbox')) {
    return;
}
\common\components\web\ViewScript::css($this, '@frontend/assets/css/bell.css');
\common\components\web\ViewScript::js($this, '@frontend/assets/js/live.js'); // живые обновления: число непрочитанных приходит сразу
\common\components\web\ViewScript::js($this, '@frontend/assets/js/bell.js', ['url' => Url::to(['/inbox/count']), 'liveUrl' => Url::to(['/inbox/live-ticket']), 'uid' => (int) Yii::$app->user->id]);
$feBell = \common\models\StaffNotification::unreadCount((int) Yii::$app->user->id);
?>
<a class="fe-bell" href="<?= Html::encode(Url::to(['/inbox/index'])) ?>" title="<?= Html::encode(Yii::t('medadmin', 'Уведомления')) ?>" aria-label="<?= Html::encode(Yii::t('medadmin', 'Уведомления')) ?>"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M18 8a6 6 0 0 0-12 0c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.7 21a2 2 0 0 1-3.4 0"/></svg><span class="fe-bell-n" id="fe-bell-n"<?= $feBell > 0 ? '' : ' hidden' ?>><?= $feBell > 99 ? '99+' : $feBell ?></span></a>
&nbsp;·&nbsp;
