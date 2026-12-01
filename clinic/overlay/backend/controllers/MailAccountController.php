<?php

namespace backend\controllers;

use common\components\email\EmailSender;
use common\components\mail\MailAccounts;
use common\models\MailAccount;
use Yii;
use yii\web\MethodNotAllowedHttpException;
use yii\web\NotFoundHttpException;

/**
 * Почтовые ящики модуля «Почта» (список — на странице модуля, блок _mail): добавить, изменить, удалить, отправить проверочное письмо.
 * Доступ — manageSystem (SecuredController).
 */
class MailAccountController extends SecuredController
{
    public function actionCreate()
    {
        $model = new MailAccount(['transport' => MailAccount::TRANSPORT_SMTP, 'encryption' => 'auto', 'verify_cert' => 1, 'port' => 0]);
        if (!MailAccount::find()->exists()) {
            $model->is_default = 1;
        }
        if ($model->load(Yii::$app->request->post()) && $model->save()) {
            Yii::$app->session->setFlash('success', 'Ящик добавлен: ' . $model->title);

            return $this->back();
        }

        return $this->render('form', ['model' => $model]);
    }

    public function actionUpdate(int $id)
    {
        $model = $this->find($id);
        if ($model->load(Yii::$app->request->post()) && $model->save()) {
            MailAccounts::reset();
            Yii::$app->session->setFlash('success', 'Ящик сохранён: ' . $model->title);

            return $this->back();
        }

        return $this->render('form', ['model' => $model]);
    }

    public function actionDelete(int $id)
    {
        $this->requirePost();
        $model = $this->find($id);
        $settings = Yii::$app->settings;
        $usedBy = array_keys(array_filter(['notify.mail_account' => $settings->get('notify.mail_account'), 'sms.mail_account' => $settings->get('sms.mail_account')], static fn ($v) => $v === $model->code));
        if ($model->is_default && MailAccounts::source() === 'db') {
            Yii::$app->session->setFlash('danger', 'Это ящик по умолчанию: сначала сделайте ящиком по умолчанию другой.');
        } elseif ($usedBy !== []) {
            Yii::$app->session->setFlash('danger', 'Ящик выбран в настройках ' . implode(', ', $usedBy) . ' — сначала выберите там другой.');
        } else {
            $model->delete();
            Yii::$app->session->setFlash('success', 'Ящик удалён: ' . $model->title);
        }

        return $this->back();
    }

    /** Проверочное письмо через ящик (независимо от mail.source). */
    public function actionTest(int $id)
    {
        $this->requirePost();
        $model = $this->find($id);
        $to = trim((string) Yii::$app->request->post('to'));
        $from = $model->from_email;
        if (filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
            Yii::$app->session->setFlash('danger', 'Укажите адрес, на который отправить проверочное письмо.');
        } elseif ($from === '') {
            Yii::$app->session->setFlash('danger', 'У ящика не задан адрес отправителя.');
        } else {
            $mark = count(Yii::getLogger()->messages);
            try {
                $mailer = MailAccounts::build($model);
                $ok = $mailer->compose()->setFrom($model->from_name !== '' ? [$from => $model->from_name] : $from)->setTo($to)
                    ->setSubject('Проверка почты: ' . $model->title)->setTextBody('Проверочное письмо медпортала через ящик «' . $model->title . '».')->send();
                if ($ok) {
                    Yii::$app->session->setFlash('success', $model->transport === MailAccount::TRANSPORT_FILE
                        ? 'Письмо записано в файл (runtime/mail) — наружу ящик «в файл» не отправляет.'
                        : "Письмо передано серверу {$model->host}: проверьте ящик {$to}.");
                } else {
                    $why = EmailSender::mailLog($mark);
                    Yii::$app->session->setFlash('danger', 'Сервер не принял письмо' . ($why !== '' ? ': ' . $why : ' (причина — в журнале runtime/logs).'));
                }
            } catch (\Throwable $e) {
                Yii::$app->session->setFlash('danger', 'Ошибка: ' . mb_strimwidth($e->getMessage(), 0, 400, '…'));
            }
        }

        return $this->back();
    }

    private function find(int $id): MailAccount
    {
        return MailAccount::findOne($id) ?? throw new NotFoundHttpException('Нет такого ящика.');
    }

    private function back()
    {
        return $this->redirect(['/module/view', 'id' => 'mail', '#' => 'mail-accounts']);
    }

    /** Действия меняют данные — только POST; общий VerbFilter в SecuredController знает лишь 'delete'. */
    private function requirePost(): void
    {
        if (!Yii::$app->request->isPost) {
            throw new MethodNotAllowedHttpException('Только POST.');
        }
    }
}
