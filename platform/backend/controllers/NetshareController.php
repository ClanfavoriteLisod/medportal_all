<?php

namespace backend\controllers;

use common\components\netshare\NetShareCheck;
use common\components\ops\JobRunner;
use common\models\NetShare;
use Yii;
use yii\db\IntegrityException;
use yii\helpers\Html;
use yii\helpers\Url;
use yii\web\MethodNotAllowedHttpException;
use yii\web\NotFoundHttpException;

/**
 * Сетевые диски (пункт меню «Система → Сетевые диски»; тот же список — на странице модуля, блок _netshare): добавить, изменить, удалить, проверить, подключить заново.
 * Каждое изменение ставит заявку `netshare` — служба <проект>-ops (root) подключает или отключает диски сама.
 * Доступ — manageSystem (SecuredController).
 */
class NetshareController extends SecuredController
{
    public function actionIndex()
    {
        return $this->render('index', ['enabled' => \common\modules\ModuleRegistry::isEnabled('netshare')]);
    }

    public function actionCreate()
    {
        return $this->form(new NetShare(['enabled' => true, 'mode' => NetShare::MODE_RO, 'smb_version' => '']));
    }

    public function actionUpdate(int $id)
    {
        return $this->form($this->find($id));
    }

    public function actionDelete(int $id)
    {
        $this->requirePost();
        $d = $this->find($id);
        try {
            $d->delete();
        } catch (IntegrityException $e) {
            Yii::$app->session->setFlash('danger', 'Диск «' . $d->title . '» используется (например, в источниках видео) — сначала уберите его там.');

            return $this->back();
        }
        $this->apply('Диск удалён: ' . $d->title . '. Служба отключит его от сервера', '');

        return $this->back();
    }

    /** Проверить сейчас (от пользователя веб-сервера; обращение само подключает диск). */
    public function actionCheck(int $id)
    {
        $this->requirePost();
        $d = $this->find($id);
        Yii::$app->session->setFlash('netshare-check', ['id' => $d->id] + NetShareCheck::check($d));

        return $this->back($d->id);
    }

    /** Подключить заново (например, после смены пароля на файловом сервере). */
    public function actionRemount(int $id)
    {
        $this->requirePost();
        $d = $this->find($id);
        $this->apply('Диск «' . $d->title . '» будет подключён заново', $d->code);

        return $this->back($d->id);
    }

    private function form(NetShare $d)
    {
        $isNew = $d->isNewRecord;
        if ($d->load(Yii::$app->request->post()) && $d->save()) {
            $this->apply(($isNew ? 'Диск добавлен: ' : 'Диск сохранён: ') . $d->title . ($d->enabled ? '. Служба подключит его в ' . $d->mountPoint() : '. Диск выключен — служба отключит его'), '');

            return $this->back($d->id);
        }

        return $this->render('form', ['model' => $d]);
    }

    /** Заявка на подключение; сообщение — со ссылкой на заявку. */
    private function apply(string $message, string $remount): void
    {
        $j = JobRunner::create('netshare', ['remount' => $remount], (int) Yii::$app->user->id);
        $link = Html::a('заявка #' . $j->id, Url::to(['/ops/view', 'id' => $j->id]));
        $runner = JobRunner::runnerAlive() ? '' : ' <b>Исполнитель не отвечает</b> — проверьте службу: <code>systemctl status ' . Html::encode(\common\components\backup\BackupStore::projectName()) . '-ops</code>.';
        Yii::$app->session->setFlash('netshare', Html::encode($message) . ' (' . $link . ').' . $runner);
    }

    private function find(int $id): NetShare
    {
        return NetShare::findOne($id) ?? throw new NotFoundHttpException('Нет такого диска.');
    }

    private function back(?int $id = null)
    {
        return $this->redirect(['/netshare/index', '#' => $id !== null ? 'netshare-' . $id : 'netshares']);
    }

    /** Действия меняют данные — только POST; общий VerbFilter в SecuredController знает лишь 'delete'. */
    private function requirePost(): void
    {
        if (!Yii::$app->request->isPost) {
            throw new MethodNotAllowedHttpException('Только POST.');
        }
    }
}
