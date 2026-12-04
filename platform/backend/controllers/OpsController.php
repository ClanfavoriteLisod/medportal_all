<?php

namespace backend\controllers;

use common\components\ops\JobRunner;
use common\components\ops\Maintenance;
use common\models\SystemJob;
use Yii;
use yii\web\NotFoundHttpException;

/**
 * «Система → Задания» (spec/BACKUP-UPDATE.md, 1.1): очередь системных заявок (резервные копии, восстановление, обновление), их ход и журнал,
 * состояние исполнителя. Отсюда — только поставить, отменить в очереди и смотреть; выполняет исполнитель.
 */
class OpsController extends SecuredController
{
    public function actionIndex()
    {
        $jobs = SystemJob::find()->orderBy(['id' => SORT_DESC])->limit(100)->all();

        return $this->render('index', ['jobs' => $jobs, 'runner' => JobRunner::runnerState(), 'alive' => JobRunner::runnerAlive(), 'maintenance' => Maintenance::state(), 'name' => self::projectName()]);
    }

    public function actionView(int $id)
    {
        return $this->render('view', ['job' => $this->find($id)]);
    }

    /** Ход заявки для страницы (обновляется сама). */
    public function actionPoll(int $id)
    {
        $j = $this->find($id);

        return $this->asJson([
            'status' => $j->status, 'label' => SystemJob::statusLabels()[$j->status] ?? $j->status, 'tone' => $j->statusTone(),
            'step' => (string) $j->step, 'log' => (string) $j->log, 'finished' => $j->isFinished(), 'alive' => JobRunner::runnerAlive(),
        ]);
    }

    public function actionSelftest()
    {
        $j = JobRunner::create('selftest', ['seconds' => 5], (int) Yii::$app->user->id);

        return $this->redirect(['view', 'id' => $j->id]);
    }

    public function actionCancel(int $id)
    {
        $j = $this->find($id);
        $ok = JobRunner::cancel($j, (int) Yii::$app->user->id);
        Yii::$app->session->setFlash($ok ? 'success' : 'danger', $ok ? 'Заявка отменена.' : 'Отменить можно только заявку в очереди.');

        return $this->redirect(['index']);
    }

    /** Имя проекта на сервере (/var/www/<имя>/public) — для подсказок про службу исполнителя. */
    public static function projectName(): string
    {
        return basename(dirname(dirname(Yii::getAlias('@common'))));
    }

    private function find(int $id): SystemJob
    {
        return SystemJob::findOne($id) ?? throw new NotFoundHttpException('Заявка не найдена.');
    }
}
