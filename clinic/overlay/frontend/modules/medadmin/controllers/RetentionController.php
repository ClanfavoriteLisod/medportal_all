<?php

namespace frontend\modules\medadmin\controllers;

use common\components\action\ActionException;
use common\components\retention\RetentionAdmin;
use common\models\Patient;
use Yii;
use yii\web\NotFoundHttpException;

/**
 * Сроки хранения (Син-12, Н-8, Син-13): что скоро истекает, что истекло, что скрыто или удалено по сроку, заявки пациентов «Підготувати образ».
 * Мед.администратор продлевает срок, задаёт дату, закрепляет бессрочно или возвращает скрытое пациенту (то же есть в карточке пациента).
 * Заявки пациентов он только видит: отклонить их нельзя (ТЗ). Изменяющее действие — только POST (SecuredController модуля).
 */
class RetentionController extends SecuredController
{
    public function actionIndex(string $filter = 'soon')
    {
        $filter = isset(RetentionAdmin::FILTERS[$filter]) ? $filter : 'soon';
        $now = time();
        $rows = $filter === 'requests' ? [] : RetentionAdmin::items($filter, $now);
        $requests = $filter === 'requests' ? RetentionAdmin::requests() : [];
        $ids = array_unique(array_merge(array_column($rows, 'patient_id'), array_map(static fn ($r) => (int) $r->patient_id, $requests)));
        $names = $ids === [] ? [] : Patient::namesOf($ids);

        return $this->render('index', ['filter' => $filter, 'filters' => RetentionAdmin::FILTERS, 'rows' => $rows, 'requests' => $requests, 'names' => $names, 'counts' => RetentionAdmin::counts($now),
            'archivePolicy' => (string) Yii::$app->settings->get('storage.expiry_policy'), 'documentPolicy' => (string) Yii::$app->settings->get('document.expiry_policy')]);
    }

    /** Продлить / задать дату / бессрочно / вернуть скрытое. */
    public function actionSetExpiry()
    {
        $req = Yii::$app->request;
        try {
            $item = RetentionAdmin::find((string) $req->post('kind'), (int) $req->post('id'));
        } catch (ActionException $e) {
            throw new NotFoundHttpException($e->getMessage());
        }
        try {
            Yii::$app->session->setFlash('success', RetentionAdmin::setExpiry($item, (string) $req->post('mode'), $req->post('value') !== null ? (string) $req->post('value') : null));
        } catch (ActionException $e) {
            Yii::$app->session->setFlash('danger', $e->getMessage());
        }

        return $this->redirectBack((string) $req->post('return'), (int) $item->patient_id);
    }

    private function redirectBack(string $return, int $patientId)
    {
        if (preg_match('/^patient:(\d+)$/', $return, $m) === 1) {
            return $this->redirect(['patient/view', 'id' => (int) $m[1]]);
        }
        $filter = preg_match('/^index:([a-z]+)$/', $return, $m) === 1 && isset(RetentionAdmin::FILTERS[$m[1]]) ? $m[1] : 'soon';

        return $this->redirect(['index', 'filter' => $filter]);
    }
}
