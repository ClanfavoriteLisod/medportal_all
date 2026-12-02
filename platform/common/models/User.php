<?php

namespace common\models;

use Yii;
use common\components\AuditLogBehavior;
use yii\base\NotSupportedException;
use yii\behaviors\TimestampBehavior;
use yii\db\ActiveRecord;
use yii\web\IdentityInterface;

/**
 * Учётка для входа (Backend/Frontend): человек, который логинится в
 * приложение. Доменные сущности проекта (сотрудники, клиенты и т.п.) —
 * это отдельные модели, не User.
 *
 * Пользователями и ролями управляет Backend (раздел «Администрирование»);
 * для первичной настройки есть и консольные команды:
 *   php yii user/create ivan pass123
 *   php yii rbac/init
 *   php yii rbac/assign admin 1
 *
 * @property int $id
 * @property string $username
 * @property string|null $password_hash  у LDAP-пользователей пусто — пароль проверяет каталог
 * @property string $auth_source           'local' или 'ldap'
 * @property string $auth_key
 * @property int $status
 */
class User extends ActiveRecord implements IdentityInterface
{
    public const STATUS_INACTIVE = 0;
    public const STATUS_ACTIVE = 10;

    public const AUTH_LOCAL = 'local';
    public const AUTH_LDAP = 'ldap';

    public static function tableName()
    {
        return '{{%user}}';
    }

    public function behaviors()
    {
        return [
            TimestampBehavior::class,
            [
                'class' => AuditLogBehavior::class,
                'entity' => 'user',
                'maskedAttributes' => ['password_hash', 'auth_key'],
            ],
        ];
    }

    public function rules()
    {
        return [
            [['username'], 'required'],
            [['username'], 'unique'],
            [['username'], 'string', 'max' => 64],
            [['status'], 'integer'],
            [['status'], 'default', 'value' => self::STATUS_ACTIVE],
            [['status'], 'in', 'range' => [self::STATUS_ACTIVE, self::STATUS_INACTIVE]],
            [['auth_source'], 'default', 'value' => self::AUTH_LOCAL],
            [['auth_source'], 'in', 'range' => [self::AUTH_LOCAL, self::AUTH_LDAP]],
        ];
    }

    public static function findIdentity($id)
    {
        return static::findOne(['id' => $id, 'status' => self::STATUS_ACTIVE]);
    }

    public static function findIdentityByAccessToken($token, $type = null)
    {
        throw new NotSupportedException('Вход по токену не реализован.');
    }

    public static function findByUsername(string $username): ?self
    {
        return static::findOne(['username' => $username, 'status' => self::STATUS_ACTIVE]);
    }

    public function getId()
    {
        return $this->id;
    }

    public function getAuthKey()
    {
        return $this->auth_key;
    }

    public function validateAuthKey($authKey)
    {
        return $this->auth_key === $authKey;
    }

    /** Пароль проверяется только у локальных пользователей; LDAP-пользователей проверяет каталог. */
    public function validatePassword(string $password): bool
    {
        if ($this->auth_source !== self::AUTH_LOCAL || empty($this->password_hash)) {
            return false;
        }

        return Yii::$app->security->validatePassword($password, $this->password_hash);
    }

    public function setPassword(string $password): void
    {
        $this->password_hash = Yii::$app->security->generatePasswordHash($password);
    }

    /** @return array<int,string> код => подпись статуса (одно место для правки) */
    public static function statusLabels(): array
    {
        return [
            self::STATUS_ACTIVE => Yii::t('app', 'Активен'),
            self::STATUS_INACTIVE => Yii::t('app', 'Отключён'),
        ];
    }

    /** @return array<string,string> код => подпись типа входа */
    public static function authSourceLabels(): array
    {
        return [
            self::AUTH_LOCAL => Yii::t('app', 'Локальный'),
            self::AUTH_LDAP => 'LDAP',
        ];
    }

    public function getAuthSourceLabel(): string
    {
        return self::authSourceLabels()[$this->auth_source] ?? (string) $this->auth_source;
    }

    public function getStatusLabel(): string
    {
        return self::statusLabels()[$this->status] ?? Yii::t('app', 'Код {code}', ['code' => $this->status]);
    }

    /**
     * Сколько АКТИВНЫХ пользователей с ролью admin осталось бы, если не
     * считать $excludeId — защита от ситуации, когда в Backend уже никто
     * не сможет войти (последнего админа нельзя удалить/отключить/лишить роли).
     */
    public static function countOtherActiveAdmins(int $excludeId): int
    {
        $ids = array_diff(
            array_map('intval', Yii::$app->authManager->getUserIdsByRole('admin')),
            [$excludeId]
        );
        if (empty($ids)) {
            return 0;
        }

        return (int) static::find()->where(['id' => $ids, 'status' => self::STATUS_ACTIVE])->count();
    }

    public function generateAuthKey(): void
    {
        $this->auth_key = Yii::$app->security->generateRandomString();
    }

    public function getProfile()
    {
        return $this->hasOne(UserProfile::class, ['user_id' => 'id']);
    }

    /** Имя для показа в шапке — ФИО из профиля, если есть, иначе логин. */
    public function getDisplayName(): string
    {
        $fullName = $this->profile->full_name ?? null;

        return $fullName !== null && $fullName !== '' ? $fullName : $this->username;
    }

    /**
     * Тема интерфейса Frontend для текущего запроса — из профиля вошедшего
     * пользователя (персональный выбор, из БД). Гость, пользователь без
     * профиля и недопустимое значение в БД — светлая (прежний вид).
     * layouts/main.php ставит результат в <html data-bs-theme>, поэтому
     * страница приходит уже в нужной теме, без мигания и без JS.
     */
    public static function currentTheme(): string
    {
        if (Yii::$app->user->isGuest) {
            return UserProfile::THEME_LIGHT;
        }

        $theme = Yii::$app->user->identity->profile->theme ?? null;

        return in_array($theme, UserProfile::themes(), true) ? $theme : UserProfile::THEME_LIGHT;
    }

    /** @return array<string,string> код локали => подпись для переключателя языка (параметр `languages`, common/config/params.php и app-params.php) */
    public static function availableLanguages(): array
    {
        $list = Yii::$app !== null ? (Yii::$app->params['languages'] ?? null) : null;

        return is_array($list) && $list !== [] ? $list : ['uk-UA' => 'Українська', 'ru-RU' => 'Русский'];
    }

    /**
     * Применить сохранённый язык к текущему запросу. Вызывается из
     * SecuredController::beforeAction() (backend и frontend) — то есть на
     * КАЖДОМ запросе, не только в момент входа: Yii::$app->language иначе
     * каждый раз откатывался бы к значению из конфига.
     *
     * Вошедший пользователь — язык из профиля (персональный, из БД).
     * Гость — язык из сессии, если он его уже переключал на странице
     * входа (см. SiteController::actionSetLanguage()). Ни то ни другое —
     * остаётся язык из конфига (сейчас uk-UA), трогать не нужно.
     */
    public static function applyStoredLanguage(): void
    {
        if (!Yii::$app->user->isGuest) {
            $language = Yii::$app->user->identity->profile->language ?? null;
            if ($language !== null && isset(self::availableLanguages()[$language])) {
                Yii::$app->language = $language;
            }

            return;
        }

        $sessionLanguage = Yii::$app->session->get('language');
        if ($sessionLanguage !== null && isset(self::availableLanguages()[$sessionLanguage])) {
            Yii::$app->language = $sessionLanguage;
        }
    }
}
