<?php

namespace common\components\ldap;

use common\models\User;
use common\models\UserProfile;
use Yii;

/**
 * После успешной проверки пароля в каталоге: находит или (если разрешено
 * autoCreate) создаёт локальную запись User, приводит роли в соответствие
 * с группами каталога (groupRoleMap) и обновляет ФИО в профиле из LDAP.
 */
class LdapUserProvisioner
{
    public function __construct(private LdapAuthenticator $ldap)
    {
    }

    /** @param array{dn: string, username: string, fullName: ?string, groups: string[]} $found */
    public function provision(array $found): ?User
    {
        $username = $found['username'];
        $user = User::findOne(['username' => $username]);
        $created = false;

        if ($user === null) {
            if (!$this->ldap->autoCreate) {
                return null;
            }

            $user = new User();
            $user->username = $username;
            $user->auth_source = User::AUTH_LDAP;
            $user->password_hash = null;
            $user->status = User::STATUS_ACTIVE;
            $user->generateAuthKey();
            if (!$user->save()) {
                Yii::error('LDAP: не удалось создать пользователя ' . $username . ': ' . json_encode($user->getErrors(), JSON_UNESCAPED_UNICODE), 'ldap');

                return null;
            }
            $created = true;
        }

        // локальная учётка с таким же именем не должна превращаться в доменную
        if ($user->auth_source !== User::AUTH_LDAP || $user->status !== User::STATUS_ACTIVE) {
            return null;
        }

        $this->syncRoles($user, $this->ldap->rolesForGroups($found['groups']), $created);
        $this->syncProfile($user, $found['fullName'] ?? null, $created);

        return $user;
    }

    /**
     * ФИО — из LDAP, при КАЖДОМ входе (каталог тут источник истины, имя
     * человека могло измениться). Язык — только при первом создании
     * профиля (дефолт из User::availableLanguages()); дальше это личный
     * выбор пользователя через переключатель в шапке, LDAP его не трогает.
     */
    private function syncProfile(User $user, ?string $fullName, bool $created): void
    {
        $profile = $user->profile ?? new UserProfile(['user_id' => $user->id]);

        if ($fullName !== null && $fullName !== '') {
            $profile->full_name = $fullName;
        }

        if (!$profile->save()) {
            Yii::error('LDAP: не удалось сохранить профиль пользователя ' . $user->username . ': ' . json_encode($profile->getErrors(), JSON_UNESCAPED_UNICODE), 'ldap');
        }
    }

    /**
     * Управляем только ролями, перечисленными в groupRoleMap; остальные
     * (выданные вручную в Backend) не трогаем. Если groupRoleMap пуст —
     * роли ведутся вручную, новичку выдаётся лишь defaultRole.
     */
    private function syncRoles(User $user, array $groupRoles, bool $created): void
    {
        $auth = Yii::$app->authManager;
        $desired = $groupRoles;

        if ($created && empty($desired) && $this->ldap->defaultRole !== null) {
            $desired = [$this->ldap->defaultRole];
            $role = $auth->getRole($this->ldap->defaultRole);
            if ($role !== null) {
                $auth->assign($role, $user->id);
            }
        }

        $managed = array_values(array_unique(array_values($this->ldap->groupRoleMap)));
        if (empty($managed)) {
            return;
        }

        $assigned = array_keys($auth->getRolesByUser($user->id));
        foreach ($managed as $roleName) {
            $role = $auth->getRole($roleName);
            if ($role === null) {
                continue;
            }

            $has = in_array($roleName, $assigned, true);
            $want = in_array($roleName, $desired, true);

            if ($want && !$has) {
                $auth->assign($role, $user->id);
            } elseif (!$want && $has) {
                // не оставляем систему без последнего активного админа
                if ($roleName === 'admin' && User::countOtherActiveAdmins($user->id) === 0) {
                    continue;
                }
                $auth->revoke($role, $user->id);
            }
        }
    }
}
