<?php

namespace frontend\controllers;

use Medportal\Documents\View as DocumentView;
use Medportal\Mis\Document\Actions;
use Medportal\Core\Models\AuditLog;
use Yii;
use yii\web\NotFoundHttpException;

/**
 * Документы пациента из МИС (модуль «Документы из МИС», пакет mis, spec/MIS-DOCS.md, раздел 9): список во вкладке «Документы», «Открыть» (PDF «как на почту»),
 * «Взять» в карточку, «История в МИС». Права — mis_document.view и mis_document.take; МИС только читается.
 */
class MisDocumentController extends PatientBaseController
{
    /** Список (кусок HTML для окна, грузится по кнопке: запрос к МИС не на каждое открытие карточки). */
    public function actionList(int $patientId)
    {
        $patient = $this->findPatient($patientId);

        return $this->renderPartial('_list', ['patient' => $patient] + Actions::list((int) $patient->id));
    }

    /** Выбор документов МИС, которых нет в карточке, для выгрузки рентгенологу (кусок HTML с галочками mis_docs[], spec/MIS-DOCS.md, часть 5). */
    public function actionPick(int $patientId)
    {
        $patient = $this->findPatient($patientId);

        return $this->renderPartial('_pick', Actions::list((int) $patient->id));
    }

    /** Документ МИС «как на почту» — PDF в браузере. */
    public function actionOpen(int $patientId, int $branch, int $doc)
    {
        $patient = $this->findPatient($patientId);
        try {
            [$pdf, $name] = Actions::open((int) $patient->id, $branch, $doc);
        } catch (\Throwable $e) {
            throw new NotFoundHttpException($e->getMessage());
        }
        AuditLog::log('mis_document', $branch . ':' . $doc, AuditLog::ACTION_RUN, ['view' => [null, 'пациент ' . $patient->moid]]);

        return Yii::$app->response->sendContentAsFile($pdf, $name, ['mimeType' => 'application/pdf', 'inline' => true]);
    }

    /** История документа в МИС (кусок HTML). */
    public function actionHistory(int $patientId, int $branch, int $doc)
    {
        $patient = $this->findPatient($patientId);
        try {
            $rows = Actions::history((int) $patient->id, $branch, $doc);
        } catch (\Throwable $e) {
            throw new NotFoundHttpException($e->getMessage());
        }

        return $this->renderPartial('_history', ['rows' => $rows]);
    }

    /** Взять в карточку (не показывается пациенту сам; PDF собирается при открытии и публикации). POST branch, doc, type, doc_date. */
    public function actionTake(int $patientId)
    {
        $patient = $this->findPatient($patientId);
        $req = Yii::$app->request;
        try {
            $d = Actions::take((int) $patient->id, (int) $req->post('branch'), (int) $req->post('doc'), (string) $req->post('type'), (string) $req->post('doc_date'), (int) Yii::$app->user->id);
            Yii::$app->session->setFlash('success', Yii::t('medadmin', 'Документ из МИС добавлен в карточку: «{title}». Пациенту он не показан — покажите, когда проверите.', ['title' => DocumentView::title($d)]));
        } catch (\Throwable $e) {
            Yii::$app->session->setFlash('danger', $e->getMessage());
        }

        return $this->redirect(['patient/view', 'id' => $patient->id, 'tab' => 'docs']);
    }
}
