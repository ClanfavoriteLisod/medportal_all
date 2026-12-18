<?php
// namespace backend\controllers

namespace backend\controllers;

use Medportal\Live\Tickets;
use Yii;
use yii\web\Response;
use Medportal\Core\Backend\SecuredController;

/**
 * Живые обновления для страниц backend (пока — «Воркеры и очереди»): POST /live/ticket (темы в теле, CSRF как у остальных действий) →
 * одноразовый билет подключения к хабу.
 * Права на тему проверяет LiveTickets::issue (для темы workers — manageSystem). Сам поток отдаёт хаб (docs/LIVE.md).
 */
class LiveController extends SecuredController
{
    /** Выдаёт билет на темы из `topics[]`; 422 — тема неизвестна, их слишком много или нет доступа. */
    public function actionTicket()
    {
        $response = Yii::$app->response;
        $response->format = Response::FORMAT_JSON;
        $response->headers->set('Cache-Control', 'no-store');
        $topics = Yii::$app->request->post('topics');
        if (!is_array($topics)) {
            $response->statusCode = 422;

            return ['enabled' => true, 'error' => 'Нужен список topics.'];
        }
        try {
            $ticket = Tickets::issue(Yii::$app->user->identity, $topics, null);
        } catch (\InvalidArgumentException $e) {
            $response->statusCode = 422;

            return ['enabled' => true, 'error' => $e->getMessage()];
        }

        return ['enabled' => true, 'ticket' => $ticket, 'path' => Tickets::STREAM_PATH, 'expires_in' => Tickets::TTL];
    }
}
