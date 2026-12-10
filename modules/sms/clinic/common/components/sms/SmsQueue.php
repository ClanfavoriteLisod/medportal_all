<?php

declare(strict_types=1);

namespace common\components\sms;

use common\components\i18n\PortalLang;
use common\components\i18n\PortalText;
use common\models\Notification;
use common\models\Patient;
use Yii;

/**
 * Постановка SMS в очередь клиники (ТЗ А-10, А-18): когда исследование стало «готово» для пациента или опубликован новый документ. SMS не ставится, если
 * выключен глобальный переключатель (sms.enabled), выключен индивидуальный (у пациента) или нет телефона. Повтор события сообщение не дублирует.
 * Текст зависит от события: sms.text_study (исследование) или sms.text_document (документ); без медицинских подробностей.
 */
final class SmsQueue
{
    /** @return bool поставлено ли сообщение */
    /** @param string|null $variant метка повторной публикации (исследование снова подтверждено): отдельное событие, SMS уходит ещё раз */
    public static function studyReady(?Patient $p, string $studyUid, ?string $variant = null): bool
    {
        return $p !== null && !\common\components\notify\PatientOrigin::study((int) $p->id, $studyUid) && self::enqueue($p, $studyUid, 'ready' . ($variant !== null ? '-' . $variant : ''));
    }

    public static function newDocument(?Patient $p, string $documentUid, ?string $variant = null): bool
    {
        return $p !== null && !\common\components\notify\PatientOrigin::document($documentUid) && self::enqueue($p, $documentUid, 'document' . ($variant !== null ? '-' . $variant : ''));
    }

    /** Опубликовано видео процедуры (одна SMS на видео: повторная публикация после «скрыть» не дублирует). */
    public static function newVideo(?Patient $p, string $videoUid): bool
    {
        return $p !== null && self::enqueue($p, $videoUid, 'video');
    }

    private static function enqueue(Patient $p, string $refUid, string $kind): bool
    {
        $settings = Yii::$app->settings;
        $cabinet = $p->cabinet; // номер для SMS — отдельный номер для уведомлений (notify_phone), не логин кабинета
        if (!(bool) $settings->get('sms.enabled') || !(int) $p->sms_enabled || $cabinet === null || !$cabinet->isActive() || (string) $cabinet->notify_phone === '') {
            return false;
        }
        $text = SmsAddress::cleanText(PortalText::setting(match (true) { str_starts_with($kind, 'document') => 'sms.text_document', str_starts_with($kind, 'video') => 'sms.text_video', default => 'sms.text_study' }, PortalLang::of($p->language)));
        if ($text === '') {
            return false;
        }
        return Notification::queue((int) $p->id, Notification::SMS, $refUid, $kind, (string) $cabinet->notify_phone, $text);
    }
}
