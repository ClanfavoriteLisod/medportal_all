<?php
// namespace frontend\views\mis-document

use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var list<array{at:string,user:string,action:string}> $rows история документа в МИС (у нас не копируется) */
?>
<?php if ($rows === []): ?>
    <span class="text-muted"><?= Yii::t('medadmin', 'В МИС истории нет.') ?></span>
<?php else: ?>
    <table class="table table-sm mb-1"><tbody>
    <?php foreach ($rows as $r): ?>
        <tr><td class="text-nowrap"><?= Html::encode($r['at']) ?></td><td><?= Html::encode($r['action']) ?></td><td class="text-muted"><?= Html::encode($r['user']) ?></td></tr>
    <?php endforeach; ?>
    </tbody></table>
<?php endif; ?>
