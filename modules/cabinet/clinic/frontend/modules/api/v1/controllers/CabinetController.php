<?php
// namespace frontend\modules\api\v1\controllers

namespace frontend\modules\api\v1\controllers;

use common\components\action\ActionException;
use common\components\cabinet\CabinetActions;
use common\models\Patient;
use common\models\PatientCabinet;
use common\models\PortalServer;
use frontend\modules\api\v1\resources\CabinetResource;
use Yii;

/**
 * Кабинет пациента на портале (только мед.администратор). Действия — общий сервис `CabinetActions`, тот же, что у кнопок кабинета:
 *   GET /patients/{id}/cabinet — кабинет (нет кабинета → data: null);   GET /patients/{id}/cabinet/booklet — буклет для печати {html} (?lang=uk-UA|ru-RU|en-US — язык, открытый на странице по умолчанию; по умолчанию язык пациента);   GET /patients/{id}/cabinet/credentials — пароль и ссылка входа;
 *   POST /patients/{id}/cabinet — зарегистрировать;   PATCH — изменить поля (phone, notify_phone, notify_emails, notify_email, status, sms_enabled, email_enabled);
 *   notify_emails — весь список адресов для писем [{email, enabled}]; notify_email — один адрес: становится основным, у остальных снимается отметка;
 *   DELETE — удалить кабинет;   POST …/cabinet/password — выдать пароль;   POST …/cabinet/link — выдать ссылку входа;
 *   POST …/cabinet/unlock — снять блокировку входа;   POST …/cabinet/open — адрес входа в кабинет глазами пациента.
 */
class CabinetController extends SecuredController
{
    public function actionView(int $id)
    {
        $patient = $this->findPatient($id);

        return $this->ok($patient->cabinet === null ? null : CabinetResource::row($patient, $patient->cabinet));
    }

    public function actionCredentials(int $id)
    {
        $patient = $this->findPatient($id);
        if ($patient->cabinet === null) {
            return $this->fail(404, 'not_found', Yii::t('medadmin', 'Кабинет пациента не зарегистрирован.'));
        }
        Yii::$app->response->headers->set('Cache-Control', 'no-store');

        return $this->ok(CabinetResource::credentials($patient->cabinet, PortalServer::current()));
    }

    /** GET /patients/{id}/cabinet/booklet — буклет с данными для входа для печати: `{html}` (самодостаточная страница; клиент открывает её в новом окне). */
    public function actionBooklet(int $id)
    {
        $patient = $this->findPatient($id);
        Yii::$app->response->headers->set('Cache-Control', 'no-store');
        try {
            return $this->ok(['html' => \common\components\cabinet\Booklet::html($patient, (string) Yii::$app->request->get('lang', ''))]);
        } catch (ActionException $e) {
            return $this->actionError($e);
        }
    }

    /** POST /patients/{id}/cabinet/booklet-email — отправить пациенту на почту ссылку входа (письмо ставится в очередь): `{message}`. */
    public function actionBookletEmail(int $id)
    {
        $patient = $this->findPatient($id);
        try {
            return $this->ok(['message' => \common\components\cabinet\BookletMail::cabinet($patient, (string) Yii::$app->request->getBodyParam('to') === 'me', \common\components\cabinet\BookletMail::options(Yii::$app->request))]);
        } catch (ActionException $e) {
            return $this->actionError($e);
        }
    }

    public function actionCreate(int $id)
    {
        $patient = $this->findPatient($id);

        return $this->perform($patient, static fn () => \common\components\cabinet\CabinetAuto::create($patient, (int) Yii::$app->user->id), 201);
    }

