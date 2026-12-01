<?php

namespace backend\controllers;

use common\components\security\SecretBox;
use common\models\AuditLog;
use common\models\Branch;
use common\models\MailAccount;
use common\models\PacsServer;
use common\models\PortalServer;
use common\models\StorageProfile;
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
    /** Что можно показать: ключ => [модель, столбцы]. */
    private const ALLOWED = [
        'pacs' => [PacsServer::class, ['password', 'web_password', 'web_token']],
        'branch' => [Branch::class, ['mis_password']],
        'storage' => [StorageProfile::class, ['secret', 'portal_secret']],
        'portal' => [PortalServer::class, ['secret']],
        'mail' => [MailAccount::class, ['password']],
    ];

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
        if (!isset(self::ALLOWED[$kind]) || !in_array($column, self::ALLOWED[$kind][1], true) || $id <= 0) {
            $response->statusCode = 400;

            return ['error' => 'Неверный запрос.'];
        }
        $class = self::ALLOWED[$kind][0];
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
