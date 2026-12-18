<?php

namespace backend\controllers;

use common\components\video\VideoShare;
use Medportal\Core\Models\AuditLog;
use Medportal\Netshare\Models\NetShare;
use common\models\VideoSource;
use Yii;
use yii\web\MethodNotAllowedHttpException;
use yii\web\NotFoundHttpException;
use Medportal\Core\Backend\SecuredController;

/**
 * Источники модуля «Видео процедур» (список — на странице модуля, блок _video): добавить, изменить, удалить, «Проверить доступ».
 * Доступ — manageSystem (SecuredController).
 */
class VideoSourceController extends SecuredController
{
    public function actionCreate()
    {
        return $this->form(new VideoSource(['enabled' => true, 'extensions' => 'mp4,mov,mkv,avi,ts,mts', 'min_age_minutes' => 5]));
    }

    public function actionUpdate(int $id)
    {
        return $this->form($this->find($id));
    }

    public function actionDelete(int $id)
    {
        $this->requirePost();
        $s = $this->find($id);
        $s->delete();
        AuditLog::log('video_source', (string) $s->id, AuditLog::ACTION_DELETE, ['title' => $s->title, 'path' => $s->path()]);
        Yii::$app->session->setFlash('success', 'Источник удалён: ' . $s->title . '. Сетевой диск остаётся подключённым (Система → Сетевые диски).');

        return $this->back();
    }

    /** «Проверить доступ»: подключена ли папка, читается ли, сколько записей; итог сохраняется у источника. */
    public function actionCheck(int $id)
    {
        $this->requirePost();
        $s = $this->find($id);
        $r = VideoShare::check($s);
        $s->updateAttributes(['checked_at' => time(), 'check_ok' => $r['ok'], 'check_message' => mb_substr($r['message'], 0, 512)]);
        Yii::$app->session->setFlash('video-check', ['id' => $s->id] + $r);

        return $this->back($s->id);
    }

    private function form(VideoSource $s)
    {
        $isNew = $s->isNewRecord;
        $s->groupIdsInput = $s->groupIds();
        $s->location = $s->locationNow();
        $request = Yii::$app->request;
        if ($s->load($request->post())) {
            $s->groupIdsInput = array_values(array_filter((array) ($request->post('VideoSource')['groupIdsInput'] ?? [])));
            if ($s->validate()) {
                $tx = Yii::$app->db->beginTransaction();
                try {
                    $s->save(false);
                    $s->saveGroups($s->groupIdsInput);
                    \Medportal\Core\Backend\ListsController::saveBindings((array) $request->post('lists', []), $s->listScope()); // частые названия, врачи
                    AuditLog::log('video_source', (string) $s->id, $isNew ? AuditLog::ACTION_CREATE : AuditLog::ACTION_UPDATE, ['title' => $s->title, 'path' => $s->path()]);
                    $tx->commit();
                } catch (\Throwable $e) {
                    $tx->rollBack();
                    throw $e;
                }
                Yii::$app->session->setFlash('success', 'Источник сохранён: ' . $s->title . '. Проверьте доступ кнопкой «Проверить доступ».');

                return $this->back($s->id);
            }
        }

        return $this->render('form', [
            'model' => $s,
            'groups' => \Medportal\Core\Models\AccessGroup::find()->orderBy(['title' => SORT_ASC])->all(),
            'disks' => VideoSource::disksAvailable() ? NetShare::options(false) : [],
        ]);
    }

    private function find(int $id): VideoSource
    {
        return VideoSource::findOne($id) ?? throw new NotFoundHttpException('Нет такого источника.');
    }

    private function back(?int $id = null)
    {
        return $this->redirect(['/module/view', 'id' => 'video', '#' => $id !== null ? 'video-source-' . $id : 'video-sources']);
    }

    /** Действия меняют данные — только POST; общий VerbFilter в SecuredController знает лишь 'delete'. */
    private function requirePost(): void
    {
        if (!Yii::$app->request->isPost) {
            throw new MethodNotAllowedHttpException('Только POST.');
        }
    }
}
