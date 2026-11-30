<?php
// namespace frontend\modules\medadmin\views\patient

use yii\helpers\Html;

/** @var string|null $notice предупреждение о кабинете и согласиях (ConsentGate::notice) */
?>
<?php if ($notice !== null): ?><div class="alert alert-warning pv-notice" role="alert"><?= Html::encode($notice) ?></div><?php endif; ?>
