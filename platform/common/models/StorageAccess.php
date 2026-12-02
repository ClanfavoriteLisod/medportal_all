<?php

namespace common\models;

use common\components\security\SecretBox;
use yii\db\ActiveRecord;

/**
 * Доступ к хранилищу (backend → Хранилища → «Доступы»): ключ и секрет (SecretBox) и режим — «чтение» или «запись» (запись включает чтение).
 * У локального хранилища доступ — ключ подписи ссылок (без ключа доступа). Хранилище может иметь несколько доступов: основной (им работает
 * само приложение) и доступы для других сторон (назначения с for = other), например ключ портала только на чтение.
 *
 * @property int $id
 * @property int $profile_id
 * @property string $name
 * @property string $mode read | write
 * @property string|null $access_key
 * @property string|null $secret зашифровано (SecretBox)
 * @property string|null $note
 * @property int $created_at
 * @property int $updated_at
 *
 * @property-read StorageProfile $profile
 */
class StorageAccess extends ActiveRecord
{
    public const READ = 'read';
    public const WRITE = 'write';
    public const MODES = [self::READ => 'Чтение', self::WRITE => 'Чтение и запись'];

    /** @var string|null новый секрет из формы (пусто — не менять) */
    public $newSecret;

    public static function tableName()
    {
        return '{{%storage_access}}';
    }

    public function rules()
    {
        return [
            [['name', 'access_key', 'newSecret', 'note'], 'trim'],
            [['name'], 'required'],
            [['name'], 'string', 'max' => 120],
            [['access_key'], 'string', 'max' => 128],
            [['note'], 'string', 'max' => 255],
            [['mode'], 'in', 'range' => array_keys(self::MODES)],
            [['newSecret'], 'safe'],
        ];
    }

    public function attributeLabels()
    {
        return ['name' => 'Название', 'mode' => 'Режим', 'access_key' => 'Ключ доступа (Access Key ID)', 'newSecret' => 'Секретный ключ', 'note' => 'Заметка'];
    }

    public function beforeSave($insert)
    {
        if (!parent::beforeSave($insert)) {
            return false;
        }
        if (!SecretBox::isUnset($this->newSecret)) {
            $this->secret = SecretBox::encrypt((string) $this->newSecret);
        }
        $now = time();
        if ($insert) {
            $this->created_at = $now;
        }
        $this->updated_at = $now;

        return true;
    }

    public function getProfile()
    {
        return $this->hasOne(StorageProfile::class, ['id' => 'profile_id']);
    }

    public function plainSecret(): ?string
    {
        return $this->secret === null || $this->secret === '' ? null : SecretBox::decrypt($this->secret);
    }

    public function hasSecret(): bool
    {
        return ($this->secret !== null && $this->secret !== '') || !SecretBox::isUnset($this->newSecret);
    }

    /** Подходит ли доступ для режима: запись включает чтение. */
    public function allows(string $need): bool
    {
        return $need === self::READ || $this->mode === self::WRITE;
    }

    /** Подпись для списков: «Название (чтение)». */
    public function label(): string
    {
        return $this->name . ' (' . mb_strtolower(self::MODES[$this->mode] ?? $this->mode) . ')';
    }
}
