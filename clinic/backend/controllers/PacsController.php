<?php

namespace backend\controllers;

use Medportal\Pacs\Models\PacsReceiver;
use Medportal\Pacs\Models\PacsServer;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;
use Yii;
use yii\web\MethodNotAllowedHttpException;
use yii\web\NotFoundHttpException;
use Medportal\Core\Backend\SecuredController;

/**
 * Серверы PACS (dcm4chee 2.x): их может быть несколько (на время переезда и дальше). У каждого — строка подключения, пользователь только на чтение,
 * пароль (хранится зашифрованным и в форме не показывается), порядок, предел одновременных скачиваний и свой список приёмников DICOM.
 * Поиск исследований идёт по всем включённым серверам. Каталоги скачивания и архивов — общие, в «Настройках системы» (pacs.spool_dir, pacs.archive_dir).
 * Доступ — право manageSystem (общие правила в SecuredController).
 */
class PacsController extends SecuredController
{
    /** Список серверов PACS. */
    public function actionIndex()
    {
        $servers = PacsServer::allOrdered();
        $recv = [];
        foreach (PacsReceiver::allOrdered() as $r) {
            $recv[(int) $r->server_id]['all'] = ($recv[(int) $r->server_id]['all'] ?? 0) + 1;
            $recv[(int) $r->server_id]['active'] = ($recv[(int) $r->server_id]['active'] ?? 0) + ($r->active ? 1 : 0);
        }

        return $this->render('index', ['servers' => $servers, 'receivers' => $recv]);
    }

    /** Новый сервер PACS. */
    public function actionCreate()
    {
        $max = (int) PacsServer::find()->max('priority');

        return $this->edit(new PacsServer(['active' => 1, 'name' => 'PACS', 'priority' => $max + 1, 'download_threads' => 3, 'dicom_port' => 11112, 'dicom_aet' => 'DCM4CHEE']));
    }

    /** Карточка сервера: подключение, DICOM, приёмники, WADO, DICOMweb. */
    public function actionUpdate(int $id)
    {
        return $this->edit($this->find($id));
    }

    /** Показ и сохранение сервера вместе с его приёмниками; весь список приёмников проверяется до сохранения, пароли шифруются и в форме не показываются. */
    private function edit(PacsServer $model)
    {
        $receivers = array_map(static fn (PacsReceiver $r) => ['aet' => $r->aet, 'port' => $r->port, 'active' => $r->active, 'busy' => $r->busy_job_id !== null], $model->isNewRecord ? [] : PacsReceiver::allOrdered((int) $model->id));
        $request = Yii::$app->request;
        if ($request->isPost && $model->load($request->post())) {
            // приёмники приходят построчно (AE title + порт): проверяем весь список до сохранения чего-либо
            $posted = $request->post('receivers');
            $check = PacsReceiver::normalize(is_array($posted) ? $posted : [], $model->isNewRecord ? 0 : (int) $model->id); // у нового сервера все существующие приёмники — чужие
            $receivers = array_map(static fn ($r) => ['aet' => (string) ($r['aet'] ?? ''), 'port' => (string) ($r['port'] ?? ''), 'active' => !empty($r['active']), 'busy' => false], is_array($posted) ? array_values($posted) : []); // показываем как введено
            if ($check['errors'] !== []) {
                Yii::$app->session->setFlash('danger', implode(' ', $check['errors']));
            } elseif ($model->save()) {
                $errors = PacsReceiver::replaceAll((int) $model->id, $check['rows']);
                Yii::$app->session->setFlash($errors === [] ? 'success' : 'danger', $errors === [] ? 'Сервер PACS сохранён.' : implode(' ', $errors));

                return $this->redirect(['index']);
            }
        }
        $model->newPassword = $model->newWebPassword = $model->newWebToken = null; // пароли и токен в форму не возвращаем

        return $this->render('update', ['model' => $model, 'receivers' => $receivers]);
    }

    /** Включить или выключить сервер (выключенный не участвует в поиске и скачивании). */
    public function actionToggle(int $id)
    {
        $this->post();
        $m = $this->find($id);
        $m->active = $m->active ? 0 : 1;
        $m->save(false);
        Yii::$app->session->setFlash('success', $m->active ? "Сервер «{$m->name}» включён." : "Сервер «{$m->name}» выключен: поиск и скачивание его не используют.");

        return $this->redirect(['index']);
    }

