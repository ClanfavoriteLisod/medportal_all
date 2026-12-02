<?php
// namespace backend\views\user-access

use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var string $q */
/** @var common\models\User[] $users найденные по логину */
/** @var common\models\User[] $granted у кого есть личные права */

$this->title = 'Права пользователей';
$this->params['breadcrumbs'][] = $this->title;

$table = static function (array $list): string {
    $html = '<div class="card mb-3"><div class="card-body p-0"><table class="table table-sm table-striped mb-0"><tbody>';
    foreach ($list as $u) {
        $html .= '<tr><td class="ps-3">' . Html::a(Html::encode($u->username), ['view', 'id' => $u->id]) . '</td><td class="pe-3">'
            . Html::encode((string) ($u->displayName ?? '')) . '</td></tr>';
    }

    return $html . '</tbody></table></div></div>';
};
?>
<div class="user-access-index">
    <h1><?= Html::encode($this->title) ?></h1>
    <p class="text-muted">Группы сотрудника и его личные дополнительные права сверх групп.</p>

    <?= Html::beginForm(['index'], 'get', ['class' => 'd-flex gap-2 mb-3']) ?>
    <?= Html::textInput('q', $q, ['class' => 'form-control', 'placeholder' => 'логин']) ?>
    <?= Html::submitButton('Найти', ['class' => 'btn btn-outline-primary']) ?>
    <?= Html::endForm() ?>

    <?php if ($q !== ''): ?>
        <?= $users === [] ? '<p class="text-muted">Никого не найдено.</p>' : $table($users) ?>
    <?php endif; ?>

    <h2 class="h5">С личными правами</h2>
    <?= $granted === [] ? '<p class="text-muted">Пока ни у кого.</p>' : $table($granted) ?>
</div>
