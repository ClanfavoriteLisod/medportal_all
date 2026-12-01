<?php
// namespace backend\views\user

use common\models\User;
use yii\grid\GridView;
use yii\helpers\Html;
use yii\widgets\Pjax;
use yii\bootstrap5\LinkPager;

/** @var yii\web\View $this */
/** @var yii\data\ActiveDataProvider $dataProvider */
/** @var backend\models\search\UserSearch $searchModel */
/** @var array $roleNames */

$this->title = 'Пользователи';
$this->params['breadcrumbs'][] = $this->title;
$auth = Yii::$app->authManager;
?>
<div class="user-index">

    <h1><?= Html::encode($this->title) ?></h1>

    <p><?= Html::a('Добавить пользователя', ['create'], ['class' => 'btn btn-success']) ?></p>

    <?php Pjax::begin(); ?>
    <?= GridView::widget([
                'pager' => ['class' => LinkPager::class],
        'dataProvider' => $dataProvider,
        'filterModel' => $searchModel,
        'columns' => [
            'id',
            'username',
            [
                'attribute' => 'fullName',
                'label' => Yii::t('app', 'ФИО'),
                'value' => fn(User $model) => $model->profile->full_name ?? '',
            ],
            [
                'attribute' => 'auth_source',
                'label' => 'Вход',
                'filter' => User::authSourceLabels(),
                'value' => static fn(User $model) => $model->getAuthSourceLabel(),
            ],
            [
                'attribute' => 'role',
                'label' => 'Роли',
                'format' => 'raw',
                'filter' => $roleNames,
                'value' => static function (User $model) use ($auth) {
                    $names = array_keys($auth->getRolesByUser($model->id));
                    if (empty($names)) {
                        return Html::tag('span', 'без роли', ['class' => 'text-muted']);
                    }

                    return implode(' ', array_map(
                        static fn(string $n) => Html::tag('span', Html::encode($n), ['class' => 'badge bg-secondary']),
                        $names
                    ));
                },
            ],
            [
                'attribute' => 'status',
                'format' => 'raw',
                'filter' => User::statusLabels(),
                'value' => static fn(User $model) => Html::tag(
                    'span',
                    Html::encode($model->getStatusLabel()),
                    ['class' => 'badge ' . ($model->status === User::STATUS_ACTIVE ? 'bg-success' : 'bg-secondary')]
                ),
            ],
            [
                'attribute' => 'created_at',
                'label' => 'Создан',
                'value' => static fn(User $model) => Yii::$app->formatter->asDatetime($model->created_at, 'php:d.m.Y H:i'),
                'filter' => false,
            ],
            [
                'class' => 'yii\grid\ActionColumn',
                'template' => '{update} {delete}',
                'buttons' => [
                    'update' => fn($url) => Html::a('Изменить', $url, ['title' => 'Изменить']),
                    'delete' => fn($url) => Html::a('Удалить', $url, [
                        'title' => 'Удалить',
                        'class' => 'text-danger',
                        'data-method' => 'post',
                        'data-confirm' => 'Удалить этого пользователя?',
                    ]),
                ],
            ],
        ],
    ]); ?>
    <?php Pjax::end(); ?>

</div>
