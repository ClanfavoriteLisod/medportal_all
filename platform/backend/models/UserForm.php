<?php

namespace backend\models;

use common\models\AuditLog;
use common\models\User;
use common\models\UserProfile;
use Yii;
use yii\base\Model;

/**
 * Форма создания/редактирования пользователя вместе с его ролями RBAC.
 * Пароль при редактировании необязателен (пусто — не менять).
 *
 * Защита от блокировки: нельзя оставить систему без активного
 * администратора (см. validateAdminSafety()).
 */
class UserForm extends Model
{
    public $username;
    public $fullName;
    public $password;
    public $status = User::STATUS_ACTIVE;
    /** 'local' или 'ldap' — у существующего пользователя не меняется */
    public $authSource = User::AUTH_LOCAL;
    /** @var string[] имена ролей */
    public $roles = [];

    private ?User $_user;

    public function __construct(?User $user = null, array $config = [])
    {
        $this->_user = $user;

        if ($user !== null) {
            $this->username = $user->username;
            $this->fullName = $user->profile->full_name ?? null;
            $this->status = $user->status;
            $this->authSource = $user->auth_source;
            $this->roles = array_keys(Yii::$app->authManager->getRolesByUser($user->id));
        }

        parent::__construct($config);
    }

    public function isNew(): bool
    {
        return $this->_user === null;
    }

    public function isLdap(): bool
    {
        return $this->authSource === User::AUTH_LDAP;
    }

    /** У существующего пользователя логин и тип входа менять нельзя (LDAP-логин должен совпадать с каталогом). */
    public function beforeValidate()
    {
        if ($this->_user !== null) {
            $this->authSource = $this->_user->auth_source;
            if ($this->_user->auth_source === User::AUTH_LDAP) {
                $this->username = $this->_user->username;
            }
        }

        return parent::beforeValidate();
    }

    public function rules()
    {
        $requiredWhenClient = $this->isNew()
            ? "function () { return \$('#userform-authsource').val() === 'local'; }"
            : 'function () { return false; }';

        return [
            [['username'], 'filter', 'filter' => 'trim'],
            [['username'], 'required'],
            [['username'], 'string', 'max' => 64],
            [['username'], 'validateUsername'],

            [['fullName'], 'filter', 'filter' => 'trim'],
            [['fullName'], 'string', 'max' => 255],

            [['authSource'], 'in', 'range' => array_keys(User::authSourceLabels())],
            [['password'], 'required', 'when' => fn() => $this->isNew() && !$this->isLdap(), 'whenClient' => $requiredWhenClient],
            [['password'], 'string', 'min' => 6, 'max' => 72],

            [['status'], 'integer'],
            [['status'], 'in', 'range' => array_keys(User::statusLabels())],

            [['roles'], 'filter', 'filter' => static fn($v) => array_values(array_filter((array) $v))],
            [['roles'], 'each', 'rule' => ['in', 'range' => array_keys(Yii::$app->authManager->getRoles())]],
            [['roles'], 'validateAdminSafety', 'skipOnEmpty' => false],
        ];
    }

    public function attributeLabels()
    {
        return [
            'username' => Yii::t('app', 'Логин'),
            'fullName' => Yii::t('app', 'ФИО'),
            'password' => Yii::t('app', 'Пароль'),
            'status' => Yii::t('app', 'Статус'),
            'authSource' => Yii::t('app', 'Тип входа'),
            'roles' => Yii::t('app', 'Роли'),
        ];
    }

    public function validateUsername(string $attribute): void
    {
        $query = User::find()->where(['username' => $this->username]);
        if ($this->_user !== null) {
            $query->andWhere(['<>', 'id', $this->_user->id]);
        }
        if ($query->exists()) {
            $this->addError($attribute, Yii::t('app', 'Такой логин уже занят.'));
        }
    }

    /** Нельзя убрать у последнего активного админа роль admin / отключить его. */
    public function validateAdminSafety(string $attribute): void
    {
        if ($this->_user === null) {
            return;
        }

        $wasAdmin = $this->_user->status === User::STATUS_ACTIVE
            && isset(Yii::$app->authManager->getRolesByUser($this->_user->id)['admin']);
        $willBeAdmin = (int) $this->status === User::STATUS_ACTIVE
            && in_array('admin', (array) $this->roles, true);

        if ($wasAdmin && !$willBeAdmin && User::countOtherActiveAdmins($this->_user->id) === 0) {
            $this->addError($attribute, Yii::t('app', 'Это последний активный администратор (роль admin) — без него в Backend никто не войдёт.'));
        }
    }

    public function save(): ?User
    {
        if (!$this->validate()) {
            return null;
        }

        $user = $this->_user ?? new User();
        $isNew = $user->isNewRecord;

        $user->username = $this->username;
        $user->status = (int) $this->status;

        if ($isNew) {
            $user->auth_source = $this->authSource;
            $user->generateAuthKey();
        }
        // У LDAP-пользователей пароль в нашей БД не хранится и не меняется.
        if ($user->auth_source === User::AUTH_LOCAL && $this->password !== null && $this->password !== '') {
            $user->setPassword($this->password);
            if (!$isNew) {
                $user->generateAuthKey(); // смена пароля сбрасывает "запомнить меня" на других устройствах
            }
        }

        if (!$user->save()) {
            foreach ($user->getFirstErrors() as $attr => $message) {
                $this->addError($attr === 'username' ? 'username' : 'status', $message);
            }

            return null;
        }

        $profile = $user->profile ?? new UserProfile(['user_id' => $user->id]);
        $profile->full_name = $this->fullName !== '' ? $this->fullName : null;
        $profile->save(); // language не трогаем — это личный выбор пользователя, не поле формы

        $auth = Yii::$app->authManager;
        $oldRoles = $isNew ? [] : array_keys($auth->getRolesByUser($user->id));

        $auth->revokeAll($user->id);
        foreach ($this->roles as $roleName) {
            $role = $auth->getRole($roleName);
            if ($role !== null) {
                $auth->assign($role, $user->id);
            }
        }

        $newRoles = array_values($this->roles);
        sort($oldRoles);
        $sortedNewRoles = $newRoles;
        sort($sortedNewRoles);
        if ($oldRoles !== $sortedNewRoles) {
            AuditLog::log('user_role', $user->id, AuditLog::ACTION_UPDATE, ['roles' => [$oldRoles, $newRoles]]);
        }

        $this->_user = $user;

        return $user;
    }
}
