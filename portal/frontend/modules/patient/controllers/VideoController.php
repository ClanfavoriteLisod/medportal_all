<?php

namespace frontend\modules\patient\controllers;

use common\components\portal\PatientAuth;
use common\components\storage\StorageRegistry;
use Medportal\PortalLink\Sync\EventApi;
use common\models\Document;
use Medportal\PortalLink\Models\PortalEvent;
use common\models\Video;
use Yii;
use yii\web\NotFoundHttpException;

/**
 * Видео процедур пациента (spec/MODULES.md, 7.5): список с плеером, «Скачать», документы под видео. Чужое, скрытое и просроченное видео
 * недоступно — проверка владельца на каждый запрос, ответ всегда 404. Плеер и обложка берут файл прямо из хранилища по подписанной ссылке
 * (перемотка — запросами Range к хранилищу; файл не грузится до «Play»). Настройка video.portal_player выключена — плеера нет, только обложка и «Завантажити».
 */
class VideoController extends SecuredController
{
    public function actionIndex()
    {
        $patient = PatientAuth::current();
        PortalEvent::pageView((int) $patient->id, 'videos');
        $videos = Video::visibleFor((int) $patient->id);
        $ttl = max(3600, 3600 * (int) Yii::$app->settings->get('storage.url_ttl_hours'));
        $player = (bool) (Yii::$app->settings->get('video.portal_player') ?? true); // выключено — только обложка и «Завантажити»
        $urls = $docs = [];
        foreach ($videos as $v) {
            try {
                $store = StorageRegistry::forCode($v->storage_code);
                $urls[$v->video_uid] = [
                    'src' => $player ? $store->presignDownload((string) $v->storage_key, $ttl, null, true) : null,
                    'poster' => $v->poster_key ? $store->presignDownload((string) $v->poster_key, $ttl, null, true) : null,
                ];
            } catch (\Throwable $e) {
                Yii::error('Ссылка на видео ' . $v->video_uid . ': ' . $e->getMessage(), 'portal');
                $urls[$v->video_uid] = null; // карточка покажет «временно недоступно»
            }
        }
        $uids = array_map(static fn (Video $v) => $v->video_uid, $videos);
        $rows = $uids === [] ? [] : (new \yii\db\Query())->from('{{%video_document}}')->where(['video_uid' => $uids])->all();
        if ($rows !== []) {
            $visible = [];
            foreach (Document::find()->where(['document_uid' => array_unique(array_column($rows, 'document_uid')), 'patient_id' => $patient->id])->all() as $d) {
                if ($d->isVisible()) { // документ виден по своей публикации, а не по видео
                    $visible[$d->document_uid] = $d;
                }
            }
            foreach ($rows as $r) {
                if (isset($visible[$r['document_uid']])) {
                    $docs[$r['video_uid']][] = $visible[$r['document_uid']];
                }
            }
        }

        return $this->render('index', ['videos' => $videos, 'urls' => $urls, 'docs' => $docs, 'player' => $player]);
    }

    /** Скачать видео: ссылка хранилища с именем файла «дата название.mp4». */
    public function actionDownload(string $id)
    {
        $v = $this->find($id);
        try {
            $url = StorageRegistry::forCode($v->storage_code)->presignDownload((string) $v->storage_key, 3600, $v->fileName(), false);
        } catch (\Throwable $e) {
            Yii::error('Скачивание видео ' . $v->video_uid . ': ' . $e->getMessage(), 'portal');
            Yii::$app->session->setFlash('danger', Yii::t('portal', 'Не удалось получить ссылку. Попробуйте позже.'));

            return $this->redirect(['/patient/video/index']);
        }
        PortalEvent::action(EventApi::TYPE_VIDEO_OPEN, (int) $v->patient_id, (string) $v->video_uid, ['mode' => 'download']);

        return $this->redirect($url);
    }

    /** Пациент начал смотреть (плеер сообщает один раз за открытие страницы) — для журнала активности в клинике. */
    public function actionPlayed(string $id)
    {
        $v = $this->find($id);
        PortalEvent::action(EventApi::TYPE_VIDEO_OPEN, (int) $v->patient_id, (string) $v->video_uid, ['mode' => 'play']);

        return $this->asJson(['ok' => true]);
    }

    private function find(string $id): Video
    {
        $patient = PatientAuth::current();
        $v = preg_match('/^[0-9a-f]{32}$/', $id) === 1 ? Video::findOne(['video_uid' => $id, 'patient_id' => $patient->id]) : null;
        if ($v === null || !$v->isVisible()) {
            throw new NotFoundHttpException(Yii::t('portal', 'Страница не найдена.'));
        }

        return $v;
    }
}
