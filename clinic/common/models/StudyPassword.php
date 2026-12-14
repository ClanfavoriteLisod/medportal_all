<?php

declare(strict_types=1);

namespace common\models;

use common\components\security\SecretBox;
use yii\db\ActiveRecord;

/**
 * Пароль архива исследования пациента (spec/GUEST-LINKS.md): один на пару «пациент + исследование», не меняется. Им упаковывается любой
 * новый архив этого исследования (первый, «Создать заново», после удаления по сроку). Пациент видит пароль на странице по ссылке.
 *
 * @property int $id
 * @property int $patient_id
 * @property string $study_iuid
 * @property string $password зашифрован (SecretBox)
 * @property int $created_at
 */
class StudyPassword extends ActiveRecord
{
    public static function tableName()
    {
        return '{{%study_password}}';
    }

    /**
     * Зашифрованный пароль пары (для StudyArchive::$password): есть — он; нет — пароль последнего архива пары; архивов нет — новый.
     * $generate — как создать новый пароль (открытый текст).
     */
    public static function encryptedFor(int $patientId, string $iuid, callable $generate): string
    {
        $row = static::findOne(['patient_id' => $patientId, 'study_iuid' => $iuid]);
        if ($row !== null) {
            return (string) $row->password;
        }
        $last = StudyArchive::find()->select('password')->where(['patient_id' => $patientId, 'study_iuid' => $iuid])
            ->andWhere(['not', ['password' => null]])->andWhere(['<>', 'password', ''])->orderBy(['id' => SORT_DESC])->scalar();
        $enc = is_string($last) && $last !== '' ? $last : SecretBox::encrypt((string) $generate());
        try {
            (new static(['patient_id' => $patientId, 'study_iuid' => $iuid, 'password' => $enc, 'created_at' => time()]))->save(false);
        } catch (\yii\db\IntegrityException $e) {
            return (string) static::find()->select('password')->where(['patient_id' => $patientId, 'study_iuid' => $iuid])->scalar(); // создан параллельно
        }

        return $enc;
    }
}
