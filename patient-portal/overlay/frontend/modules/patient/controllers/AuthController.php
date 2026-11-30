<?php

namespace frontend\modules\patient\controllers;

use common\components\portal\PasswordPolicy;
use common\components\portal\PatientAuth;
use common\components\sync\AccessKey;
use common\components\sync\EventApi;
use common\models\PortalEvent;
use Yii;

/** Вход, выход и смена пароля пациента (ТЗ П-1). Тексты для пациента — украинской. */
class AuthController extends SecuredController
{
    public function actionLogin()
    {
        $error = null;
        $phone = '';
        $request = Yii::$app->request;
        if ($request->isPost) {
            $phone = trim((string) $request->post('phone'));
            $result = (new PatientAuth())->attempt($phone, (string) $request->post('password'), (string) $request->getUserIP());
            if ($result['patient'] !== null) {
                PatientAuth::login($result['patient']);
                PortalEvent::action(EventApi::TYPE_LOGIN_OK, (int) $result['patient']->id, null, ['method' => 'password', 'ip' => (string) $request->getUserIP()]);

                return $this->redirect([(int) $result['patient']->cabinet->must_change_password === 1 ? '/patient/auth/change-password' : '/patient/default/index']);
            }
            $error = $result['error'];
        }

        return $this->render('login', ['error' => $error, 'phone' => $phone]);
    }

    /**
     * Вход по ссылке от клиники: <портал>/patient/auth/link#k=<ключ>. Ключ — во фрагменте адреса и на сервер не отправляется: страница сама
     * один раз обменивает его на сеанс (POST link-login) и убирает из адресной строки.
     */
    public function actionLink()
    {
        return $this->render('link');
    }

    public function actionLinkLogin()
    {
        Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        $result = (new PatientAuth())->attemptKey((string) Yii::$app->request->post('k'), (string) Yii::$app->request->getUserIP());
        if ($result['patient'] === null) {
            Yii::$app->response->statusCode = 403;

            return ['ok' => false, 'message' => $result['error']];
        }
        PatientAuth::login($result['patient'], true);
        PortalEvent::action(EventApi::TYPE_LOGIN_OK, (int) $result['patient']->id, null, ['method' => 'link', 'ip' => (string) Yii::$app->request->getUserIP()]);

        return ['ok' => true, 'redirect' => \yii\helpers\Url::to(['/patient/default/index'])];
    }

    /**
     * Своя ссылка для входа: пациент может заменить её сам. Новая ссылка показывается один раз; прежняя и все сеансы по ней сразу перестают
     * действовать. Клиника узнаёт о замене по событию (дата в карточке пациента).
     */
    public function actionAccessLink()
    {
        $patient = PatientAuth::current();
        $newUrl = null;
        if (Yii::$app->request->isPost) {
            $key = AccessKey::generate();
            $hash = AccessKey::hash($key);
            $cabinet = $patient->cabinet;
            $cabinet->link_key_hash = $hash;
            $cabinet->link_issued_at = time();
            $cabinet->link_last_used_at = null;
            $cabinet->access_epoch = (int) $cabinet->access_epoch + 1;
            $cabinet->updated_at = time();
            $cabinet->save(false);
            PatientAuth::login($patient, PatientAuth::viaLink()); // текущий сеанс остаётся, но с новой эпохой (иначе он закрылся бы вместе с прежней ссылкой)
            // ключ едет клинике зашифрованным общим секретом канала и стирается из события, когда клиника его получила (LinkKeyBox)
            $keys = (array) (Yii::$app->params['clinicApi']['keys'] ?? []);
            $keyId = (string) array_key_last($keys);
            PortalEvent::action(EventApi::TYPE_ACCESS_LINK, (int) $patient->id, substr($hash, 0, 32), $keyId !== '' ? ['sealed' => \common\components\sync\LinkKeyBox::seal($key, $keyId, (string) $keys[$keyId])] : []);
            $newUrl = rtrim(Yii::$app->request->hostInfo, '/') . AccessKey::PATH . '#k=' . $key;
        }

        return $this->render('access-link', ['cabinet' => $patient->cabinet, 'newUrl' => $newUrl]);
    }

    public function actionLogout()
    {
        $who = PatientAuth::current();
        if ($who !== null) {
            PortalEvent::action(EventApi::TYPE_LOGOUT, (int) $who->id);
        }
        PatientAuth::logout();

        return $this->redirect(['/patient/auth/login']);
    }

    public function actionChangePassword()
    {
        $patient = PatientAuth::current();
        $cabinet = $patient->cabinet;
        if ($cabinet->password_hash === null) { // вход только по ссылке: пароля нет
            return $this->redirect(['/patient/default/index']);
        }
        $forced = (int) $cabinet->must_change_password === 1 && !PatientAuth::viaLink();
        $errors = [];
        $request = Yii::$app->request;
        if ($request->isPost) {
            $current = (string) $request->post('current');
            $new = (string) $request->post('new');
            $again = (string) $request->post('again');
            if (!$forced && !password_verify($current, (string) $cabinet->password_hash)) {
                $errors[] = Yii::t('portal', 'Текущий пароль введён неверно.');
            }
            $errors = array_merge($errors, PasswordPolicy::check($new, $cabinet->phone));
            if ($new !== $again) {
                $errors[] = Yii::t('portal', 'Пароли не совпадают.');
            }
            if ($errors === [] && password_verify($new, (string) $cabinet->password_hash)) {
                $errors[] = Yii::t('portal', 'Новый пароль должен отличаться от текущего.');
            }
            if ($errors === []) {
                $cabinet->password_hash = password_hash($new, PASSWORD_DEFAULT);
                $cabinet->must_change_password = 0;
                $cabinet->password_changed_at = time();
                $cabinet->updated_at = time();
                $cabinet->save(false);
                PatientAuth::login($patient); // новий ідентифікатор сесії після зміни пароля
                PortalEvent::action(EventApi::TYPE_PASSWORD_CHANGED, (int) $patient->id);
                Yii::$app->session->setFlash('success', Yii::t('portal', 'Пароль изменён.'));

                return $this->redirect(['/patient/default/index']);
            }
        }

        return $this->render('change-password', ['forced' => $forced, 'errors' => $errors]);
    }
}
