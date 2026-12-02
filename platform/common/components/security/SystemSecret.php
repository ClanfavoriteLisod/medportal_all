<?php

declare(strict_types=1);

namespace common\components\security;

use common\models\AuditLog;
use Yii;
use yii\db\Query;

/**
 * Секреты системы, которые задаются в backend (пароль служебной учётки LDAP …): таблица system_secret, значение зашифровано SecretBox.
 * В журнал аудита пишется только факт изменения, не значение.
 */
final class SystemSecret
{
    public static function get(string $name): ?string
    {
        try {
            $cipher = (new Query())->select('value')->from('{{%system_secret}}')->where(['name' => $name])->scalar(Yii::$app->db);
        } catch (\Throwable $e) {
            return null; // таблицы ещё нет
        }

        return $cipher === false ? null : SecretBox::decrypt((string) $cipher);
    }

    public static function has(string $name): bool
    {
        try {
            return (new Query())->from('{{%system_secret}}')->where(['name' => $name])->exists(Yii::$app->db);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** Задать секрет; null или '' — удалить. */
    public static function set(string $name, ?string $value): void
    {
        $db = Yii::$app->db;
        if ($value === null || $value === '') {
            $db->createCommand()->delete('{{%system_secret}}', ['name' => $name])->execute();
            AuditLog::log('system_secret', $name, AuditLog::ACTION_DELETE);

            return;
        }
        $row = [
            'value' => SecretBox::encrypt($value),
            'updated_by' => (Yii::$app->has('user') && !Yii::$app->user->isGuest) ? (int) Yii::$app->user->id : null,
            'updated_at' => time(),
        ];
        if (self::has($name)) {
            $db->createCommand()->update('{{%system_secret}}', $row, ['name' => $name])->execute();
        } else {
            $db->createCommand()->insert('{{%system_secret}}', ['name' => $name] + $row)->execute();
        }
        AuditLog::log('system_secret', $name, AuditLog::ACTION_UPDATE);
    }
}
