<?php

namespace frontend\modules\medadmin\controllers;

use common\components\i18n\Tr;
use common\components\action\ActionException;
use common\components\document\DocumentActions;
use common\components\document\DocumentFiles;
use common\models\Patient;
use common\models\PatientDocument;
use common\models\PatientDocumentVersion;
use Yii;
use yii\web\NotFoundHttpException;
use yii\web\UploadedFile;

/**
 * Документы пациента в кабинете мед.администратора (ТЗ А-4, А-7…А-9, А-16): загрузить, заменить файл, показать/скрыть, удалить, прикрепить к
 * исследованию и открепить. Права — в SecuredController модуля; изменяющие действия — только POST (список в SecuredController).
 * Просмотр и скачивание файла пишутся в журнал аудита (Б-6). Сами действия — в `common\components\document\DocumentActions` (их же вызывает API).
 */
class DocumentController extends SecuredController
{
    public function actionUpload(int $patientId)
    {
        $patient = $this->findPatient($patientId);
        $req = Yii::$app->request;
        $publish = $req->post('publish');
        $iuid = trim((string) $req->post('iuid'));
        $files = array_map(static fn (UploadedFile $f) => ['tmp' => $f->tempName, 'name' => $f->name, 'error' => $f->error], array_values(array_filter(UploadedFile::getInstancesByName('file'), static fn ($f) => $f->error !== UPLOAD_ERR_NO_FILE)));
        try {
            $r = DocumentActions::upload($patient, $files, [
                'doc_type' => (string) $req->post('doc_type'), 'doc_date' => (string) $req->post('doc_date'), 'comment' => (string) $req->post('comment'),
            ], $iuid, $req->post('merge') === '1', $publish === null ? null : (bool) $publish, (int) Yii::$app->user->id);
        } catch (ActionException $e) {
            Yii::$app->session->setFlash('danger', $e->getMessage());

            return $this->redirect(['patient/view', 'id' => $patient->id, '#' => 'study-' . $iuid]);
        }
        Yii::$app->session->setFlash($r['level'], $r['message']);
        $last = $r['last'];

        return $this->redirect(['patient/view', 'id' => $patient->id, '#' => $iuid !== '' ? 'study-' . $iuid : ($last !== null ? 'doc-' . $last->id : 'documents')]);
    }

    public function actionReplace(int $id)
    {
        $doc = $this->findDocument($id);
        $file = UploadedFile::getInstanceByName('file');

        return $this->done($doc, static fn () => DocumentActions::replace($doc, $file === null ? null : ['tmp' => $file->tempName, 'name' => $file->name, 'error' => $file->error], (int) Yii::$app->user->id));
    }

    /** Показать пациенту; если облачной копии нет (портал был недоступен) — выгрузить и передать заново. */
    public function actionPublish(int $id)
    {
        $doc = $this->findDocument($id);

        return $this->done($doc, static fn () => DocumentActions::publish($doc));
    }

    /** Выгрузить копию для пациента заново: если хранилище сменили или объект пропал. Оригинал берётся с сервера клиники. */
    public function actionReupload(int $id)
    {
        $doc = $this->findDocument($id);

        return $this->done($doc, static fn () => DocumentActions::reupload($doc));
    }

    public function actionHide(int $id)
    {
        $doc = $this->findDocument($id);

        return $this->done($doc, static fn () => DocumentActions::hide($doc));
    }

    public function actionDelete(int $id)
    {
        $doc = $this->findDocument($id);

        return $this->done($doc, static fn () => DocumentActions::delete($doc, (int) Yii::$app->user->id));
    }

    /** Прикрепить к исследованию из PACS этого пациента (А-16). */
    public function actionAttach(int $patientId)
    {
        $doc = $this->findDocument((int) Yii::$app->request->post('doc'));
        if ((int) $doc->patient_id !== $patientId) {
            throw new NotFoundHttpException(Yii::t('medadmin', 'Документ не найден.'));
        }

        return $this->done($doc, static fn () => DocumentActions::attach($doc, (string) Yii::$app->request->post('iuid'), (int) Yii::$app->user->id));
    }

    /** Открепить: документ остаётся в списке документов пациента. */
    public function actionDetach(int $id)
    {
        $doc = $this->findDocument($id);

        return $this->done($doc, static fn () => DocumentActions::detach($doc, (string) Yii::$app->request->post('iuid')));
    }

    /** Просмотр в браузере (PDF, изображение) или скачивание (?download=1); версия — ?v=N. Каждое открытие пишется в аудит. */
    public function actionFile(int $id, ?int $v = null)
    {
        $doc = $this->findDocument($id);
        $item = $doc;
        if ($v !== null && $v !== (int) $doc->version) {
            $item = PatientDocumentVersion::findOne(['document_id' => $doc->id, 'version' => $v]) ?? throw new NotFoundHttpException(Yii::t('medadmin', 'Версия не найдена.'));
        }
        $path = DocumentFiles::localPath($item, $doc);
        $content = null;
        if (!is_file($path)) {
            $content = $item === $doc ? DocumentFiles::cloudContent($doc) : null; // локальный оригинал удалён настройкой: берём из хранилища
            if ($content === null) {
                throw new NotFoundHttpException(Yii::t('medadmin', 'Файл документа не найден на сервере клиники.'));
            }
        }
        $download = (bool) Yii::$app->request->get('download');
        \common\models\PatientEvent::document((int) $doc->patient_id, (int) $doc->id, $download ? 'download' : 'view', Tr::fmt('{action} файл v{version}: {file}', ['action' => $download ? Tr::src('скачан') : Tr::src('просмотрен'), 'version' => $item->version, 'file' => $item->filename]));
        Yii::$app->response->headers->set('X-Content-Type-Options', 'nosniff');

        if ($content !== null) {
            return Yii::$app->response->sendContentAsFile($content, $item->filename, ['inline' => !$download, 'mimeType' => $item->mime]);
        }

        return Yii::$app->response->sendFile($path, $item->filename, ['inline' => !$download, 'mimeType' => $item->mime]);
    }

    /** Выполнить действие сервиса и вернуться к документу: успех — зелёным, причина отказа — красным. */
    private function done(PatientDocument $doc, callable $action)
    {
        try {
            Yii::$app->session->setFlash('success', $action());
        } catch (ActionException $e) {
            Yii::$app->session->setFlash('danger', $e->getMessage());
        }

        return $this->back($doc);
    }

    /** Возврат туда, откуда пришли: действие из карточки исследования (ret=study) — к этому исследованию, иначе — к строке документа; блок подсвечивается. */
    private function back(PatientDocument $doc)
    {
        $req = Yii::$app->request;
        $iuid = (string) $req->post('iuid');
        $anchor = $req->post('ret') === 'study' && preg_match('/^[0-9]+(\.[0-9]+)*$/', $iuid) === 1 ? 'study-' . $iuid : 'doc-' . $doc->id;

        return $this->redirect(['patient/view', 'id' => $doc->patient_id, '#' => $anchor]);
    }

    private function findDocument(int $id): PatientDocument
    {
        try {
            return DocumentActions::find($id);
        } catch (ActionException $e) {
            throw new NotFoundHttpException($e->getMessage());
        }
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
