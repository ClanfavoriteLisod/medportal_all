<?php

declare(strict_types=1);

namespace common\components\notify;

use common\components\ldap\LdapAuthenticator;
use common\components\ldap\LdapDirectory;
use common\models\User;
use Yii;

/**
 * Адреса почты сотрудников. В Core у пользователя email нет, поэтому он лежит в staff_contact и берётся из LDAP: при входе, при импорте
 * (ldap-sync/import) и фоновым обновлением воркера staff-notifier (раз в сутки). Каталог — источник истины: пропавший там адрес стирается и здесь.
 */
final class StaffContacts
{
    /** Не спрашивать каталог о пользователе чаще, чем раз в столько секунд. */
    private const FRESH = 86400;

    public static function email(int $userId): ?string
    {
        $v = (new \yii\db\Query())->select('email')->from('{{%staff_contact}}')->where(['user_id' => $userId])->scalar();

        return is_string($v) && $v !== '' ? $v : null;
    }

    public static function set(int $userId, ?string $email): void
    {
        Yii::$app->db->createCommand(
            'INSERT INTO {{%staff_contact}} (user_id, email, checked_at) VALUES (:u, :e, :t) ON DUPLICATE KEY UPDATE email = VALUES(email), checked_at = VALUES(checked_at)',
            [':u' => $userId, ':e' => $email, ':t' => time()]
        )->execute();
    }

    /** Обновить почту одного доменного пользователя (при входе); не чаще раза в сутки, любой сбой каталога молча пропускается. */
    public static function refreshUser(User $user, bool $force = false): void
    {
        try {
            if ($user->auth_source !== User::AUTH_LDAP || !Yii::$app->has('ldap')) {
                return;
            }
            $checked = (new \yii\db\Query())->select('checked_at')->from('{{%staff_contact}}')->where(['user_id' => $user->id])->scalar();
            if (!$force && $checked !== false && $checked !== null && time() - (int) $checked < self::FRESH) {
                return;
            }
            /** @var LdapAuthenticator $ldap */
            $ldap = Yii::$app->get('ldap');
            $mails = LdapDirectory::mailsByLogin($ldap, [$user->username]);
            if (array_key_exists($user->username, $mails)) {
                self::set((int) $user->id, $mails[$user->username]);
            }
        } catch (\Throwable $e) {
            // Каталог недоступен: отметим попытку, чтобы не дёргать его при каждом запросе; найденный ранее адрес не трогаем.
            try {
                Yii::$app->db->createCommand(
                    'INSERT INTO {{%staff_contact}} (user_id, email, checked_at) VALUES (:u, NULL, :t) ON DUPLICATE KEY UPDATE checked_at = VALUES(checked_at)',
                    [':u' => (int) $user->id, ':t' => time()]
                )->execute();
            } catch (\Throwable) {
            }
            Yii::warning('Почта сотрудника ' . $user->username . ' из LDAP не получена: ' . $e->getMessage(), 'ldap');
        }
    }

    /**
     * Обновить почту всех доменных пользователей, которых давно не спрашивали (воркер): одно подключение.
     *
     * @return int сколько пользователей обновлено
     */
    public static function refreshStale(int $limit = 200): int
    {
        if (!Yii::$app->has('ldap')) {
            return 0;
        }
        $old = time() - self::FRESH;
        $users = User::find()->alias('u')
            ->leftJoin('{{%staff_contact}} c', 'c.user_id = u.id')
            ->where(['u.auth_source' => User::AUTH_LDAP, 'u.status' => User::STATUS_ACTIVE])
            ->andWhere(['or', ['c.checked_at' => null], ['<', 'c.checked_at', $old]])
            ->limit($limit)->all();
        if ($users === []) {
            return 0;
        }
        /** @var LdapAuthenticator $ldap */
        $ldap = Yii::$app->get('ldap');
        $mails = LdapDirectory::mailsByLogin($ldap, array_map(static fn (User $u) => $u->username, $users));
        $n = 0;
        foreach ($users as $u) {
            if (array_key_exists($u->username, $mails)) {
                self::set((int) $u->id, $mails[$u->username]);
                $n++;
            }
        }

        return $n;
    }
}
