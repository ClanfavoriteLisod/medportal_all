<?php
// namespace frontend\views\patient

use common\components\email\EmailRecipientRule;
use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var common\models\Patient $patient */

// личный администратор не указан в первичной карточке МИС (письма без личных адресов и контакт на портале некому отдать)
$admin = \common\components\mis\PatientAdmins::primary($patient);
$noAdmin = $admin !== null && $admin['staff_id'] === null;
// куда уходят письма пациенту, если у него нет личных адресов (spec/PATIENT-EMAIL.md): только при заданных доменах сотрудников и кабинете
$r = $patient->cabinet !== null && EmailRecipientRule::domains() !== [] ? EmailRecipientRule::for($patient) : ['via' => null, 'admin' => null];
$text = match ($r['via']) {
    EmailRecipientRule::STAFF => Yii::t('medadmin', 'У пациента нет личных адресов: письма уходят на почту сотрудника {email}.', ['email' => implode(', ', $r['to'])]),
    EmailRecipientRule::ADMIN => Yii::t('medadmin', 'У пациента нет личных адресов: письма уходят личному администратору «{name}» ({email}).', ['name' => (string) $r['admin'], 'email' => (string) $r['admin_email']]),
    EmailRecipientRule::NONE => $r['admin'] !== null
        ? Yii::t('medadmin', 'У пациента нет личных адресов, а у личного администратора «{name}» нет почты: письма не уходят.', ['name' => (string) $r['admin']])
        : Yii::t('medadmin', 'У пациента нет личных адресов и личного администратора в первичной карточке МИС: письма не уходят.'),
    default => null,
};
?>
<?php if ($noAdmin && !($r['via'] === EmailRecipientRule::NONE && $r['admin'] === null)): // в том случае текст выше уже говорит об этом ?><div class="alert alert-warning pv-notice" role="alert"><?= Html::encode(Yii::t('medadmin', 'В первичной карточке МИС у пациента не указан личный администратор.')) ?></div><?php endif; ?>
<?php if ($text !== null): ?><div class="alert alert-<?= $r['via'] === EmailRecipientRule::NONE ? 'danger' : 'warning' ?> pv-notice" role="alert"><?= Html::encode($text) ?></div><?php endif; ?>
