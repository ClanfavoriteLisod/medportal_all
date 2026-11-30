<?php
// namespace frontend\modules\api\v1\controllers

namespace frontend\modules\api\v1\controllers;

use common\components\live\LiveTickets;
use Yii;

/**
 * Живые обновления (SSE). POST /live/ticket {topics: ["study:<ИД пациента>:<study_iuid>", …]} → {ticket, path, expires_in}: одноразовый билет
 * на минуту; с ним браузер открывает поток `GET <адрес сервера><path>?ticket=…` (хаб событий, docs/LIVE.md) и получает события `update`.
 */
class LiveController extends SecuredController
{
    public function actionTicket()
    {
        $topics = $this->body()['topics'] ?? null;
        if (!is_array($topics)) {
            return $this->fail(422, 'invalid', Yii::t('medadmin', 'Нужен список topics.'));
        }
        try {
            $origin = Yii::$app->request->headers->get('Origin');
            $ticket = LiveTickets::issue(Yii::$app->user->identity, $topics, is_string($origin) ? $origin : null);
        } catch (\InvalidArgumentException $e) {
            return $this->fail(422, 'invalid', $e->getMessage());
        }
        Yii::$app->response->headers->set('Cache-Control', 'no-store');

        return $this->ok(['ticket' => $ticket, 'path' => LiveTickets::STREAM_PATH, 'expires_in' => LiveTickets::TTL]);
    }
}
