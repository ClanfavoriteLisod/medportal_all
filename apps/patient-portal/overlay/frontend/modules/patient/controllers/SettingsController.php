<?php

namespace frontend\modules\patient\controllers;

use Yii;
use common\components\portal\PatientAuth;

/** Налаштування кабінету пацієнта: сповіщення (SMS і листи), номер для SMS та адреса електронної пошти. */
class SettingsController extends SecuredController
{
    public function actionIndex()
    {
        $patient = PatientAuth::current();
        \common\models\PortalEvent::pageView((int) $patient->id, 'settings');

        return $this->render('index', ['patient' => $patient]);
    }

    /**
     * Пациент включает или выключает SMS / email-уведомления (ответ — JSON, страница не перезагружается). Значения запоминаются на портале и уходят клинике событием
     * notify.prefs: письма и SMS отправляет только клиника, портал сам ничего не шлёт.
     */
    public function actionNotify()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        $patient = PatientAuth::current();
        $post = \Yii::$app->request->post();
        $sms = !empty($post['sms']) ? 1 : 0;
        $email = !empty($post['email']) ? 1 : 0;
        $patient->updateAttributes(['sms_enabled' => $sms, 'email_enabled' => $email, 'updated_at' => time()]);
        \common\models\PortalEvent::action(\common\components\sync\EventApi::TYPE_NOTIFY_PREFS, (int) $patient->id, null, ['sms' => (bool) $sms, 'email' => (bool) $email]);

        return ['ok' => true, 'sms' => (bool) $sms, 'email' => (bool) $email];
    }

    /**
     * Пациент указывает номер для SMS и адрес для писем (ответ — JSON). Номер — отдельный от телефона-логина. Пустое поле убирает значение. Новые значения запоминаются
     * на портале и уходят клинике событием notify.contacts (SMS и письма отправляет только клиника).
     */
    public function actionContacts()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        $patient = PatientAuth::current();
        $post = \Yii::$app->request->post();
        $rawPhone = trim((string) ($post['phone'] ?? ''));
        $phone = \common\components\portal\PhoneNumber::normalize($rawPhone);
        if ($rawPhone !== '' && $phone === null) {
            return ['ok' => false, 'message' => Yii::t('portal', 'Номер телефона введён неправильно. Пример: +380501234567.')];
        }
        $email = mb_strtolower(trim((string) ($post['email'] ?? '')));
        if ($email !== '' && (strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false)) {
            return ['ok' => false, 'message' => Yii::t('portal', 'Адрес электронной почты введён неправильно. Пример: name@example.com.')];
        }
        $email = $email === '' ? null : $email;
        $patient->updateAttributes(['notify_phone' => $phone, 'notify_email' => $email, 'updated_at' => time()]);
        \common\models\PortalEvent::action(\common\components\sync\EventApi::TYPE_NOTIFY_CONTACTS, (int) $patient->id, null, ['phone' => $phone, 'email' => $email]);

        return ['ok' => true, 'phone' => $phone, 'email' => $email];
    }
}
