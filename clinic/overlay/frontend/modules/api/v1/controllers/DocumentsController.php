<?php
// namespace frontend\modules\api\v1\controllers

namespace frontend\modules\api\v1\controllers;

use common\components\i18n\Tr;
use common\components\action\ActionException;
use common\components\document\DocumentActions;
use common\components\document\DocumentFiles;
use common\components\document\DocumentList;
use common\components\document\DocumentStatus;
use common\components\notify\ResendNotification;
use common\models\PatientDocument;
use common\models\PatientDocumentVersion;
use common\models\PatientEvent;
use frontend\modules\api\v1\resources\DocumentResource;
use Yii;
use yii\web\NotFoundHttpException;
use yii\web\UploadedFile;

/**
 * Документы пациента (только мед.администратор); действия — общий сервис `DocumentActions`, тот же, что у кнопок кабинета.
 *   GET /patients/{id}/documents?dtype=&dstatus=&dfrom=&dto= — список;   POST /patients/{id}/documents — загрузить (multipart: file[], doc_type,
 *   doc_date, comment, publish, iuid — сразу прикрепить к исследованию, merge=1 — фото одним PDF);
 *   POST /documents/{id}/replace (multipart: file) — заменить файл новой версией;   POST /documents/{id}/publish | hide | reupload | notify;
 *   DELETE /documents/{id} — удалить;   POST /documents/{id}/studies {iuid} — прикрепить к исследованию;   DELETE /documents/{id}/studies/{iuid} — открепить;
 *   GET /documents/{id}/file?v=&download=1 — файл (просмотр или скачивание; каждое открытие пишется в журнал; читать как blob с токеном в заголовке).
 */
class DocumentsController extends SecuredController
{
    public function actionIndex(int $id)
    {
        $patient = $this->findPatient($id);
        $req = Yii::$app->request;
        $filter = ['dtype' => (string) $req->get('dtype', ''), 'dstatus' => (string) $req->get('dstatus', ''), 'dfrom' => (string) $req->get('dfrom', ''), 'dto' => (string) $req->get('dto', '')];
        $list = DocumentList::forPatient($patient, $filter);

        // подписи всех исследований пациента («тип описание · дата») — для ссылок на исследования и выбора при прикреплении
        $uids = \common\models\PatientStudyApproval::find()->select('study_iuid')->where(['patient_id' => $patient->id])->column();

        return $this->ok($this->rows($list['items'], $list['status'], $list['links']), ['total' => $list['total'], 'study_labels' => (object) \common\components\patient\EventText::labels((int) $patient->id, array_map('strval', $uids))]);
    }

    public function actionCreate(int $id)
    {
        $patient = $this->findPatient($id);
        $req = Yii::$app->request;
        $body = $this->body();
        $files = [];
        foreach (UploadedFile::getInstancesByName('file') as $f) {
            if ($f->error !== UPLOAD_ERR_NO_FILE) {
                $files[] = ['tmp' => $f->tempName, 'name' => $f->name, 'error' => $f->error];
            }
        }
        $publish = array_key_exists('publish', $body) ? filter_var($body['publish'], FILTER_VALIDATE_BOOLEAN) : null;
        try {
            $r = DocumentActions::upload($patient, $files, [
                'doc_type' => (string) ($body['doc_type'] ?? ''), 'doc_date' => (string) ($body['doc_date'] ?? ''), 'comment' => (string) ($body['comment'] ?? ''),
            ], trim((string) ($body['iuid'] ?? '')), filter_var($body['merge'] ?? false, FILTER_VALIDATE_BOOLEAN), $publish, (int) Yii::$app->user->id);
        } catch (ActionException $e) {
            return $this->actionError($e);
        }
        if ($r['ok'] === 0) {
            return $this->fail(422, 'invalid', $r['message'], ['file' => $r['message']]);
        }
        Yii::$app->response->statusCode = 201;

        return $this->ok(['message' => $r['message'], 'level' => $r['level'], 'errors' => $r['errors'], 'document' => $this->one($r['last'])]);
    }

    public function actionReplace(int $id)
    {
        $f = UploadedFile::getInstanceByName('file');

        return $this->act($id, static fn (PatientDocument $d) => DocumentActions::replace($d, $f === null ? null : ['tmp' => $f->tempName, 'name' => $f->name, 'error' => $f->error], (int) Yii::$app->user->id));
    }

    public function actionPublish(int $id)
    {
        return $this->act($id, static fn (PatientDocument $d) => DocumentActions::publish($d));
    }

    public function actionHide(int $id)
    {
        return $this->act($id, static fn (PatientDocument $d) => DocumentActions::hide($d));
    }

    public function actionReupload(int $id)
    {
        return $this->act($id, static fn (PatientDocument $d) => DocumentActions::reupload($d));
    }

    public function actionRemove(int $id)
    {
        try {
            $doc = DocumentActions::find($id);
            $message = DocumentActions::delete($doc, (int) Yii::$app->user->id);
        } catch (ActionException $e) {
            return $this->actionError($e);
        }

        return $this->ok(['message' => $message]);
    }

