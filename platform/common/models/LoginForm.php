<?php

namespace common\models;

use common\components\ldap\LdapAuthenticator;
use common\components\ldap\LdapException;
use common\components\ldap\LdapUserProvisioner;
use Yii;
use yii\base\Model;

/**
 * Форма логина — общая для Backend и Frontend (RBAC-роль определяет,
 * куда пускать после входа).
 *
 * Порядок проверки:
 *  1. Локальный пользователь (auth_source=local) — пароль из нашей БД.
 *     Это же запасной вход на случай, если каталог недоступен.
 *  2. Иначе, если включён LDAP (компонент `ldap`), — проверка в каталоге,
 *     затем поиск/создание записи User и синхронизация ролей.
 */
class LoginForm extends Model
{
    public $username;
    public $password;
    public $rememberMe = true;

    private ?User $_user = null;

    public function rules()
    {
        return [
            [['username', 'password'], 'required'],
            ['rememberMe', 'boolean'],
            ['password', 'validatePassword'],
        ];
    }

    public function attributeLabels()
    {
        return [
            'username' => Yii::t('app', 'Логин'),
            'password' => Yii::t('app', 'Пароль'),
            'rememberMe' => Yii::t('app', 'Запомнить меня'),
        ];
    }

    public function validatePassword(string $attribute): void
    {
        if ($this->hasErrors()) {
            return;
        }

        $genericError = Yii::t('app', 'Неверный логин или пароль.');
        $login = trim((string) $this->username);
        $ldap = $this->ldap();

        $local = User::findOne(['username' => $login]);
        if ($local === null && $ldap !== null) {
            // "DOMAIN\ivan" / "ivan@example.local" -> доменный "ivan"
            $local = User::findOne([
                'username' => $ldap->normalizeUsername($login),
                'auth_source' => User::AUTH_LDAP,
            ]);
        }

        if ($local !== null && $local->auth_source === User::AUTH_LOCAL) {
            if ($local->status !== User::STATUS_ACTIVE || !$local->validatePassword((string) $this->password)) {
                $this->addError($attribute, $genericError);

                return;
            }
            $this->_user = $local;

            return;
        }

        if ($ldap === null) {
            $this->addError($attribute, $genericError);

            return;
        }

        try {
            $found = $ldap->authenticate($login, (string) $this->password);
        } catch (LdapException $e) {
            Yii::error('LDAP: ' . $e->getMessage(), 'ldap');
            $this->addError($attribute, Yii::t('app', 'Каталог LDAP сейчас недоступен. Попробуйте позже или войдите локальной учётной записью.'));

            return;
        }

        if ($found === null) {
            $this->addError($attribute, $genericError);

            return;
        }

        $user = (new LdapUserProvisioner($ldap))->provision($found);
        if ($user === null) {
            $this->addError($attribute, Yii::t('app', 'Пароль верный, но учётная запись не заведена в системе или отключена. Обратитесь к администратору.'));

            return;
        }

        $this->_user = $user;
    }

    public function login(): bool
    {
        if (!$this->validate() || $this->_user === null) {
            return false;
        }

        return Yii::$app->user->login($this->_user, $this->rememberMe ? 3600 * 24 * 30 : 0);
    }

    /**
     * Вход без пароля: имя пользователя даёт веб-сервер (Windows/Kerberos),
     * из каталога берутся только группы/роли. Ошибки — в $this->errors['username'].
     */
    public function loginBySso(): bool
    {
        $ldap = $this->ldap();
        if ($ldap === null || !$ldap->ssoEnabled) {
            $this->addError('username', Yii::t('app', 'Вход через доменную учётную запись отключён.'));

            return false;
        }

        $username = $ldap->ssoUsername();
        if ($username === null) {
            $this->addError('username', Yii::t('app', 'Веб-сервер не передал имя пользователя: откройте сайт с компьютера в домене, по имени (не по IP), убедитесь, что для адреса site/sso включена Windows-аутентификация.'));

            return false;
        }

        try {
            $found = $ldap->lookupUser($username);
        } catch (LdapException $e) {
            Yii::error('LDAP (SSO): ' . $e->getMessage(), 'ldap');
            $this->addError('username', Yii::t('app', 'Каталог LDAP сейчас недоступен. Войдите по логину и паролю.'));

            return false;
        }

        if ($found === null) {
            $this->addError('username', Yii::t('app', 'Пользователь «{username}» не найден в каталоге.', ['username' => $username]));

            return false;
        }

        $user = (new LdapUserProvisioner($ldap))->provision($found);
        if ($user === null) {
            $this->addError('username', Yii::t('app', 'Учётная запись не заведена в системе или отключена. Обратитесь к администратору.'));

            return false;
        }

        $this->_user = $user;

        return Yii::$app->user->login($user, 0); // без "запомнить меня": сессия живёт, пока открыт браузер
    }

    /** Включён ли вход без пароля (SSO). */
    public static function isSsoEnabled(): bool
    {
        return self::isLdapEnabled() && Yii::$app->get('ldap')->ssoEnabled;
    }

    /** Включён ли вход через LDAP (для подсказки на странице логина). */
    public static function isLdapEnabled(): bool
    {
        return Yii::$app->has('ldap') && Yii::$app->get('ldap')->enabled;
    }

    private function ldap(): ?LdapAuthenticator
    {
        return self::isLdapEnabled() ? Yii::$app->get('ldap') : null;
    }
}
