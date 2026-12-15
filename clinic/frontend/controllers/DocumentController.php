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
            $target = (string) $req->post('target', '');
            $targetId = $target !== '' ? self::checkTarget($patient, $target, (string) $req->post('target_id')) : '';
            $docs = Actions::create((int) $patient->id, $files, [
                'type' => (string) $req->post('type'), 'doc_date' => (string) $req->post('doc_date'), 'title' => (string) $req->post('title'), 'comment' => (string) $req->post('comment'),
            ], (bool) $req->post('merge'), $req->post('visible') === null ? null : (bool) $req->post('visible'), (int) Yii::$app->user->id);
            if ($target !== '') {
                Actions::link($docs, $target, $targetId, (int) Yii::$app->user->id); // загружено из колонки «Документы» исследования или видео
            }

            return Yii::t('medadmin', 'Загружено документов: {n}.', ['n' => count($docs)]);
        }, match ((string) $req->post('target', '')) { 'study' => 'studies', 'video' => 'videos', default => 'docs' });
    }

    /** Прикрепить документы пациента к исследованию или видео (POST: target, target_id, docs[]). */
    public function actionLink(int $patientId)
    {
        $patient = $this->findPatient($patientId);
        $req = Yii::$app->request;

        return $this->done((int) $patient->id, static function () use ($patient, $req): string {
            $target = (string) $req->post('target');
            $targetId = self::checkTarget($patient, $target, (string) $req->post('target_id'));
            $ids = array_map('intval', (array) $req->post('docs', []));
            $docs = $ids === [] ? [] : Document::alive()->andWhere(['id' => $ids, 'patient_id' => (int) $patient->id])->all();
            $n = Actions::link($docs, $target, $targetId, (int) Yii::$app->user->id);

            return Yii::t('medadmin', 'Прикреплено документов: {n}.', ['n' => $n]);
        }, $req->post('target') === 'video' ? 'videos' : 'studies');
    }

    /** Открепить документ (POST: target, target_id). */
    public function actionUnlink(int $id)
    {
        $doc = $this->findDocument($id);
        $req = Yii::$app->request;

        return $this->done((int) $doc->patient_id, static function () use ($doc, $req): string {
            Actions::unlink($doc, (string) $req->post('target'), (string) $req->post('target_id'), (int) Yii::$app->user->id);

            return Yii::t('medadmin', 'Документ откреплён. Из документов пациента он не удаляется.');
        }, $req->post('target') === 'video' ? 'videos' : 'studies');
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

    /** Объект прикрепления принадлежит пациенту: исследование — UID из цифр и точек, видео — запись этого пациента. @throws ActionException */
    private static function checkTarget(\common\models\Patient $patient, string $target, string $targetId): string
    {
        $ok = match ($target) {
            'study' => preg_match('/^[0-9]+(\.[0-9]+){2,}$/', $targetId) === 1 && strlen($targetId) <= 64,
            'video' => \common\models\VideoRecord::alive()->andWhere(['id' => (int) $targetId, 'patient_id' => (int) $patient->id])->exists(),
            default => false,
        };
        if (!$ok) {
            throw new ActionException(Yii::t('medadmin', 'Неизвестно, к чему прикреплять.'));
        }

        return $targetId;
    }

    private function done(int $patientId, callable $fn, string $tab = 'docs')
    {
        try {
            Yii::$app->session->setFlash('success', $fn());
        } catch (ActionException $e) {
            Yii::$app->session->setFlash('danger', $e->getMessage());
        }

        return $this->redirect(['patient/view', 'id' => $patientId, 'tab' => $tab]);
    }
}
