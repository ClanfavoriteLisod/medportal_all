<?php

namespace frontend\modules\medadmin\controllers;

use common\components\mis\MisDocuments;
use common\models\AuditLog;
use common\models\Patient;
use Yii;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * Документы пациента из МИС Doctor Eleks (spec/MIS-DOCS.md): список отправленных пациенту, просмотр, «Взять в карточку».
 * Права — document.view (список, просмотр) и document.upload (взять); МИС только читается.
 */
class MisDocController extends SecuredController
{
    /** Список для окна во вкладке «Документы» (кусок HTML, загружается по кнопке — запрос к МИС не на каждое открытие карточки). */
    public function actionList(int $patientId)
    {
        $patient = $this->findPatient($patientId);

        return $this->renderPartial('_list', ['patient' => $patient, 'data' => MisDocuments::listFor($patient)]);
    }

    /** Документ МИС как есть (HTML без скриптов и внешних ресурсов, в «песочнице»); h/f — шапка и подвал (ИД в МИС, 0 — без), нет — как выбрано для шаблона. */
    public function actionView(int $patientId, int $branch, int $doc, ?int $h = null, ?int $f = null)
    {
        $patient = $this->findPatient($patientId);
        try {
            $html = MisDocuments::clean(MisDocuments::html($patient, $branch, $doc, true, $h, $f));
        } catch (\Throwable $e) {
            throw new NotFoundHttpException($e->getMessage());
        }
        AuditLog::log('mis_document', $branch . ':' . $doc, AuditLog::ACTION_RUN, ['view' => [null, 'пациент #' . $patient->id]]);
        $r = Yii::$app->response;
        $r->format = Response::FORMAT_RAW;
        $r->headers->set('Content-Type', 'text/html; charset=UTF-8');
        $r->headers->set('Content-Security-Policy', "sandbox; default-src 'none'; style-src 'unsafe-inline'; img-src data:");
        $r->headers->set('X-Content-Type-Options', 'nosniff');

        return $html;
    }

    /** Взять в карточку: PDF → документ пациента (не опубликован). POST branch, doc, doc_type, doc_date, name, header, footer (ИД в МИС, 0 — без). */
    public function actionTake(int $patientId)
    {
        $patient = $this->findPatient($patientId);
        $req = Yii::$app->request;
        try {
            $d = MisDocuments::take($patient, (int) $req->post('branch'), (int) $req->post('doc'), (string) $req->post('doc_type'),
                (string) $req->post('doc_date'), mb_substr(trim((string) $req->post('name')), 0, 300), (int) Yii::$app->user->id,
                $req->post('header') === null ? null : (int) $req->post('header'), $req->post('footer') === null ? null : (int) $req->post('footer'));
            Yii::$app->session->setFlash('success', Yii::t('medadmin', 'Документ из МИС добавлен в карточку: {file}. Он не опубликован — опубликуйте, когда проверите.', ['file' => $d->filename]));
        } catch (\Throwable $e) {
            Yii::$app->session->setFlash('danger', $e->getMessage());
        }

        return $this->redirect(['patient/view', 'id' => $patient->id, '#' => 'documents']);
    }

    private function findPatient(int $id): Patient
    {
        $p = Patient::findOne($id);
        if ($p === null || $p->merged_into_id !== null) {
            throw new NotFoundHttpException(Yii::t('medadmin', 'Пациент не найден.'));
        }

        return $p;
    }
}
