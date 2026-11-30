<?php
// namespace frontend\modules\patient\views\layouts

use common\components\i18n\PortalLang;
use yii\helpers\Html;
use yii\helpers\Url;

/**
 * Переключатель языка портала (украинский / русский / английский): ссылка `?lang=…` на ту же страницу, остальные параметры сохраняются.
 * Выбор запоминает PortalLanguage (cookie, а для вошедшего пациента — ещё и patient.language). Подключается из оформления кабинета и страницы «поделиться».
 */
$current = (string) Yii::$app->language;
?>
<nav class="lang-switch" aria-label="<?= Html::encode(Yii::t('portal', 'Язык')) ?>">
    <?php foreach (PortalLang::LANGS as $code => $name): ?>
        <?= $code === $current
            ? Html::tag('span', strtoupper(substr($code, 0, 2)), ['class' => 'active', 'title' => $name, 'aria-current' => 'true'])
            : Html::a(strtoupper(substr($code, 0, 2)), Url::current(['lang' => $code]), ['title' => $name, 'lang' => substr($code, 0, 2), 'rel' => 'nofollow']) ?>
    <?php endforeach; ?>
</nav>
