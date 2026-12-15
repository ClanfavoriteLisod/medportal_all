<?php

namespace frontend\controllers;

use common\components\action\ActionException;
use common\components\notify\ResendNotification;
use common\components\study\StudyActions;
use common\models\Patient;
use Yii;
use yii\web\NotFoundHttpException;

/**
 * Исследования и архивы из карточки пациента: решение «підтвердити / приховати / зняти», размер исследования, пересоздание,
 * повторная выгрузка, скачивание и удаление архива, повторное уведомление пациенту. Отмена и возврат публикации — в
 * `common\components\study\StudyPublication`.
 *
 * Удаление архива (`archive-delete`) разрешено только роли `manageSystem` — правило в SecuredController модуля.
 */
class StudyController extends PatientBaseController
{
    /** Решение по исследованию целиком: approved — видно пациенту в кабинете, hidden — не показывать, pending — снять решение. */
    public function actionStudyDecision(int $id)
    {
        $patient = $this->findPatient($id);
        $iuid = (string) Yii::$app->request->post('iuid');
        $decision = (string) Yii::$app->request->post('decision');
        if (!in_array($decision, StudyActions::DECISIONS, true)) {
            throw new \yii\web\BadRequestHttpException(Yii::t('medadmin', 'Неизвестное решение.'));
        }
        $st = StudyActions::find($patient, $iuid);
        [$level, $message] = StudyActions::decide($patient, $st, $decision, (int) Yii::$app->user->id);
        Yii::$app->session->setFlash($level, $message);

        return $this->redirect(['patient/view', 'id' => $patient->id]);
    }

    /**
     * Повторно отправить пациенту уведомление (SMS и email) о готовом исследовании (POST iuid) или опубликованном документе (POST doc).
     * Сами правила — в `ResendNotification`: каждая отправка отдельное событие в очереди; нужны включённые выключатели, открытый кабинет и номер или email.
     */
    public function actionNotifyResend(int $id)
    {
        $patient = $this->findPatient($id);
        $req = Yii::$app->request;
        $iuid = (string) $req->post('iuid');
        try {
            if ($iuid !== '') {
                StudyActions::find($patient, $iuid);
                [$level, $message] = ResendNotification::study($patient, $iuid);
            } else {
                [$level, $message] = ResendNotification::document($patient, (int) $req->post('doc'));
            }
        } catch (ActionException $e) {
            return $this->failed($patient, $e);
        }
        Yii::$app->session->setFlash($level, $message);

        return $this->redirect(['patient/view', 'id' => $patient->id]);
    }

    /**
     * Ссылка на скачивание готового архива исследования: подписанная ссылка на объект в хранилище создаётся в момент нажатия
     * (действует storage.url_ttl_hours, по умолчанию 24 часа) — на странице постоянной ссылки нет, поэтому она не «протухает».
     * Если срок хранения отсчитывается от первого скачивания (storage.retention_start = download), он начинается здесь.
     */
    public function actionArchiveDownload(int $id, string $iuid)
    {
        $patient = $this->findPatient($id);
        try {
            return $this->redirect(StudyActions::downloadUrl($patient, $iuid));
        } catch (ActionException $e) {
            return $this->failed($patient, $e);
        }
    }

    /** POST со страницы буклета при нажатии «Печать»: запись в журнал пациента. JSON `{ok}`. */
    public function actionBookletPrinted(int $id, string $iuid)
    {
        $patient = $this->findPatient($id);
        Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        try {
            \common\components\cabinet\StudyBooklet::printed($patient, $iuid);
        } catch (ActionException $e) {
            return ['ok' => false];
        }

        return ['ok' => true];
    }