    /** Удалить сервер и его приёмники. Нельзя, пока по нему идут или ждут шаги скачивания задач. */
    public function actionDelete(int $id)
    {
        $this->post();
        $m = $this->find($id);
        $busy = \Medportal\Tasks\Models\TaskStep::find()->alias('s')->innerJoin(['i' => \Medportal\Tasks\Models\TaskItem::tableName()], 'i.id = s.item_id')
            ->where(['s.kind' => 'pacs.download', 's.status' => [\Medportal\Tasks\Models\TaskStep::WAIT, \Medportal\Tasks\Models\TaskStep::QUEUED, \Medportal\Tasks\Models\TaskStep::RUNNING], 'i.pacs_server_id' => $m->id])->count();
        if ($busy > 0) {
            Yii::$app->session->setFlash('danger', "Сервер «{$m->name}» используется задачами (шагов скачивания: $busy): дождитесь их или выключите сервер.");

            return $this->redirect(['index']);
        }
        PacsReceiver::deleteAll(['server_id' => $m->id]);
        $m->delete();
        Yii::$app->session->setFlash('success', "Сервер «{$m->name}» удалён. Готовые архивы остаются.");

        return $this->redirect(['index']);
    }

    /** Структура базы PACS (без данных пациентов) файлом: нужна, чтобы подключить сервер другой версии (dcm4chee-arc 5.x). */
    public function actionSchema(int $id)
    {
        $this->post();
        $m = $this->find($id);
        $root = dirname(Yii::getAlias('@common'));
        $php = (new PhpExecutableFinder())->find(false) ?: 'php';
        $process = new Process([$php, $root . '/yii', 'pacs/schema', '--server=' . (int) $m->id], $root, null, null, 120);
        try {
            $process->run();
        } catch (\Throwable $e) {
            Yii::$app->session->setFlash('danger', "«{$m->name}»: структура не получена за 120 секунд (" . $e->getMessage() . ').');

            return $this->redirect(['index']);
        }
        $out = trim($process->getOutput());
        $err = trim($process->getErrorOutput());
        if (!$process->isSuccessful() && $out === '') {
            Yii::$app->session->setFlash('danger', "«{$m->name}»: " . mb_strimwidth($err, 0, 500, '…'));

            return $this->redirect(['index']);
        }

        return Yii::$app->response->sendContentAsFile($out . ($err !== '' ? "\n\n" . $err : '') . "\n", 'pacs-schema-' . (int) $m->id . '.txt', ['mimeType' => 'text/plain']);
    }

    /** Проверка: отдельным процессом (php yii pacs/probe --server=ID) читает версию сервера, число исследований и дату последнего. Ничего не пишет. */
    public function actionTest(int $id)
    {
        $this->post();
        $m = $this->find($id);
        $root = dirname(Yii::getAlias('@common'));
        $php = (new PhpExecutableFinder())->find(false) ?: 'php';
        $process = new Process([$php, $root . '/yii', 'pacs/probe', '--server=' . (int) $m->id], $root, null, null, 60);
        try {
            $process->run();
        } catch (\Throwable $e) {
            Yii::$app->session->setFlash('danger', "«{$m->name}»: проверка не завершилась за 60 секунд или не запустилась (" . $e->getMessage() . '). Проверьте доступность сервера PACS.');

            return $this->redirect(['index']);
        }
        $out = trim($process->getOutput());
        $err = trim($process->getErrorOutput());
        if ($process->isSuccessful()) {
            Yii::$app->session->setFlash('success', "«{$m->name}»: подключение работает. " . mb_strimwidth($out, 0, 300, '…'));
        } else {
            Yii::$app->session->setFlash('danger', "«{$m->name}»: " . mb_strimwidth(trim(preg_replace('/^Ошибка:\s*/u', '', $err !== '' ? $err : $out)), 0, 500, '…'));
        }

        return $this->redirect(['index']);
    }

    private function find(int $id): PacsServer
    {
        return PacsServer::findOne($id) ?? throw new NotFoundHttpException('Сервер PACS не найден.');
    }

    private function post(): void
    {
        if (!Yii::$app->request->isPost) {
            throw new MethodNotAllowedHttpException('Только POST.');
        }
    }
}
