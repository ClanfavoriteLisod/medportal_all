<?php

declare(strict_types=1);

namespace common\components\portal;

use Medportal\PortalLink\Sync\EventApi;
use common\models\PatientConsent;
use Medportal\PortalLink\Models\PortalEvent;
use Yii;

/**
 * Согласия пациента на портале. Настройки (включено, версия, тексты) приходят из клиники. Принятое согласие хранится по версии:
 * при смене версии пациент соглашается заново. О принятом согласии клиника узнаёт из событий (portal-fetch) — портал сам ничего не отправляет.
 */
final class Consent
{
    public static function enabled(): bool
    {
        return (bool) Yii::$app->settings->get('consent.enabled');
    }

    public static function versionHash(): string
    {
        return md5((string) Yii::$app->settings->get('consent.version'));
    }

    /** Нужно ли пациенту сейчас согласиться: согласия включены и для текущей версии их нет. */
    public static function pending(int $patientId): bool
    {
        return self::enabled() && !PatientConsent::find()->where(['patient_id' => $patientId, 'version_hash' => self::versionHash()])->exists();
    }

    /** Фиксирует согласие текущей версии и создаёт событие для клиники. Повторное принятие ничего не меняет. */
    public static function accept(int $patientId, string $ip, string $userAgent): void
    {
        $hash = self::versionHash();
        if (PatientConsent::find()->where(['patient_id' => $patientId, 'version_hash' => $hash])->exists()) {
            return;
        }
        $now = time();
        (new PatientConsent([
            'patient_id' => $patientId, 'version_hash' => $hash, 'cookies_at' => $now, 'terms_at' => $now,
            'ip' => mb_substr($ip, 0, 45), 'user_agent' => mb_substr($userAgent, 0, 255),
        ]))->save(false);
        PortalEvent::record(EventApi::TYPE_CONSENT, $patientId, $hash);
    }
}
