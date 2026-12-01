<?php
// namespace backend\views\user

use common\models\User;
use yii\bootstrap5\ActiveForm;
use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var backend\models\UserForm $model */
/** @var array $roleOptions */
?>
<div class="user-form">

    <?php $form = ActiveForm::begin(); ?>

    <?= $form->field($model, 'authSource')->dropDownList(User::authSourceLabels(), [
        'id' => 'userform-authsource',
        'disabled' => !$model->isNew(),
    ])->hint($model->isNew() ? Yii::t('app', 'LDAP — вход доменным паролем; пароль в этой системе не хранится.') : Yii::t('app', 'У существующего пользователя тип входа не меняется.')) ?>

    <?= $form->field($model, 'username')->textInput([
        'maxlength' => true,
        'autofocus' => true,
        'autocomplete' => 'off',
        'readonly' => $model->isLdap() && !$model->isNew(),
    ])->hint(Yii::t('app', 'Для LDAP — логин из каталога (sAMAccountName), без домена.')) ?>

    <?= $form->field($model, 'fullName')->textInput([
        'maxlength' => true,
        'readonly' => $model->isLdap(),
    ])->hint($model->isLdap()
        ? Yii::t('app', 'Подтягивается из каталога (displayName) при каждом входе — вручную не редактируется.')
        : Yii::t('app', 'Показывается в шапке вместо логина.')) ?>

    <div id="user-password-block"<?= $model->isLdap() ? ' style="display:none"' : '' ?>>
        <?= $form->field($model, 'password')->passwordInput(['autocomplete' => 'new-password', 'value' => ''])
            ->hint($model->isNew()
                ? Yii::t('app', 'Не короче 6 символов.')
                : Yii::t('app', 'Оставьте пустым, чтобы не менять. Смена пароля сбрасывает «запомнить меня» на других устройствах.')) ?>
    </div>

    <?= $form->field($model, 'status')->dropDownList(User::statusLabels()) ?>

    <?= $form->field($model, 'roles')->checkboxList($roleOptions)
        ->hint(Yii::t('app', 'admin — полный доступ к Backend и Frontend; user — только Frontend. Без роли пользователь войдёт, но ни одна часть не откроется.')) ?>

    <div class="mt-4">
        <?= Html::submitButton(Yii::t('app', 'Сохранить'), ['class' => 'btn btn-success']) ?>
    </div>

    <?php ActiveForm::end(); ?>

</div>
<?php
$this->registerJs(<<<JS
var authSourceSelect = document.getElementById('userform-authsource');
if (authSourceSelect && !authSourceSelect.disabled) {
    authSourceSelect.addEventListener('change', function () {
        document.getElementById('user-password-block').style.display = this.value === 'ldap' ? 'none' : '';
    });
}
JS);
?>
