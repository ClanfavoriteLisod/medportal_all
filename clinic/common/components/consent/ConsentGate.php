<?php

declare(strict_types=1);

namespace common\components\consent;

use common\components\i18n\Tr;
use common\models\Patient;
use common\models\PatientCabinet;
use Medportal\PortalLink\Models\PortalServer;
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
            $f = \common\models\CabinetPatient::flags($patientId);
            if ($f?->isRefused()) {
                return \Yii::t('medadmin', 'Пациент отказался от портала: исследования, документы и видео ему не публикуются, кабинет не создаётся. Снять отметку — во вкладке «Кабинет на портале».');
            }
            if ($f?->wasDeleted()) {
                return \Yii::t('medadmin', 'Кабинет пациента удалён {date}: пока его не создадут заново, пациенту ничего не публикуется (при публикации будет вопрос).', ['date' => \Yii::$app->formatter->asDatetime((int) $f->deleted_at, 'php:d.m.Y H:i')]);
            }

            return \Yii::t('medadmin', 'Кабинета на портале ещё нет: он создастся сам при первой публикации пациенту (подтверждение исследования, документ, видео).');
        }
        return null;
    }

    /** Оформление предупреждения notice(): warning — кабинет удалён, danger — пациент против портала, info — кабинета ещё нет. */
    public static function noticeTone(?int $patientId): string
    {
        $f = $patientId !== null ? \common\models\CabinetPatient::flags($patientId) : null;

        return $f?->isRefused() ? 'danger' : ($f?->wasDeleted() ? 'warning' : 'info');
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
