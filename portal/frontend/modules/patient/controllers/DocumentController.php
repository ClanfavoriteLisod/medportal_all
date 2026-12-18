<?php

namespace frontend\modules\patient\controllers;

use common\components\portal\PatientAuth;
use Medportal\PortalLink\Sync\EventApi;
use common\models\Document;
use Medportal\PortalLink\Models\PortalEvent;
use Yii;
use yii\web\NotFoundHttpException;

/**
 * Документы пациента (ТЗ П-3, П-14): список и просмотр/скачивание. Чужой, скрытый, удалённый и просроченный документ недоступен: проверка владельца
 * на каждый запрос (Б-4), для всех этих случаев — один и тот же ответ 404. Ссылка на файл создаётся в момент нажатия и ведёт прямо в хранилище.
 */
class DocumentController extends SecuredController
{
    public function actionIndex()
    {
        $patient = PatientAuth::current();
        \Medportal\PortalLink\Models\PortalEvent::pageView((int) $patient->id, 'documents');
        $docs = Document::visibleFor((int) $patient->id);
        $uids = array_map(static fn ($d) => $d->document_uid, $docs);
        $rows = $uids === [] ? [] : (new \yii\db\Query())->from('{{%document_study}}')->where(['document_uid' => $uids])->all();
        $studies = $rows === [] ? [] : \common\models\Study::find()->select(['study_uid', 'study_date', 'modality', 'description'])
            ->where(['study_uid' => array_unique(array_column($rows, 'study_uid')), 'patient_id' => $patient->id, 'status' => ['preparing', 'ready', 'expired']])
            ->indexBy('study_uid')->asArray()->all();
        $links = [];
        foreach ($rows as $r) {
            if (isset($studies[$r['study_uid']])) { // связь показывается только с теми исследованиями, которые пациент видит сам
                $links[$r['document_uid']][] = $studies[$r['study_uid']];
            }
        }

        return $this->render('index', ['docs' => $docs, 'links' => $links]);
    }

    /** Открыть в браузере (PDF, изображение) или скачать (?download=1). */
    public function actionFile(string $id)
    {
        $patient = PatientAuth::current();
        $doc = Document::findOne(['document_uid' => $id, 'patient_id' => $patient->id]);
        if ($doc === null || !$doc->isVisible()) {
            throw new NotFoundHttpException(Yii::t('portal', 'Страница не найдена.'));
        }
        $download = (bool) Yii::$app->request->get('download');
        try {
            $store = \common\components\storage\StorageRegistry::forCode($doc->storage_code);
            if (!$store->exists((string) $doc->storage_key)) {
                Yii::$app->session->setFlash('danger', Yii::t('portal', 'Файл временно недоступен. Обратитесь к своему администратору.'));

                return $this->redirect(['/patient/document/index']);
            }
            $ttl = max(60, 3600 * (int) Yii::$app->settings->get('storage.url_ttl_hours'));
            if ((bool) Yii::$app->settings->get('storage.doc_proxy')) {
                // отдаём файл по адресу портала: в строке браузера остаётся наш адрес, а не длинная ссылка хранилища (документы небольшие — до 20 МБ)
                try {
                    $stream = $store->getStream((string) $doc->storage_key);

                    PortalEvent::action(EventApi::TYPE_DOCUMENT_OPEN, (int) $doc->patient_id, (string) $doc->document_uid, ['mode' => $download ? 'download' : 'view']);

                    return Yii::$app->response->sendStreamAsFile($stream, (string) $doc->filename, ['inline' => !$download, 'mimeType' => (string) $doc->mime, 'fileSize' => (int) $doc->size]);
                } catch (\Throwable $e) {
                    // не вышло прочитать файл (чаще всего у ключа портала нет s3:GetObject / kms:Decrypt): не оставляем пациента без документа — отдаём прямой ссылкой
                    Yii::error('Документ ' . $doc->document_uid . ' через портал не отдан (' . get_class($e) . '): ' . $e->getMessage() . ' — отдаём ссылкой хранилища', 'portal');
                }
            }
            $url = $store->presignDownload((string) $doc->storage_key, $ttl, $doc->filename, !$download);
        } catch (\Throwable $e) {
            Yii::error('Ссылка на документ ' . $doc->document_uid . ': ' . $e->getMessage(), 'portal');
            Yii::$app->session->setFlash('danger', Yii::t('portal', 'Не удалось получить ссылку. Попробуйте позже.'));

            return $this->redirect(['/patient/document/index']);
        }

        PortalEvent::action(EventApi::TYPE_DOCUMENT_OPEN, (int) $doc->patient_id, (string) $doc->document_uid, ['mode' => $download ? 'download' : 'view']);

        return $this->redirect($url);
    }
}
