<?php
// namespace frontend\views\study_export

use common\models\StudyExport;
use yii\helpers\Html;

/** Кнопки выгрузки: готовится — «Отменить»; ошибка — «Повторить», «Отменить»; отправлено — «Письмо ещё раз», «Удалить с сервера». Право — study_export.create (как у создания). */

/** @var yii\web\View $this */
/** @var StudyExport $e */
/** @var string|null $back patient — вернуться в карточку пациента */
$q = static fn (string $a): array => ['/study-export/' . $a, 'id' => $e->id] + (($back ?? null) ? ['back' => $back] : []);
?>
<?php if (\frontend\components\Cabinet::can('study-export/retry') && $e->status === StudyExport::ERROR): ?>
    <?= Html::a(Yii::t('medadmin', 'Повторить'), $q('retry'), ['class' => 'btn btn-sm btn-outline-primary', 'data-method' => 'post']) ?>
<?php endif; ?>
<?php if (\frontend\components\Cabinet::can('study-export/delete') && ($e->busy() || $e->status === StudyExport::ERROR)): ?>
    <?= Html::a(Yii::t('medadmin', 'Отменить'), $q('delete') + ['cancel' => 1], ['class' => 'btn btn-sm btn-outline-danger', 'data-method' => 'post', 'data-confirm' => Yii::t('medadmin', 'Отменить выгрузку? Скачивание и упаковка остановятся, письмо не уйдёт.')]) ?>
<?php endif; ?>
<?php if ($e->status === StudyExport::SENT): ?>
    <?php if (\frontend\components\Cabinet::can('study-export/resend')): ?>
        <?= Html::a(Yii::t('medadmin', 'Письмо ещё раз'), $q('resend'), ['class' => 'btn btn-sm btn-outline-secondary', 'data-method' => 'post']) ?>
    <?php endif; ?>
    <?php if (\frontend\components\Cabinet::can('study-export/delete')): ?>
        <?= Html::a(Yii::t('medadmin', 'Удалить с сервера'), $q('delete'), ['class' => 'btn btn-sm btn-outline-danger', 'data-method' => 'post', 'data-confirm' => Yii::t('medadmin', 'Удалить архив с сервера? Ссылка перестанет работать.')]) ?>
    <?php endif; ?>
<?php endif; ?>
