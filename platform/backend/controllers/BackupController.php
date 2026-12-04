<?php

namespace backend\controllers;

use common\components\backup\BackupStore;
use common\components\backup\BackupVerify;
use common\components\ops\JobRunner;
use common\components\security\PasswordConfirm;
use common\models\AuditLog;
use common\models\BackupCopy;
use common\models\SystemJob;
use Yii;
use yii\web\NotFoundHttpException;

/**
 * «Система → Резервные копии» (spec/BACKUP-UPDATE.md, 2.4): список копий, «Создать копию», «Проверить», «Скачать» (с паролем), «Удалить».
 * Создание и проверка — заявками исполнителю («Система → Задания»); скачивание и удаление — здесь же, с записью в журнал аудита.
 */
class BackupController extends SecuredController
{
    public function actionIndex()
    {
        $copies = BackupCopy::find()->where(['deleted_at' => null])->orderBy(['created_at' => SORT_DESC, 'id' => SORT_DESC])->limit(300)->all();
        $active = SystemJob::find()->where(['type' => ['backup', 'verify'], 'status' => [SystemJob::QUEUED, SystemJob::RUNNING]])->orderBy(['id' => SORT_ASC])->all();
        try {
            $dir = BackupStore::dir(false);
            $dirError = null;
        } catch (\Throwable $e) {
            $dir = null;
            $dirError = $e->getMessage();
        }

        return $this->render('index', ['copies' => $copies, 'active' => $active, 'dir' => $dir, 'dirError' => $dirError, 'alive' => JobRunner::runnerAlive(), 'free' => $dir !== null ? @disk_free_space($dir) : null]);
    }

    public function actionCopyCreate()
    {
        try {
            $j = JobRunner::create('backup', ['kind' => 'manual', 'label' => (string) Yii::$app->request->post('label', '')], (int) Yii::$app->user->id);
        } catch (\InvalidArgumentException $e) {
            Yii::$app->session->setFlash('danger', $e->getMessage());

            return $this->redirect(['index']);
        }
        Yii::$app->session->setFlash('success', 'Заявка #' . $j->id . ' на резервную копию поставлена. Ход — в «Задания».');

        return $this->redirect(['index']);
    }

    public function actionCopyVerify(int $id)
    {
        $c = $this->find($id);
        $j = JobRunner::create('verify', ['copy' => $c->id, 'restore' => (bool) Yii::$app->request->post('restore')], (int) Yii::$app->user->id);
        Yii::$app->session->setFlash('success', 'Заявка #' . $j->id . ' на проверку копии поставлена.');

        return $this->redirect(['index']);
    }

    /** Скачать копию: повторный ввод пароля; в журнал аудита. В копии — вся база и ключ шифрования секретов. */
    public function actionCopyDownload(int $id)
    {
        $c = $this->find($id);
        $user = Yii::$app->user->identity;
        if (!PasswordConfirm::check($user, (string) Yii::$app->request->post('password', ''))) {
            AuditLog::log('backup_copy', $c->id, AuditLog::ACTION_RUN, ['download' => [null, 'отказ: неверный пароль']]);
            Yii::$app->session->setFlash('danger', 'Неверный пароль: копия не выдана.');

            return $this->redirect(['index']);
        }
        if (!$c->localExists()) {
            Yii::$app->session->setFlash('danger', 'Файла копии нет на сервере.');

            return $this->redirect(['index']);
        }
        AuditLog::log('backup_copy', $c->id, AuditLog::ACTION_RUN, ['download' => [null, $c->name]]);

        return Yii::$app->response->sendFile((string) $c->local_path, $c->name, ['mimeType' => 'application/x-tar']);
    }

    /** Экран восстановления (GET) и запуск (POST: имя проекта + пароль). */
    public function actionRestore(int $id)
    {
        $c = $this->find($id);
        $req = Yii::$app->request;
        if ($req->isPost) {
            if (trim((string) $req->post('project')) !== BackupStore::projectName() || !PasswordConfirm::check(Yii::$app->user->identity, (string) $req->post('password', ''))) {
                AuditLog::log('backup_copy', $c->id, AuditLog::ACTION_RUN, ['restore' => [null, 'отказ: имя проекта или пароль неверны']]);
                Yii::$app->session->setFlash('danger', 'Имя проекта или пароль неверны — восстановление не запущено.');

                return $this->redirect(['restore', 'id' => $c->id]);
            }
            try {
                $j = JobRunner::create('restore', ['copy' => $c->id, 'config' => (bool) $req->post('config')], (int) Yii::$app->user->id);
            } catch (\InvalidArgumentException $e) {
                Yii::$app->session->setFlash('danger', $e->getMessage());

                return $this->redirect(['index']);
            }
            AuditLog::log('backup_copy', $c->id, AuditLog::ACTION_RUN, ['restore' => [null, $c->name . ' (заявка #' . $j->id . ')']]);

            return $this->redirect(['ops/view', 'id' => $j->id]);
        }
        try {
            $manifest = \common\components\backup\DbLoader::manifest($c);
        } catch (\Throwable $e) {
            $manifest = ['error' => $e->getMessage()];
        }

        return $this->render('restore', ['copy' => $c, 'manifest' => $manifest, 'project' => BackupStore::projectName(), 'current' => \common\components\BuildInfo::get(), 'alive' => JobRunner::runnerAlive()]);
    }

    public function actionCopyDelete(int $id)
    {
        $c = $this->find($id);
        BackupVerify::delete($c);
        AuditLog::log('backup_copy', $c->id, AuditLog::ACTION_DELETE, ['name' => [$c->name, null]]);
        Yii::$app->session->setFlash('success', 'Копия ' . $c->name . ' удалена.');

        return $this->redirect(['index']);
    }

    private function find(int $id): BackupCopy
    {
        return BackupCopy::findOne(['id' => $id, 'deleted_at' => null]) ?? throw new NotFoundHttpException('Копия не найдена.');
    }
}
