<?php

declare(strict_types=1);

namespace common\components\consent;

use common\components\i18n\Tr;
use common\models\Patient;
use common\models\PatientCabinet;
use common\models\PortalServer;
use Yii;

/**
 * Учёт согласий пациента на портале (cookies; использование портала и передача данных в хранилище ЕС/США).
 *
 * Согласия ничего не удерживают: исследования и документы готовятся, выгружаются и передаются порталу независимо от кабинета и согласий.
 * Если у пациента нет кабинета, исследование выдаётся ссылкой на «урезанный» портал (GuestLinks). Здесь только фиксируется,
 * принял ли пациент согласия текущей версии: событие consent.accepted приходит с портала (воркер portal-fetch), в карточке видна отметка.
 * Версия согласий — настройка consent.version: сменили версию — согласия нужны заново (пациент примет их при следующем входе).
 */
final class ConsentGate
{
    public static function enabled(): bool
    {
        return (bool) Yii::$app->settings->get('consent.enabled');
    }

    public static function versionHash(): string
    {
        return md5((string) Yii::$app->settings->get('consent.version'));
    }

    /** Есть ли у пациента согласие текущей версии. Если согласия выключены — считается, что есть. */
    public static function given(?int $patientId): bool
    {
        if (!self::enabled()) {
            return true;
        }
        if ($patientId === null) {
            return false;
        }
        $p = Patient::findOne($patientId);

        return $p !== null && $p->consent_hash === self::versionHash();
    }

    /**
     * Предупреждение для карточки пациента (между шапкой и вкладками): нет кабинета (исследования выдаются ссылкой). Иначе null; что пациент ещё не принял согласия, не показывается. Без настроенного портала предупреждений нет.
     */
    public static function notice(?int $patientId): ?string
    {
        if ($patientId === null || PortalServer::current() === null) {
            return null;
        }
        if (!PatientCabinet::find()->where(['patient_id' => $patientId])->exists()) {
            return \Yii::t('medadmin', 'Кабинет пациента не зарегистрирован: подтверждённые исследования выгружаются, а для каждого создаётся ссылка для пациента (она в блоке исследования). Когда вы зарегистрируете кабинет, исследования появятся в нём.');
        }
        return null;
    }

    /** Событие портала: пациент принял согласия версии $hash. Запоминаем; повторное событие безопасно. */
    public static function accepted(int $patientId, string $hash, int $at): void
    {
        $p = Patient::findOne($patientId);
        if ($p === null) {
            return;
        }
        $isNew = $p->consent_hash !== $hash;
        if ($isNew || $p->consent_at === null || (int) $p->consent_at < $at) {
            $p->consent_hash = $hash;
            $p->consent_at = $at;
            $p->save(false);
            if ($isNew) {
                \common\models\PatientEvent::cabinet((int) $p->id, 'consent', Tr::fmt('согласие на портале получено {date}', ['date' => date('d.m.Y H:i', $at)]));
            }
        }
    }
}
