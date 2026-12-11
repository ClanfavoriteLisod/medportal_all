<?php
// namespace frontend\modules\medadmin\controllers

namespace frontend\modules\medadmin\controllers;

use common\components\live\LiveTickets;
use Yii;
use yii\web\Response;

/**
 * Живые обновления для страниц мед.администратора: POST /medadmin/live/ticket (темы в теле, CSRF как у остальных действий) → JSON {ticket, path, expires_in}
 *. Сам поток отдаёт хаб (docs/LIVE.md).
 */
class LiveController extends SecuredController
{
    public function actionTicket()
    {
        $response = Yii::$app->response;
        $response->format = Response::FORMAT_JSON;
        $response->headers->set('Cache-Control', 'no-store');
        $topics = Yii::$app->request->post('topics');
        if (!is_array($topics)) {
            $response->statusCode = 422;

            return ['enabled' => true, 'error' => Yii::t('medadmin', 'Нужен список topics.')];
        }
        try {
            $ticket = LiveTickets::issue(Yii::$app->user->identity, $topics, null);
        } catch (\InvalidArgumentException $e) {
            $response->statusCode = 422;

            return ['enabled' => true, 'error' => $e->getMessage()];
        }

        return ['enabled' => true, 'ticket' => $ticket, 'path' => LiveTickets::STREAM_PATH, 'expires_in' => LiveTickets::TTL];
    }
}