    /**
     * Изменение полей кабинета. Телефоны и адрес проверяются все сразу до применения (ошибка — 422 с полями, ничего не меняется);
     * дальше поля применяются по одному, каждое со своей записью в журнале пациента.
     */
    public function actionUpdate(int $id)
    {
        $patient = $this->findPatient($id);
        $body = $this->body();
        $cabinet = $patient->cabinet;
        $fields = [];
        foreach (['phone', 'notify_phone'] as $k) {
            if (array_key_exists($k, $body)) {
                try {
                    PatientCabinet::normalizePhone(is_string($body[$k]) ? $body[$k] : '');
                } catch (\InvalidArgumentException $e) {
                    $fields[$k] = $e->getMessage();
                }
            }
        }
        if (array_key_exists('notify_email', $body)) {
            try {
                PatientCabinet::normalizeEmail(is_string($body['notify_email']) ? $body['notify_email'] : '');
            } catch (\InvalidArgumentException $e) {
                $fields['notify_email'] = $e->getMessage();
            }
        }
        if (array_key_exists('notify_emails', $body)) {
            if (!is_array($body['notify_emails']) || !array_is_list($body['notify_emails'])) {
                $fields['notify_emails'] = Yii::t('medadmin', 'список [{email, enabled}]');
            } else {
                foreach ($body['notify_emails'] as $i => $row) {
                    try {
                        if (!is_array($row) || PatientCabinet::normalizeEmail(is_string($row['email'] ?? null) ? $row['email'] : '') === null || (array_key_exists('enabled', $row) && !is_bool($row['enabled']))) {
                            throw new \InvalidArgumentException(Yii::t('medadmin', 'список [{email, enabled}]'));
                        }
                    } catch (\InvalidArgumentException $e) {
                        $fields['notify_emails[' . $i . ']'] = $e->getMessage();
                    }
                }
            }
        }
        if (array_key_exists('status', $body) && !in_array($body['status'], [PatientCabinet::ACTIVE, PatientCabinet::BLOCKED], true)) {
            $fields['status'] = Yii::t('medadmin', 'active или blocked');
        }
        foreach (['sms_enabled', 'email_enabled'] as $k) {
            if (array_key_exists($k, $body) && !is_bool($body[$k])) {
                $fields[$k] = Yii::t('medadmin', 'true или false');
            }
        }
        if ($fields !== []) {
            return $this->fail(422, 'invalid', Yii::t('medadmin', 'Некорректные поля.'), $fields);
        }
        $contactKeys = ['phone', 'notify_phone', 'notify_emails', 'notify_email', 'status'];
        if ($cabinet === null && array_intersect($contactKeys, array_keys($body)) !== []) {
            return $this->fail(404, 'not_found', Yii::t('medadmin', 'Кабинет пациента не зарегистрирован.'));
        }
        try {
            if (array_key_exists('phone', $body)) {
                CabinetActions::savePhone($patient, (string) $body['phone']);
            }
            if (array_key_exists('notify_phone', $body)) {
                CabinetActions::saveNotifyPhone($patient, (string) $body['notify_phone']);
            }
            if (array_key_exists('notify_emails', $body)) {
                CabinetActions::replaceEmails($patient, $body['notify_emails']);
            }
            if (array_key_exists('notify_email', $body)) {
                CabinetActions::saveEmail($patient, (string) $body['notify_email']);
            }
            if (array_key_exists('status', $body)) {
                CabinetActions::setStatus($patient, (string) $body['status']);
            }
            if (array_key_exists('sms_enabled', $body)) {
                CabinetActions::toggleSms($patient, (bool) $body['sms_enabled']);
            }
            if (array_key_exists('email_enabled', $body)) {
                CabinetActions::toggleEmail($patient, (bool) $body['email_enabled']);
            }
        } catch (ActionException $e) {
            return $this->actionError($e);
        }
        $patient = $this->findPatient($id);

        return $this->ok($patient->cabinet === null ? null : CabinetResource::row($patient, $patient->cabinet));
    }

    public function actionRemove(int $id)
    {
        $patient = $this->findPatient($id);

        return $this->perform($patient, static fn () => CabinetActions::delete($patient, (int) Yii::$app->user->id));
    }

    public function actionPassword(int $id)
    {
        $patient = $this->findPatient($id);

        return $this->perform($patient, static fn () => CabinetActions::issuePassword($patient), 200, static fn (PatientCabinet $c) => CabinetResource::credentials($c, PortalServer::current()));
    }

    public function actionLink(int $id)
    {
        $patient = $this->findPatient($id);

        return $this->perform($patient, static fn () => CabinetActions::issueLink($patient, (int) Yii::$app->user->id), 200, static fn (PatientCabinet $c) => CabinetResource::credentials($c, PortalServer::current()));
    }

    public function actionUnlock(int $id)
    {
        $patient = $this->findPatient($id);

        return $this->perform($patient, static fn () => CabinetActions::unlock($patient));
    }

    public function actionOpen(int $id)
    {
        $patient = $this->findPatient($id);
        try {
            return $this->ok(['url' => CabinetActions::openUrl($patient)]);
        } catch (ActionException $e) {
            return $this->actionError($e);
        }
    }

    /**
     * Выполнить действие сервиса: успех — {message} (и необязательные данные), отказ — ошибка с кодом из ActionException.
     *
     * @param callable $action возвращает сообщение
     * @param callable|null $extra получает кабинет после действия и возвращает данные, добавляемые к ответу (пароль или ссылка: без кэширования)
     */
    private function perform(Patient $patient, callable $action, int $status = 200, ?callable $extra = null): array
    {
        try {
            $message = $action();
        } catch (ActionException $e) {
            return $this->actionError($e);
        }
        Yii::$app->response->statusCode = $status;
        $data = ['message' => $message];
        if ($extra !== null) {
            Yii::$app->response->headers->set('Cache-Control', 'no-store');
            $data += $extra(PatientCabinet::findOne(['patient_id' => $patient->id]));
        }

        return $this->ok($data);
    }
}
