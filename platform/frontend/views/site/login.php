<?php
// namespace frontend\views\site

use yii\bootstrap5\ActiveForm;
use yii\helpers\Html;
use yii\helpers\Json;
use yii\helpers\Url;

/** @var yii\web\View $this */
/** @var common\models\LoginForm $model */
/** @var bool $ssoEnabled включён ли LDAP/SSO вообще (компонент ldap, enabled) */
/** @var bool $ssoAuto пробовать ли автовход молча, без клика по кнопке */

$this->title = Yii::t('app', 'Вход');
$this->context->layout = 'blank';
?>
<div class="d-flex align-items-center justify-content-center" style="min-height: 100vh; background: linear-gradient(135deg, #0f9d78, #0b7a5d);">
    <div class="card shadow" style="width: 360px;">
        <div class="card-body p-4">
            <h4 class="mb-1"><?= Html::encode(Yii::$app->name) ?></h4>
            <p class="text-muted mb-4"><?= Yii::t('app', 'Вход в систему') ?></p>

            <?php $form = ActiveForm::begin(['id' => 'login-form']); ?>

            <?= $form->field($model, 'username')->textInput(['autofocus' => true]) ?>
            <?= $form->field($model, 'password')->passwordInput() ?>
            <?= $form->field($model, 'rememberMe')->checkbox() ?>

            <div class="mt-3">
                <?= Html::submitButton(Yii::t('app', 'Войти'), ['class' => 'btn btn-primary w-100']) ?>
            </div>

            <?php ActiveForm::end(); ?>

            <?php if ($ssoEnabled): ?>
                <div id="sso-block" class="d-none">
                    <hr>
                    <?= Html::a(Yii::t('app', 'Войти под доменной учётной записью'), ['/site/sso'], ['class' => 'btn btn-outline-secondary w-100']) ?>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>
<?php if ($ssoEnabled): ?>
    <?php
    // См. подробный комментарий в backend views/site/login.php и
    // SiteController::doLogin()/actionSso() — кнопка показывается только
    // после того, как проверка (X-Sso-Check, без входа) подтвердит, что
    // Kerberos прямо сейчас реально отвечает, а не всегда при включённом LDAP.
    $ssoAutoJs = $ssoAuto ? 'true' : 'false';
    $ssoUrlJs = Json::htmlEncode(Url::to(['/site/sso']));
    $this->registerJs(<<<JS
function ssoFetch(headers) {
    return fetch({$ssoUrlJs}, {credentials: 'same-origin', redirect: 'manual', headers: headers});
}

ssoFetch({'X-Sso-Check': '1'}).then(function (response) {
    var block = document.getElementById('sso-block');

    if (!response.ok) {
        return;
    }

    if (block) {
        block.classList.remove('d-none');
    }

    if ({$ssoAutoJs}) {
        ssoFetch({'X-Sso-Probe': '1'}).then(function (loginResponse) {
            if (loginResponse.type === 'opaqueredirect') {
                window.location.reload();
            }
        }).catch(function () {});
    }
}).catch(function () {});
JS);
    ?>
<?php endif; ?>
