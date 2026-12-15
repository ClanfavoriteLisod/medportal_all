<?php

namespace frontend\controllers;

use Medportal\Documents\ActionException as DocumentException;
use Medportal\Documents\Actions as DocumentActions;
use Medportal\Documents\View as DocumentView;
use Medportal\PortalIntake\ActionException;
use Medportal\PortalIntake\File\Actions;
use Medportal\PortalIntake\File\Fetch;
use Medportal\PortalIntake\File\Models\IntakeFile;
use common\components\document\DocumentTargetRule;
use common\components\upload\UploadStatus;
use common\models\Patient;
use Yii;
use yii\data\ActiveDataProvider;

/**
 * Страница «Файлы от пациентов» (пакет portal-intake, spec/PORTAL-INTAKE.md; ТЗ П-12, Б-10, А-15): исследования ZIP и документы после автоматической проверки (воркер portal-intake). Медадмин смотрит отчёт
 * (найденные исследования, предупреждения, дубликаты), скачивает файл и принимает или отклоняет. Принятый документ сразу становится документом
 * пациента; принятое исследование загружает в PACS программа загрузки или медадмин и отмечает «Перенесено».
 * Действия записи — только POST (правило в SecuredController модуля); доступ — accessMedadmin.
 */
class PortalIntakeFileController extends StaffController
{
    public function actionIndex(string $filter = 'open')
    {
        $filter = isset(Actions::FILTERS[$filter]) ? $filter : 'open';
        $provider = new ActiveDataProvider(['query' => IntakeFile::find()->where(['status' => Actions::FILTERS[$filter]])->orderBy(['id' => SORT_DESC]), 'pagination' => ['pageSize' => 30]]);
        $ids = array_unique(array_map(static fn($u) => (int) $u->patient_id, $provider->getModels()));
        $names = $ids === [] ? [] : Patient::namesOf($ids);

        return $this->render('index', ['provider' => $provider, 'filter' => $filter, 'names' => $names, 'counts' => Actions::counts(), 'enabled' => (bool) Yii::$app->settings->get('portal_intake.file.enabled'), 'problems' => Fetch::problems()]);
    }

    /**
     * Скачать файл. Проверенный файл лежит на сервере клиники (upload-spool) — отдаётся оттуда, S3 повторно не читается (платный трафик и канал).
     * Если локальной копии нет (записи до этого изменения) — ссылка на 15 минут прямо из хранилища.
     */
    public function actionDownload(int $id)
    {
        try {
            $src = Actions::source($this->find($id));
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
            $src = Actions::source($u, true);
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

    /**
     * Принять. Исследование — «принято» (дальше PACS); документ — форма (POST: type, doc_date, title, comment, attach = study:<UID> | video:<id>):
     * сразу документ пациента с пометкой «прислал пациент» (spec/PORTAL-INTAKE.md, раздел 6), при выборе — прикреплённый.
     */
    public function actionAccept(int $id)
    {
        return $this->done(function (IntakeFile $u): string {
            if ($u->kind !== UploadStatus::KIND_DOCUMENT) {
                return Actions::accept($u, (int) Yii::$app->user->id);
            }
            $req = Yii::$app->request;
            $patient = Patient::findOne((int) $u->patient_id) ?? throw new ActionException(Yii::t('medadmin', 'Пациент не найден.'), 404);
            [$target, $targetId] = array_pad(explode(':', (string) $req->post('attach', ''), 2), 2, '');
            try {
                $targetId = $target !== '' ? DocumentTargetRule::check($patient, $target, $targetId) : '';
                $doc = Actions::documentAccept($u, (int) Yii::$app->user->id, ['type' => (string) $req->post('type'), 'doc_date' => (string) $req->post('doc_date'),
                    'title' => (string) $req->post('title'), 'comment' => (string) $req->post('comment')]);
                if ($target !== '') {
                    DocumentActions::link([$doc], $target, $targetId, (int) Yii::$app->user->id);
                }
            } catch (DocumentException $e) {
                throw new ActionException($e->getMessage(), $e->status);
            }

            return Yii::t('medadmin', 'Принято: документ «{title}» добавлен пациенту (вкладка «Документы»).', ['title' => DocumentView::title($doc)]);
        }, $id);
    }

    public function actionReject(int $id)
    {
        return $this->done(fn (IntakeFile $u) => Actions::reject($u, (int) Yii::$app->user->id, (string) Yii::$app->request->post('reason')), $id);
    }

    /** Вернуть отклонённую медадмином отправку на рассмотрение (файлы ещё сохранены), чтобы принять и обработать её. */
    public function actionRestore(int $id)
    {
        return $this->done(fn (IntakeFile $u) => Actions::restore($u, (int) Yii::$app->user->id), $id, ['index', 'filter' => 'review'], ['index', 'filter' => 'closed']);
    }

    /** Перенесено в PACS/МИС: файл из «буфера» удаляется. */
    public function actionDone(int $id)
    {
        return $this->done(fn (IntakeFile $u) => Actions::done($u, (int) Yii::$app->user->id), $id);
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

    private function find(int $id): IntakeFile
    {
        try {
            return Actions::find($id);
        } catch (ActionException $e) {
            throw new \yii\web\NotFoundHttpException($e->getMessage());
        }
    }

    /** После действия: в карточку пациента (на нужную вкладку), если оно вызвано оттуда (GET back=<ИД пациента>), иначе на страницу списка. */
    private function back(array $default)
    {
        $patientId = (int) Yii::$app->request->get('back');

        return $patientId > 0 ? $this->redirect(['patient/view', 'id' => $patientId, 'tab' => 'portal-intake-file']) : $this->redirect($default);
    }
}
