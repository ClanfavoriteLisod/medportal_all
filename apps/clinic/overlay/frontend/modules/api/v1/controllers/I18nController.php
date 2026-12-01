<?php
// namespace frontend\modules\api\v1\controllers

namespace frontend\modules\api\v1\controllers;

use common\models\User;
use Yii;

/**
 * GET /i18n/<lang> — словарь кабинета для SPA: {язык, словарь «русский ключ → перевод»}. Тот же файл
 * common/messages/<lang>/medadmin.php использует портал через Yii::t('medadmin', …), поэтому тексты совпадают.
 * Для русского словарь пуст: ключи и есть русский текст. Открытый маршрут (нужен и на странице входа).
 */
class I18nController extends SecuredController
{
    /** Словарь указанного языка (`uk-UA`, `ru-RU`); неизвестный язык — 404, неизменённый словарь по ETag — 304. */
    public function actionIndex(string $lang)
    {
        if (!isset(User::availableLanguages()[$lang])) {
            return $this->fail(404, 'not_found', 'Unsupported language.');
        }
        $file = Yii::getAlias('@common/messages/' . $lang . '/medadmin.php');
        $dict = is_file($file) ? (array) require $file : [];
        $etag = '"' . md5($lang . serialize($dict)) . '"';
        $response = Yii::$app->response;
        $response->headers->set('Cache-Control', 'public, max-age=300');
        $response->headers->set('ETag', $etag);
        if (Yii::$app->request->headers->get('If-None-Match') === $etag) {
            $response->statusCode = 304;

            return null;
        }

        return $this->ok(['language' => $lang, 'messages' => (object) $dict], ['languages' => User::availableLanguages()]);
    }
}
