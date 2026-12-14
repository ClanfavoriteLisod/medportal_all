<?php
// namespace frontend\views\patient

use common\components\email\EmailRecipientRule;
use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var common\models\Patient $patient */

// куда уходят письма пациенту, если у него нет личных адресов (spec/PATIENT-EMAIL.md): только при заданных доменах сотрудников и кабинете
if ($patient->cabinet === null || EmailRecipientRule::domains() === []) {
    return;
}
$r = EmailRecipientRule::for($patient);
$text = match ($r['via']) {
    EmailRecipientRule::STAFF => Yii::t('medadmin', 'У пациента нет личных адресов: письма уходят на почту сотрудника {email}.', ['email' => implode(', ', $r['to'])]),
    EmailRecipientRule::ADMIN => Yii::t('medadmin', 'У пациента нет личных адресов: письма уходят личному администратору «{name}» ({email}).', ['name' => (string) $r['admin'], 'email' => (string) $r['admin_email']]),
    EmailRecipientRule::NONE => $r['admin'] !== null
        ? Yii::t('medadmin', 'У пациента нет личных адресов, а у личного администратора «{name}» нет почты: письма не уходят.', ['name' => (string) $r['admin']])
        : Yii::t('medadmin', 'У пациента нет личных адресов и личного администратора в первичной карточке МИС: письма не уходят.'),
    default => null,
};
?>
<?php if ($text !== null): ?><div class="alert alert-<?= $r['via'] === EmailRecipientRule::NONE ? 'danger' : 'warning' ?> pv-notice" role="alert"><?= Html::encode($text) ?></div><?php endif; ?>
