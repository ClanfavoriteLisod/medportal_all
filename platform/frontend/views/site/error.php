<?php
// namespace frontend\views\site

use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var Throwable $exception */

$this->title = $exception->statusCode ?? 'Ошибка';
?>
<div class="site-error">

    <h1><?= Html::encode($this->title) ?></h1>

    <div class="alert alert-danger">
        <?= nl2br(Html::encode($exception->getMessage())) ?>
    </div>

    <p class="text-muted">
        Информация выше — единственное, что показывается пользователю. Технические подробности — в логах приложения.
    </p>

</div>
