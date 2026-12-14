<?php

namespace frontend\controllers;

use common\components\action\ActionException;
use common\components\video\VideoActions;
use common\components\video\VideoFiles;
use common\components\video\VideoShare;
use common\models\VideoRecord;
use common\models\VideoSource;
use Yii;
use yii\data\ActiveDataProvider;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * Видео процедур в кабинете и рабочих местах (spec/MODULES.md, 7.3): раздел «Записи», окно «Додати відео» (список файлов источника,
 * предпросмотр с файлового сервера, привязка к пациенту), удаление. Права — AppModule::actions() модуля video; POST — в SecuredController.
 */
class VideoController extends PatientBaseController
{
    /** Раздел «Записи»: записи источников групп сотрудника (с правом video.view_all — все). */
    public function actionIndex(string $status = '')
    {
        $uid = (int) Yii::$app->user->id;
        $q = VideoRecord::alive()->with(['patient.cards', 'doctor', 'source'])->orderBy(['id' => SORT_DESC]);
        $own = !Yii::$app->user->can('video.view_all');
        if ($own) {
            $q->andWhere(['source_id' => VideoSource::idsForUser($uid) ?: [0]]);
        }
        if ($status === 'work') {
            $q->andWhere(['status' => VideoRecord::ACTIVE]);
        } elseif ($status !== '' && isset(VideoRecord::statusLabels()[$status])) {
            $q->andWhere(['status' => $status]);
        }

        return $this->render('index', [
            'provider' => new ActiveDataProvider(['query' => $q, 'pagination' => ['pageSize' => 50]]),
            'status' => $status,
            'own' => $own,
        ]);
    }

    /** Файлы источника для окна «Додати відео» (JSON): новые сверху, фильтр по дате и поиск; отметки «пишется», «уже привязан», «другая фамилия». */
    public function actionBrowse(int $patientId, int $source, string $from = '', string $to = '', string $q = '')
    {
        Yii::$app->response->format = Response::FORMAT_JSON;
        $patient = $this->findPatient($patientId);
        $s = $this->findSource($source);
        if (!is_dir($s->path())) {
            return ['ok' => false, 'error' => Yii::t('medadmin', 'Папка источника недоступна на сервере: сообщите IT.')];
        }
        $fromTs = $from !== '' ? strtotime($from . ' 00:00:00') : false;
        $toTs = $to !== '' ? strtotime($to . ' 23:59:59') : false;
        $scan = VideoShare::scan($s, PHP_INT_MAX, $fromTs === false ? null : $fromTs, $toTs === false ? null : $toTs, (bool) Yii::$app->request->get('fresh'));
        $needle = mb_strtolower(trim($q));
        $files = array_values(array_filter($scan['files'], static function ($f) use ($fromTs, $toTs, $needle) {
            $t = $f['recorded_at'] ?? $f['mtime'];

            return ($fromTs === false || $t >= $fromTs) && ($toTs === false || $t <= $toTs) && ($needle === '' || str_contains(mb_strtolower($f['path']), $needle));
        }));
        $total = count($files);
        $files = array_slice($files, 0, 300);
        $linked = [];
        if ($files !== []) {
            foreach (VideoRecord::alive()->select(['source_path', 'patient_id', 'created_at'])->andWhere(['source_id' => $s->id, 'source_path' => array_column($files, 'path')])->with('patient.cards')->all() as $r) {
                $linked[$r->source_path] = ((int) $r->patient_id === (int) $patient->id ? Yii::t('medadmin', 'этому пациенту') : \common\components\video\VideoView::patientName($r->patient)) . ', ' . date('d.m.Y', (int) $r->created_at);
            }
        }
        $names = \common\components\video\VideoView::patientNames($patient);
        $fmt = Yii::$app->formatter;

        return ['ok' => true, 'total' => $total, 'partial' => $scan['partial'], 'files' => array_map(static fn ($f) => [
            'path' => $f['path'],
            'size' => $fmt->asShortSize($f['size'], 1),
            'time' => date('d.m.Y H:i', $f['recorded_at'] ?? $f['mtime']),
            'value' => date('Y-m-d\TH:i', $f['recorded_at'] ?? $f['mtime']),
            'from_name' => $f['recorded_at'] !== null,
            'writing' => $f['writing'],
            'linked' => $linked[$f['path']] ?? null,
            'name_ok' => VideoFiles::nameMatch($f['path'], $names),
        ], $files)];
    }

    /** Предпросмотр прямо с файлового сервера (поддерживает перемотку — Range). */
    public function actionPreview(int $source, string $path)
    {
        $s = $this->findSource($source);
        $full = VideoFiles::resolve($s, $path);
        if ($full === null) {
            throw new NotFoundHttpException(Yii::t('medadmin', 'Файл не найден в источнике: выберите заново.'));
        }
        $mime = ['mp4' => 'video/mp4', 'mov' => 'video/quicktime', 'mkv' => 'video/x-matroska', 'webm' => 'video/webm', 'avi' => 'video/x-msvideo', 'ts' => 'video/mp2t', 'mts' => 'video/mp2t'][strtolower(pathinfo($full, PATHINFO_EXTENSION))] ?? 'application/octet-stream';
        session_write_close(); // предпросмотр долгий: не держим сессию сотрудника

        return Yii::$app->response->sendFile($full, basename($full), ['mimeType' => $mime, 'inline' => true]);
    }

