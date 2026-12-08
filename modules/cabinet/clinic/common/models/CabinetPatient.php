<?php
// namespace common\models

declare(strict_types=1);

namespace common\models;

use yii\db\ActiveRecord;

/**
 * Отметки пациента для автоматического кабинета (CabinetAuto): пациент против портала; кабинет удалён сотрудником.
 * Пока есть хоть одна отметка, кабинет сам не создаётся — при публикации сотрудника спрашивают.
 *
 * @property int $patient_id
 * @property int|null $refused_at
 * @property int|null $refused_by
 * @property string|null $refused_note
 * @property int|null $deleted_at
 * @property int|null $deleted_by
 */
class CabinetPatient extends ActiveRecord
{
    public static function tableName(): string
    {
        return '{{%cabinet_patient}}';
    }

    public static function of(int $patientId): self
    {
        return self::findOne($patientId) ?? new self(['patient_id' => $patientId]);
    }

    /** Отметки пациента для показа (карточка спрашивает в нескольких местах): в веб-запросе — один запрос; после сохранения — заново. */
    public static function flags(int $patientId): ?self
    {
        if (!\Yii::$app instanceof \yii\web\Application) {
            return self::findOne($patientId);
        }
        if (!array_key_exists($patientId, self::$flags)) {
            self::$flags[$patientId] = self::findOne($patientId);
        }

        return self::$flags[$patientId];
    }

    /** @var array<int, self|null> */
    private static array $flags = [];

    public function afterSave($insert, $changedAttributes)
    {
        parent::afterSave($insert, $changedAttributes);
        self::$flags = [];
    }

    public function afterDelete()
    {
        parent::afterDelete();
        self::$flags = [];
    }

    public function isRefused(): bool
    {
        return $this->refused_at !== null;
    }

    public function wasDeleted(): bool
    {
        return $this->deleted_at !== null;
    }
}
