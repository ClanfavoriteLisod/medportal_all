<?php
// namespace frontend\modules\api\v1\controllers

namespace frontend\modules\api\v1\controllers;

use common\components\notify\NotificationHistory;

/**
 * История SMS и email-уведомлений пациенту — то же, что вкладка «Уведомления» карточки пациента:
 *   GET /patients/{id}/notifications — сообщения пациента, новые первыми (до 200).
 */
class NotificationsController extends SecuredController
{
    /** История SMS и email пациента, новые первыми (до 200). */
    public function actionIndex(int $id)
    {
        $patient = $this->findPatient($id);

        return $this->ok(NotificationHistory::forPatient((int) $patient->id));
    }
}
