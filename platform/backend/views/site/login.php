<?php
// namespace backend\views\site

use yii\bootstrap5\ActiveForm;
use yii\helpers\Html;
use yii\helpers\Json;
use yii\helpers\Url;

/** @var yii\web\View $this */
/** @var common\models\LoginForm $model */
/** @var bool $ssoEnabled включён ли LDAP/SSO вообще (компонент ldap, enabled) */
/** @var bool $ssoAuto пробовать ли автовход молча, без клика по кнопке */

$this->title = Yii::t('app', 'Вход');
$this->params['breadcrumbs'] = [];

// Страница логина рендерится через тот же общий layout (сайдбар/шапка не
// нужны гостю) — поэтому используем свой минимальный layout.
$this->context->layout = 'blank';
?>
<div class="d-flex align-items-center justify-content-center" style="min-height: 100vh; background: #1b2a4a;">
    <div class="card shadow" style="width: 360px;">
        <div class="card-body p-4">
            <h4 class="mb-1"><?= Html::encode(Yii::$app->name) ?></h4>
            <p class="text-muted mb-4"><?= Yii::t('app', 'Панель администратора') ?></p>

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
    // Кнопку показываем только когда SSO реально может сработать ПРЯМО
    // СЕЙЧАС (браузер передаёт билет), а не всегда, когда включён LDAP —
    // иначе на компьютере вне домена кнопка вела бы в никуда.
    //
    // Проверка ("X-Sso-Check") и, если auto=true, сам автовход
    // ("X-Sso-Probe") идут через fetch() на тот же /site/sso, а не через
    // обычную навигацию по ссылке — потому что согласование Negotiate
    // двухшаговое (первый 401 с WWW-Authenticate — обязательное
    // приглашение по протоколу, браузер САМ незаметно повторяет запрос
    // с билетом; только вторая неудача — настоящий отказ), и обычный
    // server-side редирект с "красивым" откатом при неудаче ломает этот
    // первый, обязательный шаг ещё до того, как браузер успевает
    // попробовать билет. Через fetch() согласование целиком происходит
    // внутри запроса браузера, прозрачно, и мы просто читаем итог
    // (подробнее — комментарий в SiteController::doLogin()/actionSso()).
    $ssoAutoJs = $ssoAuto ? 'true' : 'false';
    $ssoUrlJs = Json::htmlEncode(Url::to(['/site/sso']));
    $this->registerJs(<<<JS
function ssoFetch(headers) {
    return fetch({$ssoUrlJs}, {credentials: 'same-origin', redirect: 'manual', headers: headers});
}

ssoFetch({'X-Sso-Check': '1'}).then(function (response) {
    var block = document.getElementById('sso-block');

    if (!response.ok) {
        return; // билета нет/каталог недоступен — кнопку не показываем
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
}).catch(function () {
    // сеть/CORS и т.п. — молча оставляем кнопку скрытой
});
JS);
    ?>
<?php endif; ?>
