<?php

declare(strict_types=1);

namespace common\models;

use yii\db\ActiveRecord;

/**
 * Ожидание разрешения на выдачу исследования пациенту (spec/STUDY-HOLD.md): одна запись на пару «пациент + исследование».
 * Создаётся, когда подтверждают исследование группы (StudyHoldRule); задача архива ждёт на шаге hold.wait, пока нет разрешения.
 * Разрешение остаётся: «Создать заново» и повторное подтверждение уже разрешённого исследования не ждут.
 *
 * @property int $id
 * @property int $patient_id
 * @property string $study_iuid
 * @property string $reason doctor — разрешение врача (реконструкция)
 * @property int $created_at
 * @property int|null $created_by
 * @property int|null $allowed_at
 * @property int|null $allowed_by сотрудник (врач или мед.администратор) или null (таблица)
 * @property string|null $allowed_via sheet (таблица врачей) | doctor (врач в кабинете) | manual («Врач разрешил» мед.администратора) | skip («Не ждать»)
 * @property string|null $allowed_note «таблица, строка 12»
 * @property int|null $sheet_row последняя найденная строка таблицы
 * @property int|null $sheet_checked галочка в найденной строке (1/0)
 * @property string|null $sheet_mismatch ФИО в строке, если не совпало с пациентом
 * @property string|null $sheet_note почему строка не подошла: other_date (строки пациента есть, но с другой датой) | several (несколько строк, колонки даты нет)
 * @property int|null $sheet_seen_at когда строку видели в последний раз
 * @property int|null $unchecked_at галочку сняли после разрешения (только отметка)
 * @property int|null $cancelled_at подтверждение отменено — ожидание снято
 */
class StudyHold extends ActiveRecord
{
    public const VIA_SHEET = 'sheet';
    public const VIA_MANUAL = 'manual';
    public const VIA_SKIP = 'skip';
    public const VIA_DOCTOR = 'doctor';

    public static function tableName()
    {
        return '{{%study_hold}}';
    }

    public static function of(int $patientId, string $iuid): ?self
    {
        return static::findOne(['patient_id' => $patientId, 'study_iuid' => $iuid]);
    }

    /** Ждёт разрешения: нет разрешения и подтверждение не отменено. */
    public function isWaiting(): bool
    {
        return $this->allowed_at === null && $this->cancelled_at === null;
    }

    public function getPatient()
    {
        return $this->hasOne(Patient::class, ['id' => 'patient_id']);
    }
}
