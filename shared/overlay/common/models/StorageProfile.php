<?php

namespace common\models;

use common\components\security\SecretBox;
use common\components\storage\StorageProfileConfig;
use yii\db\ActiveRecord;

/**
 * Профиль хранилища файлов (backend → Хранилище). Активный профиль принимает новые выгрузки; у каждой записи (архива, документа) в storage_code
 * остаётся код профиля, в который она выгружена, поэтому после смены активного старые записи продолжают скачиваться, проверяться и удаляться.
 *
 * @property int $id
 * @property string $code
 * @property string $name
 * @property string $driver s3 | r2 | local | remote (только на портале; прежнее имя clinic)
 * @property string $purpose main (основное) | buffer (буфер отправок пациентов)
 * @property string|null $bucket
 * @property string|null $region
 * @property string|null $endpoint
 * @property int $path_style
 * @property string|null $prefix
 * @property string|null $access_key
 * @property string|null $secret зашифровано (SecretBox)
 * @property string $encryption none | AES256 | aws:kms
 * @property string|null $kms_key_id
 * @property string|null $local_root
 * @property string|null $portal_access_key ключ доступа, который получает ПОРТАЛ (только чтение)
 * @property string|null $portal_secret его секрет, зашифровано
 * @property int $portal_sync передавать профиль порталу
 * @property int $is_active
 * @property string|null $note
 * @property int $created_at
 * @property int $updated_at
 */
class StorageProfile extends ActiveRecord
{
    /** @var string|null новый секретный ключ из формы (пусто — не менять) */
    public $newSecret;

    /** @var string|null новый секрет ключа портала из формы (пусто — не менять) */
    public $newPortalSecret;

    public static function tableName()
    {
        return '{{%storage_profile}}';
    }

    public function rules()
    {
        return [
            [['code', 'name', 'purpose', 'driver', 'bucket', 'region', 'endpoint', 'prefix', 'access_key', 'newSecret', 'encryption', 'kms_key_id', 'local_root', 'note', 'portal_access_key', 'newPortalSecret'], 'trim'],
            [['code', 'name', 'purpose', 'driver', 'bucket', 'region', 'endpoint', 'prefix', 'access_key', 'newSecret', 'encryption', 'kms_key_id', 'local_root', 'note', 'portal_access_key', 'newPortalSecret'], 'safe'],
            [['path_style', 'portal_sync'], 'boolean'],
        ];
    }

    public function attributeLabels()
    {
        return [
            'code' => 'Код', 'name' => 'Название', 'purpose' => 'Призначення', 'driver' => 'Драйвер', 'bucket' => 'Бакет', 'region' => 'Регион', 'endpoint' => 'Endpoint (только S3-совместимые)',
            'path_style' => 'Адресация path-style', 'prefix' => 'Префикс ключей', 'access_key' => 'Ключ доступа (Access Key ID)', 'newSecret' => 'Секретный ключ',
            'encryption' => 'Шифрование на стороне хранилища', 'kms_key_id' => 'KMS key id', 'local_root' => 'Каталог на диске', 'note' => 'Заметка',
            'portal_sync' => 'Передавать профиль порталу', 'portal_access_key' => 'Ключ доступа портала (только чтение)', 'newPortalSecret' => 'Секретный ключ портала',
        ];
    }

    public function beforeSave($insert)
    {
        if (!parent::beforeSave($insert)) {
            return false;
        }
        if (!SecretBox::isUnset($this->newSecret)) {
            $this->secret = SecretBox::encrypt((string) $this->newSecret);
        }
        if (!SecretBox::isUnset($this->newPortalSecret)) {
            $this->portal_secret = SecretBox::encrypt((string) $this->newPortalSecret);
        }
        $this->ensureSignKey();
        $now = time();
        if ($insert) {
            $this->created_at = $now;
        }
        $this->updated_at = $now;

        return true;
    }

    /**
     * Локальный профиль с адресом для скачивания отдаёт файлы порталу по подписанным ссылкам: общий секрет подписи создаётся сам (хранится в «секрет»,
     * зашифрованным) и уходит порталу вместе с профилем. Пока адреса нет, подпись идёт по файлу рядом с каталогом, как раньше.
     */
    public function ensureSignKey(): void
    {
        if ($this->driver === 'local' && trim((string) $this->endpoint) !== '' && ($this->secret === null || $this->secret === '') && ($this->newSecret === null || $this->newSecret === '')) {
            $this->secret = SecretBox::encrypt(bin2hex(random_bytes(32)));
        }
    }

    public function plainSecret(): ?string
    {
        return $this->secret === null || $this->secret === '' ? null : SecretBox::decrypt($this->secret);
    }

    public function plainPortalSecret(): ?string
    {
        return $this->portal_secret === null || $this->portal_secret === '' ? null : SecretBox::decrypt($this->portal_secret);
    }

    /**
     * Профиль для команды storage.upsert: настройки те же, но ключ — ПОРТАЛА (только чтение); ключ клиники с правом записи порталу не уходит никогда.
     * Пустой ключ портала — портал работает с правами своей роли сервера.
     */
    public function portalPayload(): array
    {
        $nz = static fn($v) => $v === null || trim((string) $v) === '' ? null : trim((string) $v);

        if ($this->driver === 'local' && trim((string) $this->endpoint) !== '' && ($this->purpose ?: 'main') === 'main') {
            // файлы на диске клиники: порталу — подписанные ссылки на адрес клиники (RemoteStorage, драйвер «remote»), а не каталог, которого у него нет
            if ($this->secret === null || $this->secret === '') {
                $this->ensureSignKey();
                $this->save(false);
            }

            return [
                'code' => (string) $this->code, 'name' => (string) $this->name, 'purpose' => 'main', 'active' => (bool) $this->is_active, 'driver' => StorageProfileConfig::REMOTE_DRIVER,
                'bucket' => null, 'region' => null, 'endpoint' => trim((string) $this->endpoint), 'path_style' => false, 'prefix' => null, 'access_key' => null,
                'secret' => $this->plainSecret(), 'encryption' => 'none', 'kms_key_id' => null, 'local_root' => null,
            ];
        }
        $key = trim((string) $this->portal_access_key);
        $r2 = $this->driver === 'r2';

        return [
            'code' => (string) $this->code, 'name' => (string) $this->name, 'purpose' => (string) ($this->purpose ?: 'main'), 'active' => (bool) $this->is_active, 'driver' => (string) $this->driver,
            'bucket' => $nz($this->bucket), 'region' => $r2 ? 'auto' : $nz($this->region), 'endpoint' => $r2 ? StorageProfileConfig::r2Endpoint((string) $this->endpoint) : $nz($this->endpoint), 'path_style' => $r2 ? true : (bool) $this->path_style,
            'prefix' => $nz($this->prefix), 'access_key' => $key !== '' ? $key : null, 'secret' => $key !== '' ? $this->plainPortalSecret() : null,
            'encryption' => $r2 ? 'none' : (string) ($this->encryption ?: 'AES256'), 'kms_key_id' => $nz($this->kms_key_id), 'local_root' => $nz($this->local_root),
        ];
    }

    /** Конфигурация компонента хранилища. @throws \InvalidArgumentException */
    public function componentConfig(): array
    {
        return StorageProfileConfig::component($this->attributes, $this->plainSecret(), (string) $this->code);
    }

    public function validateForm(): array
    {
        return StorageProfileConfig::validate($this->attributes, ($this->newSecret !== null && $this->newSecret !== '') || ($this->secret !== null && $this->secret !== ''));
    }
}
