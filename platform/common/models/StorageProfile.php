<?php

namespace common\models;

use common\components\security\SecretBox;
use common\components\storage\StorageProfileConfig;
use yii\db\ActiveRecord;

/**
 * Хранилище файлов (backend → Хранилища): ГДЕ лежат файлы — драйвер, бакет, каталог. Ключей здесь нет: они в доступах (StorageAccess).
 * Основной доступ (access_id) — тот, которым работает само приложение; пусто — права роли сервера (IAM role).
 * Для чего какое хранилище — назначения (StorageAssignment). У каждой записи (архива, документа …) в storage_code остаётся код хранилища,
 * в которое она выгружена, поэтому после смены назначения старые записи продолжают скачиваться, проверяться и удаляться.
 *
 * @property int $id
 * @property string $code
 * @property string $name
 * @property string $driver s3 | r2 | local | remote (только у получателя: ссылки на LocalStorage другого сервера)
 * @property string|null $bucket
 * @property string|null $region
 * @property string|null $endpoint S3-совместимые: адрес; r2: Account ID или адрес; local/remote: публичный адрес для скачивания
 * @property int $path_style
 * @property string|null $prefix
 * @property string $encryption none | AES256 | aws:kms
 * @property string|null $kms_key_id
 * @property string|null $local_root
 * @property int|null $access_id основной доступ
 * @property string|null $note
 * @property int $created_at
 * @property int $updated_at
 *
 * @property-read StorageAccess|null $access
 * @property-read StorageAccess[] $accesses
 */
class StorageProfile extends ActiveRecord
{
    public static function tableName()
    {
        return '{{%storage_profile}}';
    }

    public function rules()
    {
        return [
            [['code', 'name', 'driver', 'bucket', 'region', 'endpoint', 'prefix', 'encryption', 'kms_key_id', 'local_root', 'note'], 'trim'],
            [['code', 'name', 'driver', 'bucket', 'region', 'endpoint', 'prefix', 'encryption', 'kms_key_id', 'local_root', 'note'], 'safe'],
            [['path_style'], 'boolean'],
            [['access_id'], 'integer'],
        ];
    }

    public function attributeLabels()
    {
        return [
            'code' => 'Код', 'name' => 'Название', 'driver' => 'Драйвер', 'bucket' => 'Бакет', 'region' => 'Регион', 'endpoint' => 'Endpoint (только S3-совместимые)',
            'path_style' => 'Адресация path-style', 'prefix' => 'Префикс ключей', 'encryption' => 'Шифрование на стороне хранилища', 'kms_key_id' => 'KMS key id',
            'local_root' => 'Каталог на диске', 'note' => 'Заметка', 'access_id' => 'Основной доступ',
        ];
    }

    public function beforeSave($insert)
    {
        if (!parent::beforeSave($insert)) {
            return false;
        }
        $now = time();
        if ($insert) {
            $this->created_at = $now;
        }
        $this->updated_at = $now;

        return true;
    }

    public function getAccess()
    {
        return $this->hasOne(StorageAccess::class, ['id' => 'access_id']);
    }

    public function getAccesses()
    {
        return $this->hasMany(StorageAccess::class, ['profile_id' => 'id'])->orderBy(['id' => SORT_ASC]);
    }

    /** Ссылки на файлы выдаются для другого сервера: локальный диск с публичным адресом. */
    public function servesLinks(): bool
    {
        return StorageProfileConfig::driver((string) $this->driver) === 'local' && trim((string) $this->endpoint) !== '';
    }

    /**
     * Локальное хранилище с публичным адресом отдаёт файлы другому серверу по подписанным ссылкам: общий ключ подписи — доступ «Ключ подписи»
     * (создаётся сам, становится основным). Без адреса подпись идёт по файлу рядом с каталогом, как раньше.
     */
    public function ensureSignAccess(): void
    {
        if (!$this->servesLinks() || $this->isNewRecord) {
            return;
        }
        if ($this->access_id !== null && StorageAccess::find()->where(['id' => $this->access_id, 'profile_id' => $this->id])->exists()) {
            return;
        }
        $a = new StorageAccess(['profile_id' => $this->id, 'name' => 'Ключ подписи', 'mode' => StorageAccess::WRITE, 'note' => 'создан автоматически']);
        $a->secret = SecretBox::encrypt(bin2hex(random_bytes(32)));
        $a->save(false);
        $this->updateAttributes(['access_id' => $a->id]);
    }

    /**
     * Конфигурация компонента хранилища с этим доступом (null — основной).
     *
     * @throws \InvalidArgumentException
     */
    public function componentConfig(?StorageAccess $access = null): array
    {
        $access ??= $this->access;
        $row = $this->attributes;
        $row['access_key'] = $access?->access_key;

        return StorageProfileConfig::component($row, $access?->plainSecret(), (string) $this->code);
    }

    /** @return string[] ошибки полей хранилища (без ключей) */
    public function validateForm(): array
    {
        return StorageProfileConfig::validate($this->attributes);
    }
}