    public function actionNotify(int $id)
    {
        try {
            $doc = DocumentActions::find($id);
            [$level, $message] = ResendNotification::document($this->findPatient((int) $doc->patient_id), (int) $doc->id);
        } catch (ActionException $e) {
            return $this->actionError($e);
        }

        return $this->ok(['level' => $level, 'message' => $message]);
    }

    public function actionAttach(int $id)
    {
        $body = $this->body();

        return $this->act($id, static fn (PatientDocument $d) => DocumentActions::attach($d, is_string($body['iuid'] ?? null) ? trim($body['iuid']) : '', (int) Yii::$app->user->id));
    }

    public function actionDetach(int $id, string $uid)
    {
        return $this->act($id, static fn (PatientDocument $d) => DocumentActions::detach($d, $uid));
    }

    public function actionFile(int $id, ?int $v = null)
    {
        try {
            $doc = DocumentActions::find($id);
        } catch (ActionException $e) {
            return $this->actionError($e);
        }
        $item = $doc;
        if ($v !== null && $v !== (int) $doc->version) {
            $item = PatientDocumentVersion::findOne(['document_id' => $doc->id, 'version' => $v]);
            if ($item === null) {
                return $this->fail(404, 'not_found', Yii::t('medadmin', 'Версия не найдена.'));
            }
        }
        $path = DocumentFiles::localPath($item, $doc);
        $content = null;
        if (!is_file($path)) {
            $content = $item === $doc ? DocumentFiles::cloudContent($doc) : null; // локальный оригинал удалён настройкой: берём из хранилища
            if ($content === null) {
                return $this->fail(404, 'not_found', Yii::t('medadmin', 'Файл документа не найден на сервере клиники.'));
            }
        }
        $download = (bool) Yii::$app->request->get('download');
        PatientEvent::document((int) $doc->patient_id, (int) $doc->id, $download ? 'download' : 'view', Tr::fmt('{action} файл v{version}: {file}', ['action' => $download ? Tr::src('скачан') : Tr::src('просмотрен'), 'version' => $item->version, 'file' => $item->filename]));
        Yii::$app->response->headers->set('X-Content-Type-Options', 'nosniff');

        if ($content !== null) {
            return Yii::$app->response->sendContentAsFile($content, $item->filename, ['inline' => !$download, 'mimeType' => $item->mime]);
        }

        return Yii::$app->response->sendFile($path, $item->filename, ['inline' => !$download, 'mimeType' => $item->mime]);
    }

    /** Выполнить действие над документом: успех — {message, document}, отказ — ошибка с кодом из ActionException. */
    private function act(int $id, callable $action): array
    {
        try {
            $doc = DocumentActions::find($id);
            $message = $action($doc);
        } catch (ActionException $e) {
            return $this->actionError($e);
        }
        $doc = PatientDocument::findOne($id);

        return $this->ok(['message' => $message, 'document' => $doc === null || $doc->deleted_at !== null ? null : $this->one($doc)]);
    }

    private function one(?PatientDocument $d): ?array
    {
        if ($d === null) {
            return null;
        }
        $d->refresh();
        $status = DocumentStatus::status($d, DocumentStatus::outboxStatuses([$d->uid])[$d->uid] ?? null);
        $links = \common\models\PatientDocumentStudy::find()->select('study_iuid')->where(['document_id' => $d->id])->orderBy(['attached_at' => SORT_ASC])->column();

        return $this->rows([$d], [$d->uid => $status], [(int) $d->id => $links])[0];
    }

    /**
     * @param PatientDocument[] $docs
     * @param array<string,array{0:string,1:string}> $status по uid документа
     * @param array<int,string[]> $links Study UID по id документа
     */
    private function rows(array $docs, array $status, array $links): array
    {
        $versions = [];
        if ($docs !== []) {
            foreach (PatientDocumentVersion::find()->where(['document_id' => array_map(static fn ($d) => $d->id, $docs)])->orderBy(['version' => SORT_DESC])->all() as $v) {
                $versions[(int) $v->document_id][] = $v;
            }
        }

        $counts = [];
        if ($docs !== []) {
            foreach (\common\models\PatientEvent::find()->select(['entity_key', 'n' => 'COUNT(*)'])->where(['entity' => 'document', 'patient_id' => $docs[array_key_first($docs)]->patient_id, 'entity_key' => array_map(static fn ($d) => (string) $d->id, $docs)])->groupBy('entity_key')->asArray()->all() as $c) {
                $counts[(int) $c['entity_key']] = (int) $c['n'];
            }
        }

        return array_map(static fn (PatientDocument $d): array => DocumentResource::row($d, $status[$d->uid], $links[(int) $d->id] ?? [], $versions[(int) $d->id] ?? []) + ['events_count' => $counts[(int) $d->id] ?? 0], $docs);
    }
}
