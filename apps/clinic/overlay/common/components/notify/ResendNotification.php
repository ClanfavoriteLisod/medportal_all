<?php

declare(strict_types=1);

namespace common\components\notify;

use common\components\i18n\Tr;
use Yii;
use common\components\action\ActionException;
use common\components\email\EmailQueue;
use common\components\sms\SmsQueue;
use common\models\Patient;
use common\models\PatientDocument;
use common\models\PatientEvent;
use common\models\PatientStudyApproval;
use common\models\StudyArchive;

/**
 * Повторное уведомление пациенту (SMS и email) о готовом исследовании или опубликованном документе. Каждая отправка — отдельное
 * событие в очереди, поэтому уходит даже если такое уведомление уже было. Работают обычные условия: включены общий и индивидуальный
 * выключатели, кабинет открыт, указан телефон или email. Общий код страницы кабинета и API.
 */
final class ResendNotification
{
    /**
     * Уведомить о готовом исследовании.
     *
     * @return array{0:string,1:string} уровень (success | warning) и сообщение
     */
    public static function study(Patient $patient, string $iuid): array
    {
        $A = StudyArchive::class;
        $snap = PatientStudyApproval::findOne(['patient_id' => $patient->id, 'study_iuid' => $iuid]);
        $ready = $A::find()->where(['patient_id' => $patient->id, 'study_iuid' => $iuid, 'status' => $A::READY, 'upload_status' => $A::UP_DONE, 'retention_state' => [null, 'pinned']])->orderBy(['id' => SORT_DESC])->one();
        if ($snap === null || $snap->decision !== PatientStudyApproval::APPROVED || $ready === null) {
            throw new ActionException(Yii::t('medadmin', 'Уведомить можно только о подтверждённом исследовании с готовым архивом.'));
        }
        if (PatientOrigin::study((int) $patient->id, $iuid)) {
            throw new ActionException(Yii::t('medadmin', 'Исследование прислано самим пациентом: уведомления по нему не отправляются.'));
        }
        $variant = base_convert((string) time(), 10, 36);
        $sms = SmsQueue::studyReady($patient, $iuid, $variant);
        $mail = EmailQueue::studyReady($patient, $iuid, $snap->study_datetime, $variant, $ready->expires_at !== null ? (int) $ready->expires_at : null);
        PatientEvent::study((int) $patient->id, $iuid, 'notify_resend', Tr::fmt('уведомление отправлено повторно{channels}', ['channels' => self::channelsRu($sms, $mail)]));

        return self::result($sms, $mail);
    }

    /**
     * Уведомить об опубликованном документе.
     *
     * @return array{0:string,1:string} уровень (success | warning) и сообщение
     */
    public static function document(Patient $patient, int $docId): array
    {
        $doc = PatientDocument::findOne(['id' => $docId, 'patient_id' => $patient->id, 'deleted_at' => null]) ?? throw new ActionException(Yii::t('medadmin', 'Документ не найден.'), 404);
        if (!$doc->published || !$doc->cloudCurrent()) {
            throw new ActionException(Yii::t('medadmin', 'Уведомить можно только об опубликованном документе, который уже в облаке.'));
        }
        if ($doc->source === 'patient') {
            throw new ActionException(Yii::t('medadmin', 'Документ прислан самим пациентом: уведомления по нему не отправляются.'));
        }
        $variant = base_convert((string) time(), 10, 36);
        $sms = SmsQueue::newDocument($patient, (string) $doc->uid, $variant);
        $mail = EmailQueue::newDocument($patient, (string) $doc->uid, (string) $doc->doc_date, $variant, $doc->expires_at !== null ? (int) $doc->expires_at : null);
        PatientEvent::document((int) $patient->id, (int) $doc->id, 'notify_resend', Tr::fmt('уведомление отправлено повторно{channels}', ['channels' => self::channelsRu($sms, $mail)]));

        return self::result($sms, $mail);
    }

    private static function result(bool $sms, bool $mail): array
    {
        if (!$sms && !$mail) {
            return ['warning', Yii::t('medadmin', 'Уведомление не поставлено в очередь. Проверьте: кабинет открыт; указан номер для SMS или email; включены общий и индивидуальный выключатели (Настройки системы → SMS / Email и блок «SMS и email»).')];
        }

        return ['success', Yii::t('medadmin', 'Уведомление поставлено в очередь{channels}.', ['channels' => self::channels($sms, $mail)])];
    }

    private static function channels(bool $sms, bool $mail): string
    {
        $c = array_filter([$sms ? 'SMS' : null, $mail ? 'email' : null]);

        return $c === [] ? ': ' . Yii::t('medadmin', 'ни по одному каналу') : ': ' . implode(' ' . Yii::t('medadmin', 'и') . ' ', $c);
    }

    /** Каналы для записи в журнал (по-русски: Tr::out переведёт при выводе). */
    private static function channelsRu(bool $sms, bool $mail): string
    {
        $c = array_filter([$sms ? 'SMS' : null, $mail ? 'email' : null]);

        return $c === [] ? ': ' . Tr::src('ни по одному каналу') : ': ' . implode(' ' . Tr::src('и') . ' ', $c);
    }
}
