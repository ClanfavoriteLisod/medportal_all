<?php

namespace backend\controllers;

use common\components\sync\PortalPublisher;
use Medportal\PortalLink\Models\PortalOutbox;
use Medportal\PortalLink\Models\PortalServer;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;
use Yii;
use yii\web\MethodNotAllowedHttpException;
use yii\web\NotFoundHttpException;
use Medportal\Core\Backend\SecuredController;

/**
 * Связь с порталом пациента: адрес, номер ключа и секрет HMAC (хранится зашифрованным, в форме не показывается), проверка связи, очередь команд.
 * Доступ — право manageSystem (общие правила в SecuredController).
 */
class PortalController extends SecuredController
{
    /** Подключение к порталу: адрес, номер ключа, секрет HMAC; при сохранении сбрасывает паузу повтора очереди и ставит на портал полный снимок настроек (`PortalPublisher::syncAll`); ниже — очередь команд. */
    public function actionIndex()
    {
        $model = PortalServer::first() ?? new PortalServer(['active' => 1, 'key_id' => '1', 'timeout_sec' => 20]);
        if (Yii::$app->request->isPost && $model->load(Yii::$app->request->post())) {
            if ($model->isNewRecord && ($model->newSecret === null || $model->newSecret === '')) {
                $model->addError('newSecret', 'Укажите секрет (его печатает портал: php yii portal/clinic-key).');
            } elseif ($model->save()) {
                // настройки исправлены — ждать накопившуюся паузу повтора незачем: очередь пробует отправить сразу
                PortalOutbox::updateAll(['retry_after' => null], ['status' => PortalOutbox::QUEUED]);
                $n = PortalPublisher::syncAll(); // новый (или перенастроенный) портал получает настройки, логотип и хранилища
                Yii::$app->session->setFlash('success', 'Настройки портала сохранены. Очередь повторит отправку сразу; порталу передаются настройки системы, логотип и профили хранилища (команд: ' . $n . ').');

                return $this->redirect(['index']);
            }
        }
        $model->newSecret = null;
        $counts = [];
        foreach ([PortalOutbox::QUEUED, PortalOutbox::SENT, PortalOutbox::DEAD] as $s) {
            $counts[$s] = (int) PortalOutbox::find()->where(['status' => $s])->count();
        }
        $items = PortalOutbox::find()->orderBy(['id' => SORT_DESC])->limit(50)->all();

        return $this->render('index', ['model' => $model, 'counts' => $counts, 'items' => $items]);
    }

    /** Передать порталу всё, чем управляет клиника: настройки, логотип, профили хранилища (например, после переустановки портала). */
    public function actionSyncAll()
    {
        $this->post();
        $n = PortalPublisher::syncAll();
        PortalOutbox::updateAll(['retry_after' => null], ['status' => PortalOutbox::QUEUED]);
        Yii::$app->session->setFlash($n > 0 ? 'success' : 'warning', $n > 0 ? "В очередь поставлено команд: $n. Портал получит настройки, логотип и профили хранилища." : 'Портал не настроен: передавать нечего.');

        return $this->redirect(['index']);
    }

    /** Подписанная проверка связи отдельным процессом (php yii portal/ping): очередь не затрагивается. */
    public function actionTest()
    {
        $this->post();
        $root = dirname(Yii::getAlias('@common'));
        $php = (new PhpExecutableFinder())->find(false) ?: 'php';
        $process = new Process([$php, $root . '/yii', 'portal/ping'], $root, null, null, 60);
        try {
            $process->run();
        } catch (\Throwable $e) {
            Yii::$app->session->setFlash('danger', 'Проверка не завершилась за 60 секунд или не запустилась (' . $e->getMessage() . ').');

            return $this->redirect(['index']);
        }
        $text = trim($process->getOutput() . "\n" . $process->getErrorOutput());
        Yii::$app->session->setFlash($process->isSuccessful() ? 'success' : 'danger', mb_strimwidth(trim(preg_replace('/^Ошибка:\s*/u', '', $text)), 0, 500, '…'));

        return $this->redirect(['index']);
    }

    /** Вернуть отклонённую порталом команду в очередь. */
    public function actionRetry(int $id)
    {
        $this->post();
        $c = PortalOutbox::findOne($id) ?? throw new NotFoundHttpException('Команда не найдена.');
        if ($c->status === PortalOutbox::DEAD) {
            $c->status = PortalOutbox::QUEUED;
            $c->attempts = 0;
            $c->retry_after = null;
            $c->error = null;
            $c->save(false);
            Yii::$app->session->setFlash('success', 'Команда снова в очереди.');
        }

        return $this->redirect(['index']);
    }

    private function post(): void
    {
        if (!Yii::$app->request->isPost) {
            throw new MethodNotAllowedHttpException('Только POST.');
        }
    }
}
