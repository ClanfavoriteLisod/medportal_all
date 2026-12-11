<?php
// namespace frontend\modules\medadmin\views\patient

use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var list<array{at: string, user: string, action: string}> $rows история документа во внешнем источнике (DocumentSourceHandler::history) */
/** @var string|null $error источник недоступен */
?>
<?php if ($error !== null): ?>
    <div class="text-danger"><?= Html::encode($error) ?></div>
<?php elseif ($rows === []): ?>
    <div class="text-muted"><?= Yii::t('medadmin', 'Записей нет.') ?></div>
<?php else: ?>
    <table class="table table-sm mb-0"><tbody>
    <?php foreach ($rows as $r): ?>
        <tr><td class="text-nowrap"><?= Html::encode($r['at']) ?></td><td><?= Html::encode($r['action']) ?></td><td class="text-muted"><?= Html::encode($r['user']) ?></td></tr>
    <?php endforeach; ?>
    </tbody></table>
<?php endif; ?>
