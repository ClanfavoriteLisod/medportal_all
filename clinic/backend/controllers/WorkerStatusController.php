<?php

namespace backend\controllers;

use common\components\worker\WorkerJobList;
use common\components\worker\WorkerJobs;
use common\components\worker\WorkerOverview;
use Yii;
use yii\web\MethodNotAllowedHttpException;
use yii\web\Response;
use Medportal\Core\Backend\SecuredController;

/**
 * Воркеры и очереди для системного оператора: жив ли каждый воркер, когда был последний проход, что у него в очереди и что сломалось.
 * Просмотр и ручные действия над заданиями (отменить, повторить, убрать из очереди — WorkerJobs; только POST). Страница сама обновляется: action data отдаёт готовую разметку таблиц (JSON), скрипт страницы подменяет ею содержимое. Доступ — право manageSystem (общие правила в SecuredController).
 */
class WorkerStatusController extends SecuredController
{
    public function actionIndex()
    {
        return $this->render('index', $this->board());
    }

    /** Свежая разметка таблиц воркеров и заданий для автообновления страницы. */
    public function actionData()
    {
        $b = $this->board();
        Yii::$app->response->format = Response::FORMAT_JSON;
        Yii::$app->response->headers->set('Cache-Control', 'no-store');

        return ['html' => $this->renderPartial('_board', $b), 'at' => date('H:i:s', $b['now']), 'now' => $b['now']];
    }

    /**
     * «Убрать из списка» устаревший воркер (POST name): удаляет его запись о состоянии. Только для воркеров, которых в этой версии нет;
     * служба ещё включена — при следующей попытке запуска запись появится снова.
     */
    public function actionForget()
    {
        if (!Yii::$app->request->isPost) {
            throw new MethodNotAllowedHttpException('Только POST.');
        }
        $name = (string) Yii::$app->request->post('name');
        if ($name !== '' && !isset(WorkerOverview::catalog()[$name]) && !isset(\Medportal\Core\Worker\WorkerRegistry::all()[$name])) {
            Yii::$app->db->createCommand()->delete('{{%worker_state}}', ['name' => $name])->execute();
            Yii::$app->session->setFlash('success', 'Устаревший воркер «' . $name . '» убран из списка. Если его служба ещё включена, он появится снова — отключите службу.');
        }

        return $this->redirect(['index']);
    }

    /** История заданий одного воркера (постранично, с фильтром) — разметка для окна «История» (GET worker, page, filter). */
    public function actionHistory(string $worker = '', int $page = 1, string $filter = 'all')
    {
        if (!isset(WorkerOverview::catalog()[$worker]) || !WorkerJobList::supports($worker)) {
            throw new \yii\web\NotFoundHttpException('У этого воркера нет истории заданий.');
        }
        $perPage = 20;
        $filter = isset(WorkerJobList::FILTERS[$filter]) ? $filter : 'all';
        $now = time();
        $total = WorkerJobList::page($worker, 1, 0, $filter, $now)['total'];
        $page = max(1, min($page, max(1, (int) ceil($total / $perPage))));
        $r = WorkerJobList::page($worker, $perPage, ($page - 1) * $perPage, $filter, $now);
        Yii::$app->response->headers->set('Cache-Control', 'no-store');

        return $this->renderPartial('_history', ['items' => $r['items'], 'worker' => $worker, 'filter' => $filter, 'page' => $page, 'perPage' => $perPage, 'total' => $r['total'], 'now' => $now]);
    }

    /**
     * Действие оператора над заданием воркера (POST worker, id, op). Ответ — JSON {ok, message}. VerbFilter в SecuredController знает лишь
     * 'delete', поэтому метод проверяем здесь; CSRF проверяет Yii.
     */
    public function actionJob()
    {
        if (!Yii::$app->request->isPost) {
            throw new MethodNotAllowedHttpException('Только POST.');
        }
        Yii::$app->response->format = Response::FORMAT_JSON;
        $r = Yii::$app->request;
        $worker = (string) $r->post('worker');
        $id = (int) $r->post('id');
        $op = (string) $r->post('op');
        try {
            $message = WorkerJobs::apply($worker, $id, $op);
            \Medportal\Core\Models\AuditLog::log('worker_job', $id, \Medportal\Core\Models\AuditLog::ACTION_RUN, ['worker_job' => [$worker, $op]]);

            return ['ok' => true, 'message' => $message];
        } catch (\RuntimeException $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        }
    }

    private function board(): array
    {
        $now = time();

        return [
            'board' => \common\components\worker\WorkerBoard::build(WorkerOverview::catalog(), WorkerOverview::states(), $now),
            'queues' => WorkerOverview::queues($now),
            'maintenance' => \Medportal\Core\Ops\Maintenance::state(),
            'maintenanceOff' => \common\components\worker\WorkerBoard::maintenanceOffCommand(),
            'now' => $now,
        ];
    }
}
