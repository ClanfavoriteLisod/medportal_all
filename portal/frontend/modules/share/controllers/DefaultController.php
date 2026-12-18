<?php

namespace frontend\modules\share\controllers;

use common\components\portal\ShareAuth;
use Medportal\PortalLink\Sync\EventApi;
use common\models\Document;
use Medportal\PortalLink\Models\PortalEvent;
use common\models\StudyShare;
use Yii;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * Страница исследования для получателя ссылки. Всё, что видит и делает получатель, пишется событиями для клиники (журнал активности пациента):
 * открытие, скачивание архива, пароль, документ. Объект в хранилище проверяется так же, как в кабинете пациента.
 */
class DefaultController extends SecuredController
{
    /** Страница входа по ссылке: ключ берётся из фрагмента адреса и меняется на сеанс POST-запросом; во фрагменте он остаётся (страницу можно обновить или сохранить в закладки, а несколько ссылок открываются рядом). */
    public function actionOpen()
    {
        return $this->render('open');
    }

    public function actionExchange()
    {
        Yii::$app->response->format = Response::FORMAT_JSON;
        $ip = (string) Yii::$app->request->getUserIP();
        $r = (new ShareAuth())->attempt((string) Yii::$app->request->post('k'), $ip);
        if ($r['share'] === null) {
            Yii::$app->response->statusCode = 403;

            return ['ok' => false, 'message' => $r['error']];
        }
        ShareAuth::login($r['share']);
        $r['share']->updateCounters(['open_count' => 1]);
        $r['share']->updateAttributes(['last_opened_at' => time()]);
        $this->record(EventApi::TYPE_SHARE_OPENED, $r['share'], (string) $r['share']->study_uid);

        return ['ok' => true, 'redirect' => \yii\helpers\Url::to(['/share/default/index', 't' => $r['share']->tag()])];
    }

    public function actionIndex()
    {
        $share = ShareAuth::current();
        $study = $share->study();
        if ($study === null || !in_array($study->status, ['preparing', 'ready', 'expired'], true)) {
            return $this->render('gone', ['reason' => Yii::t('portal', 'Исследование больше недоступно.')]);
        }
        $docs = Document::forStudies((int) $share->patient_id, [$study->study_uid])[$study->study_uid] ?? [];

        return $this->render('index', ['share' => $share, 'study' => $study, 'docs' => $docs, 'patient' => \common\models\Patient::findOne((int) $share->patient_id)]);
    }

    public function actionGone()
    {
        Yii::$app->response->statusCode = 403;

        return $this->render('gone', ['reason' => Yii::t('portal', 'Ссылка сейчас недоступна: она недействительна, срок её действия истёк или исследование временно скрыто. Обратитесь к тому, кто дал вам ссылку, — в клинику или к пациенту.')]);
    }

    public function actionExit()
    {
        ShareAuth::logout();

        return $this->redirect(['/share/default/gone']);
    }

    public function actionDownload()
    {
        $share = ShareAuth::current();
        $study = $this->readyStudy($share);
        if ($study === null) {
            Yii::$app->session->setFlash('danger', Yii::t('portal', 'Архив недоступен: срок его хранения истёк или он ещё не готов.'));

            return $this->redirect(['/share/default/index', 't' => $share->tag()]);
        }
        try {
            $store = \common\components\storage\StorageRegistry::forCode($study->archive_storage);
            if (!$store->exists((string) $study->archive_key)) {
                Yii::$app->session->setFlash('danger', Yii::t('portal', 'Файл временно недоступен. Обратитесь к пациенту.'));

                return $this->redirect(['/share/default/index', 't' => $share->tag()]);
            }
            $url = $store->presignDownload((string) $study->archive_key, max(60, 3600 * (int) Yii::$app->settings->get('storage.url_ttl_hours')), $study->archive_name . '.zip');
        } catch (\Throwable $e) {
            Yii::error('Ссылка на архив (доступ по ссылке) ' . $study->study_uid . ': ' . $e->getMessage(), 'portal');
            Yii::$app->session->setFlash('danger', Yii::t('portal', 'Не удалось получить ссылку. Попробуйте позже.'));

            return $this->redirect(['/share/default/index', 't' => $share->tag()]);
        }
        $share->updateCounters(['download_count' => 1]);
        $this->record(EventApi::TYPE_SHARE_DOWNLOAD, $share, (string) $study->study_uid);

        return $this->redirect($url);
    }

