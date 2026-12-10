<?php

namespace backend\controllers;

use common\components\BuildInfo;
use common\components\ops\JobRunner;
use common\components\security\PasswordConfirm;
use common\components\security\SystemSecret;
use common\components\update\UpdateJob;
use common\components\update\UpdateSource;
use common\models\AuditLog;
use common\models\SystemJob;
use Yii;

/**
 * «Система → Обновление» (spec/BACKUP-UPDATE.md, 3.2): текущая версия, версии из релизов поставщика (что нового, новые миграции),
 * «Проверить», «Установить» (с паролем; можно «не раньше ЧЧ:ММ»), «Откатить» на прежнюю, история установок. Ключ на чтение — здесь же.
 */
class UpdateController extends SecuredController
{
    public function actionIndex()
    {
        $releases = [];
        $error = null;
        if (UpdateSource::configured()) {
            try {
                $releases = Yii::$app->cache->getOrSet('update-releases', static function () {
                    $out = [];
                    foreach (array_slice(UpdateSource::releases(30), 0, 12) as $r) {
                        if (!empty($r['draft'])) {
                            continue;
                        }
                        $b = null;
                        try {
                            $b = UpdateSource::buildJson($r);
                        } catch (\Throwable $e) {
                        }
                        $out[] = ['tag' => (string) $r['tag_name'], 'prerelease' => !empty($r['prerelease']), 'published' => (string) ($r['published_at'] ?? ''), 'build' => $b];
                    }

                    return $out;
                }, 120);
            } catch (\Throwable $e) {
                $error = $e->getMessage();
            }
        }
        $history = SystemJob::find()->where(['type' => 'update'])->orderBy(['id' => SORT_DESC])->limit(30)->all();

        return $this->render('index', [
            'current' => BuildInfo::get(), 'releases' => $releases, 'error' => $error, 'history' => $history, 'applied' => UpdateJob::applied(),
            'hasToken' => SystemSecret::has('update.token'), 'alive' => JobRunner::runnerAlive(),
        ]);
    }

    public function actionToken()
    {
        SystemSecret::set('update.token', trim((string) Yii::$app->request->post('token', '')) ?: null);
        Yii::$app->cache->delete('update-releases');
        Yii::$app->session->setFlash('success', 'Ключ поставщика сохранён.');

        return $this->redirect(['index']);
    }

    public function actionRefresh()
    {
        Yii::$app->cache->delete('update-releases');

        return $this->redirect(['index']);
    }

    /** Проверить, установить или откатить: заявка исполнителю. Установка и откат — с паролем. */
    public function actionRun()
    {
        $req = Yii::$app->request;
        $mode = (string) $req->post('mode', 'check');
        $params = ['mode' => $mode, 'tag' => (string) $req->post('tag', ''), 'commit' => (string) $req->post('commit', '')];
        if ($mode !== 'check' && !PasswordConfirm::check(Yii::$app->user->identity, (string) $req->post('password', ''))) {
            AuditLog::log('system_job', 0, AuditLog::ACTION_RUN, ['update' => [null, 'отказ: неверный пароль (' . $mode . ' ' . ($params['tag'] ?: $params['commit']) . ')']]);
            Yii::$app->session->setFlash('danger', 'Неверный пароль — заявка не поставлена.');

            return $this->redirect(['index']);
        }
        $after = null;
        $at = trim((string) $req->post('at', ''));
        if ($at !== '' && preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/', $at, $m) === 1) {
            $after = mktime((int) $m[1], (int) $m[2], 0);
            if ($after <= time()) {
                $after += 86400;
            }
        }
        try {
            $j = JobRunner::create('update', $params, (int) Yii::$app->user->id, $mode === 'check' ? null : $after);
        } catch (\InvalidArgumentException $e) {
            Yii::$app->session->setFlash('danger', $e->getMessage());

            return $this->redirect(['index']);
        }
        if ($mode !== 'check') {
            AuditLog::log('system_job', $j->id, AuditLog::ACTION_RUN, ['update' => [null, $mode . ' ' . ($params['tag'] ?: $params['commit']) . ($after ? ' не раньше ' . date('d.m H:i', $after) : '')]]);
        }

        return $this->redirect($after ? ['index'] : ['ops/view', 'id' => $j->id]);
    }
}
