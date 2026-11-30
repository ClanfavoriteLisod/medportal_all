<?php

namespace frontend\modules\medadmin\controllers;

use common\components\action\ActionException;
use common\components\upload\UploadActions;
use common\models\Patient;
use common\models\PatientUpload;
use Yii;
use yii\data\ActiveDataProvider;

/**
 * Присланное пациентами (ТЗ П-12, Б-10, А-15): исследования ZIP и документы после автоматической проверки (воркер upload-intake). Медадмин смотрит отчёт
 * (найденные исследования, предупреждения, дубликаты), скачивает файл и принимает или отклоняет. Принятое НЕ загружается в PACS и МИС автоматически:
 * медадмин скачивает файл, переносит исследование в PACS, а документ — в МИС, и отмечает «Перенесено» (файл при этом удаляется из «буфера»).
 * Действия записи — только POST (правило в SecuredController модуля); доступ — accessMedadmin.
 */
class UploadController extends SecuredController
{
    public function actionIndex(string $filter = 'open')
    {
        $filter = isset(UploadActions::FILTERS[$filter]) ? $filter : 'open';
        $provider = new ActiveDataProvider(['query' => PatientUpload::find()->where(['status' => UploadActions::FILTERS[$filter]])->orderBy(['id' => SORT_DESC]), 'pagination' => ['pageSize' => 30]]);
        $ids = array_unique(array_map(static fn($u) => (int) $u->patient_id, $provider->getModels()));
        $names = $ids === [] ? [] : Patient::namesOf($ids);

        return $this->render('index', ['provider' => $provider, 'filter' => $filter, 'names' => $names, 'counts' => UploadActions::counts(), 'enabled' => (bool) Yii::$app->settings->get('upload.enabled'), 'problems' => \common\components\upload\UploadIntake::problems()]);
    }

    /**
     * Скачать файл. Проверенный файл лежит на сервере клиники (upload-spool) — отдаётся оттуда, S3 повторно не читается (платный трафик и канал).
     * Если локальной копии нет (записи до этого изменения) — ссылка на 15 минут прямо из хранилища.
     */
    public function actionDownload(int $id)
    {
        try {
            $src = UploadActions::source($this->find($id));
        } catch (ActionException $e) {
            Yii::$app->session->setFlash('danger', $e->getMessage());

            return $this->back(['index']);
        }
        if (isset($src['path'])) {
            @set_time_limit(0);

            return Yii::$app->response->sendFile($src['path'], $src['name'], ['inline' => false]);
        }

        return $this->redirect($src['url']);
    }

    /** Просмотр документа (PDF, JPG, PNG) в браузере без скачивания; для остального — обычное скачивание. Доступно тем же статусам, что и «Скачать». */
    public function actionView(int $id)
    {
        $u = $this->find($id);
        $mime = $u->previewMime();
        if ($mime === null) {
            return $this->redirect(['download', 'id' => $id]);
        }
        try {
            $src = UploadActions::source($u, true);
        } catch (ActionException $e) {
            Yii::$app->session->setFlash('danger', $e->getMessage());

            return $this->back(['index']);
        }
        if (isset($src['path'])) {
            $h = Yii::$app->response->headers;
            $h->set('X-Content-Type-Options', 'nosniff');
            $h->set('Content-Security-Policy', 'sandbox'); // присланный пациентом файл не должен выполнять ничего на странице клиники

            return Yii::$app->response->sendFile($src['path'], $src['name'], ['inline' => true, 'mimeType' => $mime]);
        }

        return $this->redirect($src['url']);
    }

    public function actionAccept(int $id)
    {
        return $this->done(fn (PatientUpload $u) => UploadActions::accept($u, (int) Yii::$app->user->id), $id);
    }

    public function actionReject(int $id)
    {
        return $this->done(fn (PatientUpload $u) => UploadActions::reject($u, (int) Yii::$app->user->id, (string) Yii::$app->request->post('reason')), $id);
    }

    /** Вернуть отклонённую медадмином отправку на рассмотрение (файлы ещё сохранены), чтобы принять и обработать её. */
    public function actionRestore(int $id)
    {
        return $this->done(fn (PatientUpload $u) => UploadActions::restore($u, (int) Yii::$app->user->id), $id, ['index', 'filter' => 'review'], ['index', 'filter' => 'closed']);
    }

    /** Перенесено в PACS/МИС: файл из «буфера» удаляется. */
    public function actionDone(int $id)
    {
        return $this->done(fn (PatientUpload $u) => UploadActions::done($u, (int) Yii::$app->user->id), $id);
    }

    /** Убрать из списка рассмотренную отправку. */
    public function actionDelete(int $id)
    {
        return $this->done(static fn (PatientUpload $u) => UploadActions::delete($u), $id, ['index', 'filter' => 'closed'], ['index', 'filter' => 'closed']);
    }

    /** Выполнить действие сервиса: сообщение — зелёным, отказ — красным; затем вернуть пользователя туда, откуда он пришёл. */
    private function done(callable $action, int $id, array $okBack = ['index'], array $failBack = ['index'])
    {
        try {
            $u = $this->find($id);
            Yii::$app->session->setFlash('success', $action($u));

            return $this->back($okBack);
        } catch (ActionException $e) {
            Yii::$app->session->setFlash('danger', $e->getMessage());

            return $this->back($failBack);
        }
    }

    private function find(int $id): PatientUpload
    {
        try {
            return UploadActions::find($id);
        } catch (ActionException $e) {
            throw new \yii\web\NotFoundHttpException($e->getMessage());
        }
    }

    /** После действия: в карточку пациента (на нужную вкладку), если оно вызвано оттуда (GET back=<ИД пациента>), иначе на страницу списка. */
    private function back(array $default)
    {
        $patientId = (int) Yii::$app->request->get('back');

        return $patientId > 0 ? $this->redirect(['patient/view', 'id' => $patientId, 'tab' => 'uploads']) : $this->redirect($default);
    }
}
