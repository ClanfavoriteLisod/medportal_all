<?php

namespace backend\controllers;

use common\components\security\SecretBox;
use common\models\AuditLog;
use common\models\MailAccount;
use common\models\StorageAccess;
use Yii;
use yii\web\MethodNotAllowedHttpException;
use yii\web\Response;

/**
 * Показ сохранённого секрета в форме (кнопка «Показать» у полей пароля/ключа/токена, SecretField).
 * Только POST (CSRF), только перечисленные ниже столбцы, право manageSystem (общие правила в SecuredController).
 * Каждое обращение пишется в журнал аудита; значение в страницы не вставляется и не кэшируется.
 */
class SecretController extends SecuredController
{
    /** Что можно показать: ключ => [модель, столбцы]. Секреты приложения — в common/config/secret-fields.php (тот же формат). */
    private const ALLOWED = [
        'mail' => [MailAccount::class, ['password']],
        'storage' => [StorageAccess::class, ['secret']],
        'netshare' => [\common\models\NetShare::class, ['password']],
    ];

    /** @return array<string,array{0:class-string,1:string[]}> */
    private static function allowed(): array
    {
        $app = Yii::getAlias('@common/config/secret-fields.php');

        return self::ALLOWED + (is_file($app) ? (array) require $app : []);
    }

    public function actionReveal()
    {
        if (!Yii::$app->request->isPost) {
            throw new MethodNotAllowedHttpException('Только POST.');
        }
        $response = Yii::$app->response;
        $response->format = Response::FORMAT_JSON;
        $response->headers->set('Cache-Control', 'no-store');
        $kind = (string) Yii::$app->request->post('kind');
        $column = (string) Yii::$app->request->post('column');
        $id = (int) Yii::$app->request->post('id');
        $allowed = self::allowed();
        if (!isset($allowed[$kind]) || !in_array($column, $allowed[$kind][1], true) || $id <= 0) {
            $response->statusCode = 400;

            return ['error' => 'Неверный запрос.'];
        }
        $class = $allowed[$kind][0];
        $model = $class::findOne($id);
        if ($model === null) {
            $response->statusCode = 404;

            return ['error' => 'Запись не найдена.'];
        }
        try {
            $plain = SecretBox::decrypt($model->getAttribute($column));
        } catch (\Throwable $e) {
            $response->statusCode = 422;

            return ['error' => $e->getMessage()];
        }
        AuditLog::log($kind . ':' . $column, $id, AuditLog::ACTION_RUN, ['reveal' => [null, 'показан секрет']]);

        return ['value' => (string) $plain];
    }
}
