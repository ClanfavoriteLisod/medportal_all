<?php
// namespace frontend\modules\api\v1\controllers

namespace frontend\modules\api\v1\controllers;

use common\components\action\ActionException;
use common\components\upload\UploadActions;
use common\models\Patient;
use common\models\PatientDocument;
use common\models\PatientUpload;
use frontend\modules\api\v1\resources\UploadResource;
use Yii;

/**
 * Отправки пациентов — исследования ZIP и документы после автоматической проверки (только мед.администратор); решения — общий сервис `UploadActions`,
 * тот же, что у кнопок страницы «Від пацієнтів».
 *   GET /uploads?filter=open|review|accepted|closed|all&patient=&page=&per_page= — список (all — без отбора по состоянию; patient — только отправки пациента) (meta.counts — сколько в каждом фильтре);   GET /uploads/{id} — карточка (с паролем архива);
 *   POST /uploads/{id}/accept | restore | done;   POST /uploads/{id}/reject {reason} — причину увидит пациент;
 *   GET /uploads/{id}/file — файл (с сервера клиники; если копии нет — 302 на ссылку хранилища на 15 минут; читать как blob с токеном в заголовке).
 * Принятое в PACS и МИС автоматически не переносится: файл скачивают, переносят вручную и отмечают «Перенесено».
 */
class UploadsController extends SecuredController
{
    public function actionIndex()
    {
        $filter = (string) Yii::$app->request->get('filter', 'open');
        $filter = $filter === 'all' || isset(UploadActions::FILTERS[$filter]) ? $filter : 'open';
        [$page, $per] = $this->paging();
        // filter=all — без отбора по состоянию (вкладка «Від пацієнта» в карточке пациента); patient= — только отправки этого пациента
        $query = PatientUpload::find()->orderBy(['id' => SORT_DESC]);
        if ($filter !== 'all') {
            $query->andWhere(['status' => UploadActions::FILTERS[$filter]]);
        }
        if ((int) Yii::$app->request->get('patient') > 0) {
            $query->andWhere(['patient_id' => (int) Yii::$app->request->get('patient')]);
        }
        $total = (int) (clone $query)->count();
        $rows = $query->offset(($page - 1) * $per)->limit($per)->all();
        $ids = array_values(array_unique(array_filter(array_map(static fn (PatientUpload $u) => $u->patient_id !== null ? (int) $u->patient_id : null, $rows))));
        $names = $ids === [] ? [] : Patient::namesOf($ids);
        $docs = $this->documentIds($rows);

        return $this->ok(
            array_map(static fn (PatientUpload $u): array => UploadResource::row($u, $names[$u->patient_id] ?? null, $docs[(int) $u->id] ?? null), $rows),
            ['filter' => $filter, 'page' => $page, 'per_page' => $per, 'total' => $total, 'pages' => (int) ceil($total / $per), 'counts' => UploadActions::counts(), 'enabled' => (bool) Yii::$app->settings->get('upload.enabled'), 'problems' => \common\components\upload\UploadIntake::problems(), 'doc_accept_mode' => (string) Yii::$app->settings->get('upload.doc_accept_mode')]
        );
    }

    public function actionView(int $id)
    {
        try {
            $u = UploadActions::find($id);
        } catch (ActionException $e) {
            return $this->actionError($e);
        }
        Yii::$app->response->headers->set('Cache-Control', 'no-store'); // в ответе пароль архива
        $names = $u->patient_id !== null ? Patient::namesOf([(int) $u->patient_id]) : [];

        return $this->ok(UploadResource::row($u, $names[$u->patient_id] ?? null, $this->documentIds([$u])[(int) $u->id] ?? null, true));
    }

    public function actionAccept(int $id)
    {
        return $this->act($id, static fn (PatientUpload $u) => UploadActions::accept($u, (int) Yii::$app->user->id));
    }

    public function actionReject(int $id)
    {
        $reason = (string) ($this->body()['reason'] ?? '');

        return $this->act($id, static fn (PatientUpload $u) => UploadActions::reject($u, (int) Yii::$app->user->id, $reason));
    }

    public function actionRestore(int $id)
    {
        return $this->act($id, static fn (PatientUpload $u) => UploadActions::restore($u, (int) Yii::$app->user->id));
    }

    public function actionDone(int $id)
    {
        return $this->act($id, static fn (PatientUpload $u) => UploadActions::done($u, (int) Yii::$app->user->id));
    }

    public function actionRemove(int $id)
    {
        try {
            $message = UploadActions::delete(UploadActions::find($id));
        } catch (ActionException $e) {
            return $this->actionError($e);
        }

        return $this->ok(['message' => $message]);
    }

    public function actionFile(int $id)
    {
        try {
            $src = UploadActions::source(UploadActions::find($id));
        } catch (ActionException $e) {
            return $this->actionError($e);
        }
        if (isset($src['path'])) {
            @set_time_limit(0);
            Yii::$app->response->headers->set('X-Content-Type-Options', 'nosniff');

            return Yii::$app->response->sendFile($src['path'], $src['name'], ['inline' => false]);
        }

        return $this->redirect($src['url']);
    }

    /** Выполнить решение: успех — {message, upload}, отказ — ошибка с кодом из ActionException. */
    private function act(int $id, callable $action): array
    {
        try {
            $u = UploadActions::find($id);
            $message = $action($u);
        } catch (ActionException $e) {
            return $this->actionError($e);
        }
        $u->refresh();
        $names = $u->patient_id !== null ? Patient::namesOf([(int) $u->patient_id]) : [];

        return $this->ok(['message' => $message, 'upload' => UploadResource::row($u, $names[$u->patient_id] ?? null, $this->documentIds([$u])[(int) $u->id] ?? null)]);
    }

    /**
     * Документы, созданные из принятых отправок.
     *
     * @param PatientUpload[] $uploads
     * @return array<int,int> ИД отправки => ИД документа
     */
    private function documentIds(array $uploads): array
    {
        if ($uploads === []) {
            return [];
        }

        return array_map('intval', PatientDocument::find()->select(['id', 'upload_id'])->where(['upload_id' => array_map(static fn (PatientUpload $u) => (int) $u->id, $uploads), 'deleted_at' => null])->indexBy('upload_id')->column());
    }
}
