<?php
// namespace backend\views\lists

/**
 * Выбор списков в слотах модуля — внутри чужой формы (рабочее место) или своей (страница модуля, $form = true).
 * Поля lists[<слот>] = id списка | ''. Рядом — «изменить» и «+ новый» (новый список сразу выбирается в слоте и возвращает сюда).
 */

use common\components\lists\Lists;
use common\models\ListDef;
use yii\helpers\Html;
use yii\helpers\Url;

/** @var yii\web\View $this */
/** @var array<string,array> $slots слоты (Lists::slots()) */
/** @var string $scope область: '' — по умолчанию, workplace:<id> */
/** @var bool $form своя форма с кнопкой «Сохранить» (страница модуля) */
/** @var string|null $hint подпись под пустым выбором */

$back = Yii::$app->request->url;
$form ??= false;
?>
<?php if ($form): ?><?= Html::beginForm(['/lists/bind', 'scope' => $scope, 'back' => $back]) ?><?php endif; ?>
<div class="row g-3">
<?php foreach ($slots as $slot => $def): ?>
    <?php $bound = Lists::boundId($slot, $scope); $def0 = $scope !== '' ? Lists::boundId($slot) : null; ?>
    <div class="col-md-6">
        <label class="form-label"><?= Html::encode($def['label']) ?> <span class="small text-muted">· список: <?= Html::encode(mb_strtolower(Lists::kinds()[$def['kind']]['label'] ?? $def['kind'])) ?></span></label>
        <div class="d-flex gap-2 align-items-center">
            <?= Html::dropDownList('lists[' . $slot . ']', $bound, ListDef::options($def['kind']), [
                'class' => 'form-select',
                'prompt' => $scope !== '' ? ($def0 !== null ? '— по умолчанию: ' . (ListDef::findOne($def0)->title ?? '?') . ' —' : '— не задан (по умолчанию модуля) —') : '— не задан —',
            ]) ?>
            <?php if ($bound !== null): ?><?= Html::a('изменить', ['/lists/update', 'id' => $bound, 'back' => $back], ['class' => 'small text-nowrap']) ?><?php endif; ?>
            <?= Html::a('+ новый', ['/lists/create', 'kind' => $def['kind'], 'slot' => $slot, 'scope' => $scope, 'back' => $back], ['class' => 'small text-nowrap']) ?>
        </div>
        <?php if (($def['help'] ?? '') !== ''): ?><div class="form-text"><?= Html::encode($def['help']) ?></div><?php endif; ?>
    </div>
<?php endforeach; ?>
</div>
<?php if ($form): ?>
    <?= Html::submitButton('Сохранить списки', ['class' => 'btn btn-primary btn-sm mt-2']) ?>
    <?= Html::endForm() ?>
<?php endif; ?>
