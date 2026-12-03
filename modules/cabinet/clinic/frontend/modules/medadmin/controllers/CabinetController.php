<?php

namespace frontend\modules\medadmin\controllers;

use common\components\i18n\Tr;
use common\components\cabinet\CabinetActionException;
use common\components\cabinet\CabinetActions;
use common\models\Patient;
use Yii;
use yii\web\NotFoundHttpException;

/**
 * Кабинет пациента на портале, вызываемый из карточки пациента: регистрация и отключение, статус, контакты для уведомлений
 * (email, телефон), SMS, пароль, вход по ссылке и открытие кабинета от имени пациента. Всё — POST с редиректом обратно в карточку. Сами действия — в `common\components\cabinet\CabinetActions` (их же вызывает API).
 *
 * Идентификаторы действий оставлены прежними (`cabinet-save`, `portal-link`, …): на них завязан список `verbs` в SecuredController,
 * записи журнала и документация. Права и verbs — в SecuredController модуля.
 */
class CabinetController extends PatientBaseController
{
    /**
     * Регистрация кабинета пациента на портале: мед.администратор заводит кабинет (телефон необязателен; если указан — это логин для входа за паролем).
     * Дальше выдаётся пароль (нужен телефон) и/или ссылка для входа. Из МИС телефоны не загружаются.
     */
    public function actionCabinetRegister(int $id)
    {
        $patient = $this->findPatient($id);

        return $this->done($patient, static fn () => \common\components\cabinet\CabinetAuto::create($patient, (int) Yii::$app->user->id));
    }

    /** Отметка «пациент категорически против портала»: кабинет сам не создаётся (при публикации сотрудника спрашивают). */
    public function actionCabinetRefuse(int $id)
    {
        $patient = $this->findPatient($id);
        $req = Yii::$app->request;

        return $this->done($patient, static fn () => \common\components\cabinet\CabinetAuto::setRefused($patient, (bool) $req->post('refused'), (string) $req->post('note'), (int) Yii::$app->user->id));
    }

    /** Телефон кабинета (необязателен; пустое значение убирает номер: вход по паролю и SMS станут недоступны, вход по ссылке остаётся). */
    public function actionCabinetSave(int $id)
    {
        $patient = $this->findPatient($id);

        return $this->done($patient, static fn () => CabinetActions::savePhone($patient, (string) Yii::$app->request->post('phone')));
    }

    /** Закрыть или открыть кабинет: закрытый кабинет не пускает на портал (ни по паролю, ни по ссылке), открытые сеансы закрываются; данные сохраняются. */
    public function actionCabinetStatus(int $id)
    {
        $patient = $this->findPatient($id);

        return $this->done($patient, static fn () => CabinetActions::setStatus($patient, (string) Yii::$app->request->post('status')));
    }

    /** Удалить кабинет: на портале стираются телефон-логин, пароль и ссылка; пациент и его исследования остаются, кабинет можно зарегистрировать заново. */
    public function actionCabinetDelete(int $id)
    {
        $patient = $this->findPatient($id);

        return $this->done($patient, static fn () => CabinetActions::delete($patient, (int) Yii::$app->user->id));
    }

    /**
     * Контакты и уведомления кабинета одной формой: телефон-логин, номер для SMS, адрес для писем и оба выключателя.
     * Сервис вызывается только для изменившихся полей, поэтому в журнал попадает лишь то, что поменялось.
     */
    public function actionContactsSave(int $id)
    {
        $patient = $this->findPatient($id);
        $cab = $patient->cabinet;
        $req = Yii::$app->request;

        return $this->done($patient, static function () use ($patient, $cab, $req): string {
            $msgs = [];
            $phone = (string) $req->post('phone');
            $np = (string) $req->post('notify_phone');
            if ($phone !== (string) $cab->phone) {
                $msgs[] = CabinetActions::savePhone($patient, $phone);
            }
            if ($np !== (string) $cab->notify_phone) {
                $msgs[] = CabinetActions::saveNotifyPhone($patient, $np);
            }
            if ($req->post('emails_form') !== null) { // список адресов для писем: отметки, новый адрес, удаление одного
                $m = CabinetActions::saveEmails($patient, (array) $req->post('emails_on', []), (string) $req->post('email_add'), $req->post('email_remove') !== null ? (string) $req->post('email_remove') : null);
                if ($m !== null) {
                    $msgs[] = $m;
                }
            } elseif ($req->post('notify_email') !== null && (string) $req->post('notify_email') !== (string) $cab->notify_email) {
                $msgs[] = CabinetActions::saveEmail($patient, (string) $req->post('notify_email'));
            }
            if ((bool) $req->post('sms_enabled') !== (bool) $patient->sms_enabled) {
                $msgs[] = CabinetActions::toggleSms($patient, (bool) $req->post('sms_enabled'));
            }
            if ((bool) $req->post('email_enabled') !== (bool) $patient->email_enabled) {
                $msgs[] = CabinetActions::toggleEmail($patient, (bool) $req->post('email_enabled'));
            }

            return $msgs === [] ? Yii::t('medadmin', 'Изменений нет.') : implode(' ', $msgs);
        });
    }

