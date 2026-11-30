<?php
// namespace common\components\notify

declare(strict_types=1);

namespace common\components\notify;

use common\models\StaffNotification;
use Yii;
use yii\db\Query;

/**
 * Личные настройки уведомлений сотрудника: куда присылать (везде | только на портале | только на почту | никуда) — по умолчанию и по видам уведомлений.
 * Вид без своей настройки идёт по умолчанию; по умолчанию — только на портале. Список видов зависит от прав: мед.администратору — про пациентов, IT — про систему.
 */
final class StaffPrefs
{
    public const BOTH = 'both';
    public const PORTAL = 'portal';
    public const EMAIL = 'email';
    public const NONE = 'none';

    /** @return array<string,string> код => подпись */
    public static function channels(): array
    {
        return [
            self::BOTH => Yii::t('medadmin', 'Везде'),
            self::PORTAL => Yii::t('medadmin', 'Только на портале'),
            self::EMAIL => Yii::t('medadmin', 'Только на почту'),
            self::NONE => Yii::t('medadmin', 'Никуда'),
        ];
    }

    /** Канал по умолчанию. */
    public static function defaultChannel(int $userId): string
    {
        $v = (new Query())->select('channel')->from('{{%staff_notify_pref}}')->where(['user_id' => $userId])->scalar();

        return is_string($v) && isset(self::channels()[$v]) ? $v : self::PORTAL;
    }

    /** Канал для вида уведомления с учётом переопределения. */
    public static function channel(int $userId, string $kind): string
    {
        $kind = StaffNotice::RECOVERY[$kind] ?? $kind;
        $v = (new Query())->select('channel')->from('{{%staff_notify_kind}}')->where(['user_id' => $userId, 'kind' => $kind])->scalar();

        return is_string($v) && isset(self::channels()[$v]) ? $v : self::defaultChannel($userId);
    }

    /** @return array<string,array{audience:string,title:string}> виды уведомлений, которые касаются этого сотрудника */
    public static function kindsFor(int $userId): array
    {
        $auth = Yii::$app->authManager;
        $audiences = [];
        if ($auth->checkAccess($userId, 'accessMedadmin')) {
            $audiences[StaffNotification::MEDADMIN] = true;
        }
        if ($auth->checkAccess($userId, 'manageSystem')) {
            $audiences[StaffNotification::IT] = true;
        }
        $out = [];
        foreach (StaffNotice::KINDS as $kind => $def) {
            if (isset($audiences[$def[0]]) && !isset(StaffNotice::RECOVERY[$kind])) {
                $out[$kind] = ['audience' => $def[0], 'title' => Yii::t('medadmin', $def[2], ['name' => '…'])];
            }
        }

        return $out;
    }

    /**
     * Всё для формы: канал по умолчанию, подписи каналов и виды с личными переопределениями ('' — по умолчанию).
     *
     * @return array{default:string,channels:array<string,string>,kinds:list<array{kind:string,audience:string,title:string,channel:string}>,email:?string,email_global:bool}
     */
    public static function form(int $userId): array
    {
        $own = (new Query())->select(['channel'])->from('{{%staff_notify_kind}}')->where(['user_id' => $userId])->indexBy('kind')->column();
        $kinds = [];
        foreach (self::kindsFor($userId) as $kind => $k) {
            $kinds[] = ['kind' => $kind, 'audience' => $k['audience'], 'title' => $k['title'], 'channel' => (string) ($own[$kind] ?? '')];
        }

        return [
            'default' => self::defaultChannel($userId), 'channels' => self::channels(), 'kinds' => $kinds,
            'email' => StaffContacts::email($userId), 'email_global' => (bool) Yii::$app->settings->get('notify.staff_email'),
        ];
    }

    /**
     * Канал по умолчанию нескольким сотрудникам разом; переопределения по видам не трогаются. Тем, кому уведомления не положены, ничего не пишется.
     *
     * @param list<int> $userIds
     * @return int сколько сотрудников изменено
     */
    public static function saveDefaultFor(array $userIds, string $channel): int
    {
        if (!isset(self::channels()[$channel])) {
            return 0;
        }
        $n = 0;
        foreach (array_unique($userIds) as $uid) {
            if ($uid <= 0 || self::kindsFor($uid) === []) {
                continue;
            }
            Yii::$app->db->createCommand(
                'INSERT INTO {{%staff_notify_pref}} (user_id, email, channel) VALUES (:u, :e, :c) ON DUPLICATE KEY UPDATE email = VALUES(email), channel = VALUES(channel)',
                [':u' => $uid, ':e' => in_array($channel, [self::BOTH, self::EMAIL], true) ? 1 : 0, ':c' => $channel]
            )->execute();
            $n++;
        }

        return $n;
    }

    /**
     * Сохранить настройки. Неизвестные каналы и чужие виды игнорируются; '' у вида — вернуть «по умолчанию».
     *
     * @param array<string,mixed> $kinds вид => канал
     */
    public static function save(int $userId, string $default, array $kinds): void
    {
        $channels = self::channels();
        $db = Yii::$app->db;
        $tx = $db->beginTransaction();
        try {
            $db->createCommand(
                'INSERT INTO {{%staff_notify_pref}} (user_id, email, channel) VALUES (:u, :e, :c) ON DUPLICATE KEY UPDATE email = VALUES(email), channel = VALUES(channel)',
                [':u' => $userId, ':e' => in_array($default, [self::BOTH, self::EMAIL], true) ? 1 : 0, ':c' => isset($channels[$default]) ? $default : self::PORTAL]
            )->execute();
            foreach (array_keys(self::kindsFor($userId)) as $kind) {
                $c = (string) ($kinds[$kind] ?? '');
                if ($c === '' || !isset($channels[$c])) {
                    $db->createCommand()->delete('{{%staff_notify_kind}}', ['user_id' => $userId, 'kind' => $kind])->execute();
                } else {
                    $db->createCommand('INSERT INTO {{%staff_notify_kind}} (user_id, kind, channel) VALUES (:u, :k, :c) ON DUPLICATE KEY UPDATE channel = VALUES(channel)', [':u' => $userId, ':k' => $kind, ':c' => $c])->execute();
                }
            }
            $tx->commit();
        } catch (\Throwable $e) {
            $tx->rollBack();
            throw $e;
        }
    }
}
