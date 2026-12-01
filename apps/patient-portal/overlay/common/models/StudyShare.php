<?php

namespace common\models;

use yii\db\ActiveRecord;

/**
 * Ссылка, которой пациент делится исследованием (и документами, прикреплёнными к нему) с другим врачом. Ключ ссылки нигде не хранится — только его SHA-256.
 *
 * @property int $id
 * @property int $patient_id
 * @property string $study_uid
 * @property string $key_hash
 * @property string|null $key_enc ключ ссылки, зашифрован (SecretBox): ссылку можно копировать повторно; null — у ссылки прежнего вида ключа нет
 * @property int $created_at
 * @property int $expires_at
 * @property int|null $revoked_at
 * @property string $source patient — поделился пациент; clinic — ссылку выдала клиника
 * @property int|null $last_opened_at
 * @property int $open_count
 * @property int $download_count
 */
class StudyShare extends ActiveRecord
{
    public static function tableName()
    {
        return '{{%study_share}}';
    }

    /** Ключ ссылки или null, если он не сохранён. */
    public function key(): ?string
    {
        return $this->key_enc === null || $this->key_enc === '' ? null : \common\components\security\SecretBox::decrypt((string) $this->key_enc);
    }

    public function setKey(string $key): void
    {
        $this->key_enc = \common\components\security\SecretBox::encrypt($key);
    }

    /** Ссылку выдала клиника (пациент без кабинета). */
    /** «Без срока» для ссылок клиники: их доступность определяют исследование и кабинет, как в кабинете. */
    public const NO_EXPIRY = 2147483647;

    public function fromClinic(): bool
    {
        return (string) $this->source === 'clinic';
    }

    public function isActive(?int $now = null): bool
    {
        return $this->revoked_at === null && (int) $this->expires_at > ($now ?? time());
    }

    /** Короткая метка ссылки для журнала клиники (по ней видно, какой из нескольких ссылок воспользовались). */
    public function tag(): string
    {
        return substr((string) $this->key_hash, 0, 8);
    }

    public function study(): ?Study
    {
        return Study::findOne(['study_uid' => $this->study_uid, 'patient_id' => $this->patient_id]);
    }
}
