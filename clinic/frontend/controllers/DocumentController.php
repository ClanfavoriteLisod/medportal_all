<?php

namespace frontend\controllers;

use Medportal\Documents\ActionException;
use Medportal\Documents\Actions;
use Medportal\Documents\FileFetch;
use Medportal\Documents\Models\Document;
use Medportal\Documents\Publication;
use Medportal\Documents\Removal;
use Yii;
use yii\web\NotFoundHttpException;
use yii\web\UploadedFile;

/**
 * Документы пациента в карточке (вкладка «Документы», пакет medportal/documents, spec/DOCUMENTS.md): загрузить, заменить файл, изменить,
 * показать пациенту / скрыть / повторить, удалить, открыть файл. Права — модуль «Документы» (AppModule::actions).
 */
class DocumentController extends PatientBaseController
{
    /** Загрузить документы пациенту (POST: files[], type, doc_date, title, comment, visible, merge). */
    public function actionUpload(int $patientId)
    {
        $patient = $this->findPatient($patientId);
        $req = Yii::$app->request;
        $files = array_map(static fn (UploadedFile $f) => [$f->tempName, $f->name], UploadedFile::getInstancesByName('files'));

        return $this->done((int) $patient->id, static function () use ($patient, $req, $files): string {
            $docs = Actions::create((int) $patient->id, $files, [
                'type' => (string) $req->post('type'), 'doc_date' => (string) $req->post('doc_date'), 'title' => (string) $req->post('title'), 'comment' => (string) $req->post('comment'),
            ], (bool) $req->post('merge'), $req->post('visible') === null ? null : (bool) $req->post('visible'), (int) Yii::$app->user->id);

            return Yii::t('medadmin', 'Загружено документов: {n}.', ['n' => count($docs)]);
        });
    }

    /** Новая версия файла (POST: file). */
    public function actionReplace(int $id)
    {
        $doc = $this->findDocument($id);
        $f = UploadedFile::getInstanceByName('file');

        return $this->done((int) $doc->patient_id, static function () use ($doc, $f): string {
            if ($f === null) {
                throw new ActionException(Yii::t('medadmin', 'Выберите файл.'));
            }
            Actions::replace($doc, $f->tempName, $f->name, (int) Yii::$app->user->id);

            return Yii::t('medadmin', 'Файл заменён (версия {n}).', ['n' => $doc->version]);
        });
    }

    /** Изменить тип, дату, название, комментарий (POST). */
    public function actionUpdate(int $id)
    {
        $doc = $this->findDocument($id);
        $req = Yii::$app->request;

        return $this->done((int) $doc->patient_id, static function () use ($doc, $req): string {
            Actions::update($doc, ['type' => (string) $req->post('type'), 'doc_date' => (string) $req->post('doc_date'), 'title' => (string) $req->post('title'), 'comment' => (string) $req->post('comment')], (int) Yii::$app->user->id);

            return Yii::t('medadmin', 'Документ изменён.');
        });
    }

    public function actionShow(int $id)
    {
        $doc = $this->findDocument($id);

        return $this->done((int) $doc->patient_id, static function () use ($doc): string {
            Publication::show($doc, (int) Yii::$app->user->id);

            return Yii::t('medadmin', 'Документ готовится для пациента: появится на портале после выгрузки в облако.');
        });
    }

    public function actionHide(int $id)
    {
        $doc = $this->findDocument($id);

        return $this->done((int) $doc->patient_id, static function () use ($doc): string {
            Publication::hide($doc, (int) Yii::$app->user->id);

            return Yii::t('medadmin', 'Документ скрыт от пациента.');
        });
    }

    public function actionRetry(int $id)
    {
        $doc = $this->findDocument($id);

        return $this->done((int) $doc->patient_id, static function () use ($doc): string {
            Publication::retry($doc, (int) Yii::$app->user->id);

            return Yii::t('medadmin', 'Публикация запущена заново.');
        });
    }

    public function actionDelete(int $id)
    {
        $doc = $this->findDocument($id);

        return $this->done((int) $doc->patient_id, static function () use ($doc): string {
            Removal::remove($doc, (int) Yii::$app->user->id);

            return Yii::t('medadmin', 'Документ удалён.');
        });
    }

    /** Файл текущей версии (с сервера клиники или из облака); download=1 — скачать, иначе открыть в браузере. */
    public function actionFile(int $id, int $download = 0)
    {
        $doc = $this->findDocument($id);
        try {
            [$tmp, $v] = FileFetch::toTemp($doc);
        } catch (ActionException $e) {
            throw new NotFoundHttpException($e->getMessage());
        }
        $data = (string) file_get_contents($tmp);
        @unlink($tmp);

        return Yii::$app->response->sendContentAsFile($data, (string) $v->filename, ['mimeType' => (string) $v->mime, 'inline' => !$download]);
    }

    private function findDocument(int $id): Document
    {
        return Document::alive()->andWhere(['id' => $id])->one() ?? throw new NotFoundHttpException(Yii::t('medadmin', 'Документ не найден.'));
    }

    private function done(int $patientId, callable $fn)
    {
        try {
            Yii::$app->session->setFlash('success', $fn());
        } catch (ActionException $e) {
            Yii::$app->session->setFlash('danger', $e->getMessage());
        }

        return $this->redirect(['patient/view', 'id' => $patientId, 'tab' => 'docs']);
    }
}
