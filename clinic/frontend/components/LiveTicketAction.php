<?php
// namespace frontend\components

declare(strict_types=1);

namespace frontend\components;

use common\components\live\LiveTickets;
use Yii;
use yii\base\Action;
use yii\web\Response;

/**
 * Билет живых обновлений для страниц кабинета: POST <контроллер>/live-ticket (темы в теле) → JSON {ticket, path, expires_in}.
 * Подключается в actions() контроллера страницы (право — как у маршрута). Не под /live/: его Apache отдаёт хабу (docs/LIVE.md).
 * Доступ к каждой теме проверяет LiveTickets::issue (права темы, «своя» тема).
 */
final class LiveTicketAction extends Action
{
    public function run(): array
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
