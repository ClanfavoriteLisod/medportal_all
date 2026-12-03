<?php
// namespace frontend\modules\api\v1\resources

namespace frontend\modules\api\v1\resources;

use common\models\Patient;
use common\models\PatientCabinet;
use common\models\PortalServer;

/**
 * Кабинет пациента на портале в ответах API (только для мед.администратора). Обычное представление не содержит ни пароля,
 * ни ключа ссылки: их отдаёт отдельный запрос `credentials` (с запретом кэширования), как отдельный блок в карточке кабинета.
 */
final class CabinetResource
{
    public static function row(Patient $p, PatientCabinet $c): array
    {
        return [
            'status' => (string) $c->status,
            'phone' => $c->phone,
            'notify_phone' => $c->notify_phone,
            'notify_email' => $c->notify_email,
            'notify_emails' => array_map(static fn ($r) => ['email' => $r['email'], 'enabled' => $r['on'], 'source' => $r['src']], $c->emails()),
            'sms_enabled' => (bool) $p->sms_enabled,
            'email_enabled' => (bool) $p->email_enabled,
            'password_issued_at' => $c->password_at !== null ? (int) $c->password_at : null,
            'password_changed_at' => $c->password_changed_at !== null ? (int) $c->password_changed_at : null,
            'link_issued_at' => $c->link_at !== null ? (int) $c->link_at : null,
            'registered_at' => (int) $c->created_at,
            'locked_until' => \common\models\PortalActivity::lockedUntil((int) $p->id), // вход заблокирован после неудачных попыток до этого времени (unix) или null
        ];
    }

    /** Выданный администратором пароль (пока пациент его не сменил) и ссылка для входа. */
    public static function credentials(PatientCabinet $c, ?PortalServer $portal): array
    {
        $key = $c->linkKey();

        return [
            'password' => $c->tempPassword(),
            'password_issued_at' => $c->password_at !== null ? (int) $c->password_at : null,
            'password_changed_at' => $c->password_changed_at !== null ? (int) $c->password_changed_at : null,
            'link_url' => $key !== null && $portal !== null ? \common\components\sync\AccessKey::url((string) $portal->url, $key) : null,
            'link_issued_at' => $c->link_at !== null ? (int) $c->link_at : null,
        ];
    }
}