    /** Email кабинета для уведомлений (необязателен; пустое значение убирает адрес — письма идти перестанут). Портал показывает его пациенту. */
    public function actionEmailSave(int $id)
    {
        $patient = $this->findPatient($id);

        return $this->done($patient, static fn () => CabinetActions::saveEmail($patient, (string) Yii::$app->request->post('notify_email')));
    }

    /** «Подтянуть из МИС»: адреса из карточек МИС пациента, которых нет в кабинете, добавляются отмеченными. */
    public function actionEmailMis(int $id)
    {
        $patient = $this->findPatient($id);

        return $this->done($patient, static fn () => CabinetActions::pullMisEmails($patient));
    }

    /**
     * Один адрес для писем сразу, без «Сохранить» (переключатель «Присылать письма» и «Убрать» в карточке): POST email, on=0|1 или remove=1.
     * Ответ JSON {ok, message, primary} (для обычной отправки формы — назад в карточку).
     */
    public function actionEmailSet(int $id)
    {
        $patient = $this->findPatient($id);
        $req = Yii::$app->request;
        $email = mb_strtolower(trim((string) $req->post('email')));
        try {
            $on = $patient->cabinet?->activeEmails() ?? [];
            if ($req->post('remove')) {
                $msg = CabinetActions::saveEmails($patient, $on, '', $email);
            } else {
                $on = array_values(array_diff($on, [$email]));
                if ($req->post('on')) {
                    $on[] = $email;
                }
                $msg = CabinetActions::saveEmails($patient, $on);
            }
            $msg ??= Yii::t('medadmin', 'Изменений нет.');
        } catch (CabinetActionException $e) {
            if ($req->isAjax) {
                return $this->asJson(['ok' => false, 'message' => $e->getMessage()]);
            }

            return $this->failed($patient, $e);
        }
        if ($req->isAjax) {
            return $this->asJson(['ok' => true, 'message' => $msg, 'primary' => $patient->cabinet?->notify_email]);
        }
        Yii::$app->session->setFlash('success', $msg);

        return $this->redirect(['patient/view', 'id' => $patient->id]);
    }

    /** Индивидуальный выключатель email-уведомлений пациенту (как у SMS). */
    public function actionEmailToggle(int $id)
    {
        $patient = $this->findPatient($id);
        $msg = CabinetActions::toggleEmail($patient, (bool) Yii::$app->request->post('email_enabled'));

        return $this->toggled($patient, (bool) $patient->email_enabled, $msg);
    }

    /** Номер для SMS-уведомлений: отдельно от телефона-логина кабинета (необязателен; пустое значение убирает номер — SMS идти перестанут). */
    public function actionNotifyPhoneSave(int $id)
    {
        $patient = $this->findPatient($id);

        return $this->done($patient, static fn () => CabinetActions::saveNotifyPhone($patient, (string) Yii::$app->request->post('notify_phone')));
    }

    /** Индивидуальный выключатель SMS пациенту (ТЗ А-18); портал получает его вместе с данными пациента. */
    public function actionSmsToggle(int $id)
    {
        $patient = $this->findPatient($id);
        $msg = CabinetActions::toggleSms($patient, (bool) Yii::$app->request->post('sms_enabled'));

        return $this->toggled($patient, (bool) $patient->sms_enabled, $msg);
    }

    /**
     * Временный пароль кабинета (ТЗ П-1): выдаёт мед.администратор; в клинике он хранится зашифрованным и показывается в карточке, пока пациент его не сменит
     * (событие портала `password.changed` стирает его: пароль пациента клинике неизвестен). На портал уходит только хеш (password_hash).
     */
    public function actionPortalPassword(int $id)
    {
        $patient = $this->findPatient($id);

        return $this->done($patient, static fn () => CabinetActions::issuePassword($patient));
    }

    /**
     * Вход пациента по ссылке (второй способ входа): выдаёт мед.администратор; ключ хранится в клинике зашифрованным (ссылка всегда видна на карточке),
     * на портал уходит только SHA-256 ключа. Новая ссылка заменяет прежнюю: старая и все сеансы по ней на портале сразу перестают действовать.
     * Телефон пациенту для этого способа не нужен.
     */
    public function actionPortalLink(int $id)
    {
        $patient = $this->findPatient($id);

        return $this->done($patient, static fn () => CabinetActions::issueLink($patient, (int) Yii::$app->user->id));
    }