    public function actionPassword()
    {
        Yii::$app->response->format = Response::FORMAT_JSON;
        $share = ShareAuth::current();
        $study = $this->readyStudy($share);
        $password = $study?->plainPassword();
        if ($study === null || $password === null || $password === '') {
            return ['ok' => false, 'message' => Yii::t('portal', 'Пароль недоступен. Обратитесь к пациенту.')];
        }
        $this->record(EventApi::TYPE_SHARE_PASSWORD, $share, (string) $study->study_uid);

        return ['ok' => true, 'password' => $password];
    }

    /** Документ, прикреплённый к этому исследованию (чужие и не прикреплённые не отдаются). */
    public function actionDocument(string $id, int $download = 0)
    {
        $share = ShareAuth::current();
        $docs = Document::forStudies((int) $share->patient_id, [(string) $share->study_uid])[$share->study_uid] ?? [];
        $doc = null;
        foreach ($docs as $d) {
            if ($d->document_uid === $id) {
                $doc = $d;
            }
        }
        if ($doc === null || !$doc->isVisible()) {
            throw new NotFoundHttpException(Yii::t('portal', 'Страница не найдена.'));
        }
        try {
            $store = \common\components\storage\StorageRegistry::forCode($doc->storage_code);
            if (!$store->exists((string) $doc->storage_key)) {
                Yii::$app->session->setFlash('danger', Yii::t('portal', 'Файл временно недоступен. Обратитесь к пациенту.'));

                return $this->redirect(['/share/default/index', 't' => $share->tag()]);
            }
            if ((bool) Yii::$app->settings->get('storage.doc_proxy')) {
                // как в кабинете пациента: файл отдаётся по адресу портала, а не длинной ссылкой хранилища (документы небольшие — до 20 МБ)
                try {
                    $stream = $store->getStream((string) $doc->storage_key);
                    $this->record(EventApi::TYPE_SHARE_DOCUMENT, $share, (string) $doc->document_uid);

                    return Yii::$app->response->sendStreamAsFile($stream, (string) $doc->filename, ['inline' => $download === 0, 'mimeType' => (string) $doc->mime, 'fileSize' => (int) $doc->size]);
                } catch (\Throwable $e) {
                    Yii::error('Документ ' . $doc->document_uid . ' (доступ по ссылке) через портал не отдан (' . get_class($e) . '): ' . $e->getMessage() . ' — отдаём ссылкой хранилища', 'portal');
                }
            }
            $url = $store->presignDownload((string) $doc->storage_key, max(60, 3600 * (int) Yii::$app->settings->get('storage.url_ttl_hours')), $doc->filename, $download === 0);
        } catch (\Throwable $e) {
            Yii::error('Ссылка на документ (доступ по ссылке) ' . $doc->document_uid . ': ' . $e->getMessage(), 'portal');
            Yii::$app->session->setFlash('danger', Yii::t('portal', 'Не удалось получить ссылку. Попробуйте позже.'));

            return $this->redirect(['/share/default/index', 't' => $share->tag()]);
        }
        $this->record(EventApi::TYPE_SHARE_DOCUMENT, $share, (string) $doc->document_uid);

        return $this->redirect($url);
    }

    private function readyStudy(?StudyShare $share): ?\common\models\Study
    {
        $s = $share?->study();
        $gone = $s !== null && $s->expires_at !== null && (int) $s->expires_at <= time();

        return $s !== null && $s->status === 'ready' && $s->archive_key !== null && $s->archive_key !== '' && !$gone ? $s : null;
    }

    private function record(string $type, StudyShare $share, string $uid): void
    {
        PortalEvent::action($type, (int) $share->patient_id, $uid, ['ip' => (string) Yii::$app->request->getUserIP(), 'share' => $share->tag()]);
    }
}
