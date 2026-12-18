<?php

namespace frontend\modules\patient\controllers;

use Yii;
use common\components\portal\PatientAuth;

/** Налаштування кабінету пацієнта: сповіщення (SMS і листи), номер для SMS та адреси електронної пошти. */
class SettingsController extends SecuredController
{
    public function actionIndex()
    {
        $patient = PatientAuth::current();
        \Medportal\PortalLink\Models\PortalEvent::pageView((int) $patient->id, 'settings');

        return $this->render('index', ['patient' => $patient]);
    }

    /**
     * Пациент включает или выключает SMS-уведомления (ответ — JSON, страница не перезагружается). Значения запоминаются на портале и уходят клинике событием
     * notify.prefs: письма и SMS отправляет только клиника, портал сам ничего не шлёт.
     */
    public function actionNotify()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        $patient = PatientAuth::current();
        $post = \Yii::$app->request->post();
        $sms = !empty($post['sms']) ? 1 : 0;
        $patient->updateAttributes(['sms_enabled' => $sms, 'updated_at' => time()]);
        \Medportal\PortalLink\Models\PortalEvent::action(\Medportal\PortalLink\Sync\EventApi::TYPE_NOTIFY_PREFS, (int) $patient->id, null, ['sms' => (bool) $sms]);

        return ['ok' => true, 'sms' => (bool) $sms];
    }

    /**
     * Пациент указывает номер для SMS (ответ — JSON). Номер — отдельный от телефона-логина; пустое поле убирает номер. Новое значение запоминается на портале
     * и уходит клинике событием notify.contacts (SMS отправляет только клиника). Адреса для писем — отдельно (actionEmailSet).
     */
    public function actionContacts()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        $patient = PatientAuth::current();
        $rawPhone = trim((string) \Yii::$app->request->post('phone', ''));
        // только номер Украины точно в виде +380501234567 (PhoneNumber::isValid)
        $phone = $rawPhone === '' ? null : $rawPhone;
        if ($phone !== null && !\common\components\portal\PhoneNumber::isValid($phone)) {
            return ['ok' => false, 'message' => Yii::t('portal', 'Номер телефона: только номер Украины в формате +380501234567.')];
        }
        $patient->updateAttributes(['notify_phone' => $phone, 'updated_at' => time()]);
        \Medportal\PortalLink\Models\PortalEvent::action(\Medportal\PortalLink\Sync\EventApi::TYPE_NOTIFY_CONTACTS, (int) $patient->id, null, ['phone' => $phone]);

        return ['ok' => true, 'phone' => $phone];
    }

    /**
     * Один адрес для писем (ответ — JSON со всем списком): op=add — добавить свой адрес (уже есть — включается), on / off — присылать ли письма,
     * remove — убрать (адрес из карточки клиники (МИС) не убирается, только выключается). Список меняется на портале сразу и уходит клинике событием
     * notify.email; клиника присылает свой список обратно, и он заменяет портальный.
     */
    public function actionEmailSet()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        $patient = PatientAuth::current();
        $op = (string) \Yii::$app->request->post('op', '');
        $email = mb_strtolower(trim((string) \Yii::$app->request->post('email', '')));
        if (!in_array($op, ['add', 'on', 'off', 'remove'], true)) {
            return ['ok' => false, 'message' => Yii::t('portal', 'Не удалось сохранить.')];
        }
        if ($email === '' || strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false || !str_contains(substr($email, strpos($email, '@') + 1), '.')) {
            return ['ok' => false, 'message' => Yii::t('portal', 'Адрес электронной почты введён неправильно. Пример: name@example.com.')];
        }
        $list = $patient->emails();
        $found = false;
        $out = [];
        foreach ($list as $r) {
            if ($r['email'] === $email) {
                $found = true;
                if ($op === 'remove' && !$r['mis']) {
                    continue;
                }
                $r['on'] = $op === 'add' || $op === 'on';
            }
            $out[] = $r;
        }
        if (!$found) {
            if ($op !== 'add') {
                return ['ok' => false, 'message' => Yii::t('portal', 'Этого адреса уже нет в списке. Обновите страницу.'), 'emails' => $list];
            }
            if (count($list) >= \common\models\Patient::MAX_EMAILS) {
                return ['ok' => false, 'message' => Yii::t('portal', 'Можно указать не больше {n} адресов.', ['n' => \common\models\Patient::MAX_EMAILS]), 'emails' => $list];
            }
            $out[] = ['email' => $email, 'on' => true, 'mis' => false];
        }
        $patient->setEmails($out);
        $patient->updateAttributes(['notify_emails' => $patient->notify_emails, 'notify_email' => $patient->notify_email, 'updated_at' => time()]);
        \Medportal\PortalLink\Models\PortalEvent::action(\Medportal\PortalLink\Sync\EventApi::TYPE_NOTIFY_EMAIL, (int) $patient->id, null, ['op' => $op, 'email' => $email]);

        return ['ok' => true, 'emails' => $patient->emails()];
    }
}