    /** Закрыть ссылку «поделиться», которую создал пациент (по метке; без метки — все действующие ссылки на исследование). */
    public function actionShareClose(int $id, string $study, ?string $tag = null)
    {
        $patient = $this->findPatient($id);
        if ($tag !== null && preg_match('/^[0-9a-f]{8}$/', $tag) !== 1) {
            throw new \yii\web\BadRequestHttpException(Yii::t('medadmin', 'Некорректная метка ссылки.'));
        }
        $n = \common\models\PortalShare::close((int) $patient->id, $study, $tag, Tr::src('закрыто администратором'));
        Yii::$app->session->setFlash($n > 0 ? 'success' : 'warning', $n > 0 ? Yii::t('medadmin', 'Ссылка закрыта: на портале она перестанет действовать в течение минут.') : Yii::t('medadmin', 'Действующих ссылок нет.'));

        return $this->redirect(['patient/view', 'id' => $patient->id]);
    }

    /** Снять блокировку входа пациента на портале: команда уходит на портал в течение минуты. */
    public function actionPortalUnlock(int $id)
    {
        $patient = $this->findPatient($id);

        return $this->done($patient, static fn () => CabinetActions::unlock($patient));
    }

    /**
     * Войти в кабинет пациента по его ссылке (для мед.администратора: посмотреть кабинет глазами пациента). Только POST из карточки; факт входа
     * пишется в журнал. Открывается в новой вкладке: перенаправление на адрес портала с ключом во фрагменте.
     */
    public function actionPortalOpen(int $id)
    {
        $patient = $this->findPatient($id);
        try {
            return $this->redirect(CabinetActions::openUrl($patient));
        } catch (CabinetActionException $e) {
            return $this->failed($patient, $e);
        }
    }

    /** Буклет с данными для входа (логотип, QR-код, ссылка, логин и пароль) для печати: страница открывается в новой вкладке; ?lang= — язык буклета. */
    public function actionPortalBooklet(int $id, string $lang = '')
    {
        $patient = $this->findPatient($id);
        try {
            $html = \common\components\cabinet\Booklet::html($patient, $lang);
        } catch (CabinetActionException $e) {
            return $this->failed($patient, $e);
        }
        $response = Yii::$app->response;
        $response->format = \yii\web\Response::FORMAT_HTML;
        $response->headers->set('Cache-Control', 'no-store');

        return $html;
    }

    /** Буклет входа на почту пациента (AJAX из модального окна): JSON `{ok, message}`. */
    public function actionPortalBookletEmail(int $id)
    {
        $patient = $this->findPatient($id);
        Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        try {
            return ['ok' => true, 'message' => \common\components\cabinet\BookletMail::cabinet($patient, (string) Yii::$app->request->getBodyParam('to') === 'me', \common\components\cabinet\BookletMail::options(Yii::$app->request))];
        } catch (CabinetActionException $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        }
    }

    /** Выполнить действие сервиса и вернуть в карточку с сообщением: успех — зелёным, причина отказа — красным; «нет кабинета» — 404. */
    private function done(Patient $patient, callable $action)
    {
        try {
            Yii::$app->session->setFlash('success', $action());
        } catch (CabinetActionException $e) {
            return $this->failed($patient, $e);
        }

        return $this->redirect(['patient/view', 'id' => $patient->id]);
    }

    private function failed(Patient $patient, CabinetActionException $e)
    {
        if ($e->status === 404) {
            throw new NotFoundHttpException($e->getMessage());
        }
        if (Yii::$app->request->get('embed')) { // буклет в модальном окне: причину показываем в самом окне, а не карточку пациента внутри него
            Yii::$app->response->format = \yii\web\Response::FORMAT_HTML;

            return '<p style="font:15px Arial,sans-serif;color:#842029;padding:24px">' . \yii\helpers\Html::encode($e->getMessage()) . '</p>';
        }
        Yii::$app->session->setFlash('danger', $e->getMessage());

        return $this->redirect(['patient/view', 'id' => $patient->id]);
    }

    /** Ответ на переключатель: галочка в карточке (AJAX) получает JSON без перезагрузки страницы, обычная форма — сообщение и возврат. */
    private function toggled(Patient $patient, bool $enabled, string $message)
    {
        if (Yii::$app->request->isAjax) {
            return $this->asJson(['ok' => true, 'enabled' => $enabled, 'message' => $message]);
        }
        Yii::$app->session->setFlash('success', $message);

        return $this->redirect(['patient/view', 'id' => $patient->id]);
    }
}