    /** Буклет исследования для печати (QR-код и ссылка на одно исследование): страница открывается в новой вкладке; ?lang= — язык буклета. */
    public function actionBooklet(int $id, string $iuid, string $lang = '')
    {
        $patient = $this->findPatient($id);
        try {
            $html = \common\components\cabinet\StudyBooklet::html($patient, $iuid, $lang, \yii\helpers\Url::to(['study/booklet-printed', 'id' => $patient->id, 'iuid' => $iuid]));
        } catch (ActionException $e) {
            return $this->failed($patient, $e);
        }
        $response = Yii::$app->response;
        $response->format = \yii\web\Response::FORMAT_HTML;
        $response->headers->set('Cache-Control', 'no-store');

        return $html;
    }

    /** Буклет исследования на почту пациента (AJAX из модального окна): JSON `{ok, message}`. */
    public function actionBookletEmail(int $id, string $iuid)
    {
        $patient = $this->findPatient($id);
        Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        try {
            return ['ok' => true, 'message' => \common\components\cabinet\BookletMail::study($patient, $iuid, (string) Yii::$app->request->getBodyParam('to') === 'me', \common\components\cabinet\BookletMail::options(Yii::$app->request))];
        } catch (ActionException $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Выгрузить архив в хранилище заново (хранилище сменили или объект пропал): нужен локальный файл архива на сервере клиники
     * (он остаётся, если выключено archive.delete_local_after_upload). Ссылка и пароль для пациента прежние; пациент пока видит «Готується».
     */
    public function actionArchiveReupload(int $id)
    {
        $patient = $this->findPatient($id);
        $st = StudyActions::find($patient, (string) Yii::$app->request->post('iuid'));

        return $this->done($patient, static fn () => StudyActions::reupload($patient, $st));
    }

    /** Повторить задачу архива с шага, на котором была ошибка (spec/TASKS.md): сделанные шаги не повторяются. */
    public function actionArchiveRetry(int $id)
    {
        $patient = $this->findPatient($id);
        $st = StudyActions::find($patient, (string) Yii::$app->request->post('iuid'));

        return $this->done($patient, static fn () => StudyActions::retry($patient, $st));
    }

    /** Создать архив заново: старый удаляется, исследование снова скачивается из PACS, упаковывается (пароль прежний) и выгружается. */
    public function actionArchiveRebuild(int $id)
    {
        $patient = $this->findPatient($id);
        $st = StudyActions::find($patient, (string) Yii::$app->request->post('iuid'));

        return $this->done($patient, static fn () => StudyActions::rebuild($patient, $st, (int) Yii::$app->user->id));
    }

    /** Удалить архив исследования (из хранилища, с сервера клиники, из базы): пациент увидит, что файл недоступен. Исследование остаётся подтверждённым. */
    public function actionArchiveDelete(int $id)
    {
        $patient = $this->findPatient($id);
        $st = StudyActions::find($patient, (string) Yii::$app->request->post('iuid'));

        return $this->done($patient, static fn () => StudyActions::deleteArchive($patient, $st));
    }

    /** Выполнить действие сервиса и вернуть в карточку: успех — зелёным, причина отказа — красным. */
    private function done(Patient $patient, callable $action)
    {
        try {
            Yii::$app->session->setFlash('success', $action());
        } catch (ActionException $e) {
            return $this->failed($patient, $e);
        }

        return $this->redirect(['patient/view', 'id' => $patient->id]);
    }

    private function failed(Patient $patient, ActionException $e)
    {
        if ($e->status === 404) {
            throw new NotFoundHttpException($e->getMessage());
        }
        if (Yii::$app->request->get('embed')) { // буклет в модальном окне: причину показываем в самом окне, а не карточку пациента внутри него
            Yii::$app->response->format = \yii\web\Response::FORMAT_HTML;

            return '<p style="font:15px Arial,sans-serif;color:#842029;padding:24px">' . \yii\helpers\Html::encode($e->getMessage()) . '</p>';
        }
        Yii::$app->session->setFlash('danger', $e->getMessage());

        return $this->redirect(['patient/view', 'id' => $patient->id]);
    }
}