    /** Привязать файл к пациенту (POST, JSON): создаёт запись «в очереди»; если файл уже привязан — просит подтверждение. */
    public function actionAdd(int $patientId)
    {
        Yii::$app->response->format = Response::FORMAT_JSON;
        $patient = $this->findPatient($patientId);
        $req = Yii::$app->request;
        $at = trim((string) $req->post('recorded_at'));
        $ts = $at !== '' ? strtotime($at) : false;
        try {
            $r = VideoActions::add($patient, [
                'source_id' => (int) $req->post('source'),
                'path' => (string) $req->post('path'),
                'title' => (string) $req->post('title'),
                'recorded_at' => $ts !== false ? $ts : null,
                'doctor_id' => (int) $req->post('doctor'),
                'comment' => (string) $req->post('comment'),
                'mute' => (bool) $req->post('mute'),
                'documents' => (array) $req->post('documents', []),
                'confirm' => $req->post('confirm') === '1',
            ], (int) Yii::$app->user->id);
        } catch (ActionException $e) {
            Yii::$app->response->statusCode = $e->status;

            return ['ok' => false, 'error' => $e->getMessage()];
        }
        if ($r['confirm'] !== null) {
            return ['ok' => false, 'confirm' => $r['confirm']];
        }
        Yii::$app->session->setFlash('success', Yii::t('medadmin', 'Видео «{title}» привязано: файл скопируется на сервер клиники и будет подготовлен.', ['title' => $r['record']->title]));

        return ['ok' => true, 'id' => $r['record']->id];
    }

    public function actionDelete(int $id)
    {
        $r = $this->findRecord($id);

        return $this->doAction($r, static fn () => VideoActions::delete($r, (int) Yii::$app->user->id));
    }

    public function actionPublish(int $id)
    {
        $r = $this->findRecord($id);

        return $this->doAction($r, fn () => VideoActions::publish($r, (int) Yii::$app->user->id));
    }

    public function actionHide(int $id)
    {
        $r = $this->findRecord($id);

        return $this->doAction($r, static fn () => VideoActions::hide($r));
    }

    /** Прикрепить документы пациента к видео (POST docs[]). */
    public function actionDocAttach(int $id)
    {
        $r = $this->findRecord($id);

        return $this->doAction($r, static fn () => VideoActions::attachDocuments($r, (array) Yii::$app->request->post('docs', []), (int) Yii::$app->user->id));
    }

    /** Прикрепить документ к видео из строки документа (POST video, doc) — кнопка «К видео» во вкладке «Документы». */
    public function actionDocTo()
    {
        $r = $this->findRecord((int) Yii::$app->request->post('video'));

        return $this->doAction($r, static fn () => VideoActions::attachDocuments($r, [(int) Yii::$app->request->post('doc')], (int) Yii::$app->user->id));
    }

    /** Открепить документ от видео (POST doc). */
    public function actionDocDetach(int $id)
    {
        $r = $this->findRecord($id);

        return $this->doAction($r, static fn () => VideoActions::detachDocument($r, (int) Yii::$app->request->post('doc')));
    }

    /** Изменить название, дату записи, врача и комментарий (POST). */
    public function actionUpdate(int $id)
    {
        $r = $this->findRecord($id);
        $req = Yii::$app->request;
        $at = trim((string) $req->post('recorded_at'));
        $ts = $at !== '' ? strtotime($at) : false;

        return $this->doAction($r, static fn () => VideoActions::update($r, [
            'title' => (string) $req->post('title'),
            'recorded_at' => $ts !== false ? $ts : null,
            'doctor_id' => (int) $req->post('doctor'),
            'comment' => (string) $req->post('comment'),
        ], (int) Yii::$app->user->id));
    }

    public function actionCancel(int $id)
    {
        $r = $this->findRecord($id);

        return $this->doAction($r, static fn () => VideoActions::cancel($r, (int) Yii::$app->user->id));
    }

    public function actionRetry(int $id)
    {
        $r = $this->findRecord($id);

        return $this->doAction($r, static fn () => VideoActions::retry($r));
    }

    /** Посмотреть готовое видео (ссылка из хранилища на 1 час; плеер выключен настройкой video.staff_player — скачать); poster=1 — обложка. */
    public function actionWatch(int $id, int $poster = 0)
    {
        $url = \common\components\video\VideoView::watchUrl($this->findRecord($id), $poster === 1);
        if ($url === null) {
            throw new NotFoundHttpException(Yii::t('medadmin', 'Видео ещё не готово.'));
        }

        return $this->redirect($url);
    }

    private function findRecord(int $id): VideoRecord
    {
        return VideoRecord::findOne($id) ?? throw new NotFoundHttpException(Yii::t('medadmin', 'Запись не найдена.'));
    }

    private function doAction(VideoRecord $r, callable $fn)
    {
        try {
            Yii::$app->session->setFlash('success', $fn());
        } catch (ActionException $e) {
            Yii::$app->session->setFlash('danger', $e->getMessage());
        }

        return $this->redirect(Yii::$app->request->referrer ?: ['patient/view', 'id' => $r->patient_id, '#' => 'videos']);
    }

    /** Источник, доступный сотруднику (его группы или право «все записи»). */
    private function findSource(int $id): VideoSource
    {
        foreach (VideoSource::forUser((int) Yii::$app->user->id) as $s) {
            if ((int) $s->id === $id) {
                return $s;
            }
        }
        throw new NotFoundHttpException(Yii::t('medadmin', 'Источник видео вам недоступен.'));
    }
}
