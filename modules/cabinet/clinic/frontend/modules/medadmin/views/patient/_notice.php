<?php
// namespace frontend\modules\medadmin\views\patient

use yii\helpers\Html;

/** @var string|null $notice предупреждение о кабинете и согласиях (ConsentGate::notice) */
/** @var string $tone оформление (ConsentGate::noticeTone): warning | secondary | info */
$tone = in_array($tone ?? '', ['warning', 'secondary', 'info'], true) ? $tone : 'warning';
?>
<?php if ($notice !== null): ?><div class="alert alert-<?= $tone ?> pv-notice" role="alert"><?= Html::encode($notice) ?></div><?php endif; ?>
