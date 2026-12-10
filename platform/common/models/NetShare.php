<?php

declare(strict_types=1);

namespace common\models;

use common\components\AuditLogBehavior;
use common\components\backup\BackupStore;
use common\components\security\SecretBox;
use yii\db\ActiveRecord;

/**
 * Сетевой диск (модуль «Сетевые диски»): общая папка файлового сервера `//сервер/папка`, которую служба <проект>-ops
 * подключает к серверу в /mnt/<проект>/<код> (CIFS, systemd automount; учётные данные — файл root в /etc/<проект>/netshare).
 * Пароль хранится зашифрованным (SecretBox). Подключение меняет только заявка `netshare` (NetShareJob) — после сохранения.
 *
 * @property int $id
 * @property string $code
 * @property string $title
 * @property string $share //сервер/папка[/подпапка]
 * @property string $domain
 * @property string $username пусто — гостевой вход
 * @property string|null $password зашифровано; читать через password()
 * @property string $mode ro | rw
 * @property string $smb_version '' — договориться с сервером; 3.1.1, 3.0, 2.1, 2.0, 1.0
 * @property bool $enabled
 * @property int|null $checked_at
 * @property bool|null $check_ok
 * @property string|null $check_message
 * @property int $created_at
 * @property int $updated_at
 */
class NetShare extends ActiveRecord
{
    public const MODE_RO = 'ro';
    public const MODE_RW = 'rw';

    /** Путь общей папки: без пробелов, «%», «,» — значение уходит в unit-файл systemd как есть. */
    public const SHARE_PATTERN = '#^//[\p{L}\p{N}._-]+(/[\p{L}\p{N}._$-]+)+$#u';

    /** @var string|null новый пароль из формы; пустой или заглушка — не менять */
    public $newPassword;

    public static function tableName(): string
    {
        return '{{%netshare}}';
    }

    public function behaviors(): array
    {
        return [['class' => AuditLogBehavior::class, 'entity' => 'netshare', 'maskedAttributes' => ['password']]];
    }

    public static function modes(): array
    {
        return [self::MODE_RO => 'Только чтение', self::MODE_RW => 'Чтение и запись'];
    }

    public static function versions(): array
    {
        return ['' => 'Автоматически (договориться с сервером)', '3.1.1' => 'SMB 3.1.1', '3.0' => 'SMB 3.0', '2.1' => 'SMB 2.1', '2.0' => 'SMB 2.0', '1.0' => 'SMB 1.0 (старые устройства)'];
    }

    public function rules(): array
    {
        return [
            [['code', 'title', 'share', 'domain', 'username'], 'trim'],
            ['share', 'filter', 'filter' => static fn ($v) => self::normalizeShare((string) $v)],
            ['username', 'filter', 'filter' => [$this, 'splitDomain']],
            [['code', 'title', 'share', 'mode'], 'required'],
            ['code', 'match', 'pattern' => '/^[a-z][a-z0-9_-]{0,31}$/', 'message' => 'Латиница в нижнем регистре, цифры, «_», «-»; первой — буква; до 32 знаков.'],
            ['code', 'unique'],
            ['code', 'validateCodeFixed'],
            ['title', 'string', 'max' => 128],
            ['share', 'string', 'max' => 255],
            // проверки ниже — только на сервере: путь и логин сначала приводятся фильтрами (\\сервер → //сервер, ДОМЕН\логин), в браузере этого нет
            ['share', 'match', 'enableClientValidation' => false, 'pattern' => self::SHARE_PATTERN, 'message' => 'Путь вида \\\\сервер\\папка или //сервер/папка; без пробелов, «%» и «,» (папку с пробелом — подключите уровнем выше и укажите подпапку там, где диск используется).'],
            ['domain', 'match', 'enableClientValidation' => false, 'pattern' => '/^[\p{L}\p{N}._-]*$/u', 'message' => 'Домен: буквы, цифры, «.», «_», «-».'],
            ['username', 'match', 'enableClientValidation' => false, 'pattern' => '/^[\p{L}\p{N}._@$-]*$/u', 'message' => 'Логин: буквы, цифры, «.», «_», «-», «@», «$».'],
            [['domain', 'username'], 'string', 'max' => 128],
            [['domain', 'username'], 'default', 'value' => ''],
            ['newPassword', 'string', 'max' => 255],
            ['newPassword', 'match', 'pattern' => '/^[^\r\n\0]*$/', 'message' => 'Пароль без переводов строки.'],
            ['mode', 'in', 'range' => array_keys(self::modes())],
            ['smb_version', 'in', 'range' => array_keys(self::versions())],
            ['smb_version', 'default', 'value' => ''],
            ['enabled', 'boolean'],
        ];
    }

    public function attributeLabels(): array
    {
        return [
            'code' => 'Код',
            'title' => 'Название',
            'share' => 'Общая папка',
            'domain' => 'Домен',
            'username' => 'Логин',
            'newPassword' => 'Пароль',
            'mode' => 'Доступ',
            'smb_version' => 'Версия SMB',
            'enabled' => 'Подключать',
        ];
    }

    public function validateCodeFixed(string $attribute): void
    {
        if (!$this->isNewRecord && $this->isAttributeChanged($attribute)) {
            $this->addError($attribute, 'Код после создания не меняется (по нему путь на сервере).');
        }
    }

    /** `DOMAIN\user` или `user@domain` в логине → домен отдельно (если домен не задан). */
    public function splitDomain($v): string
    {
        $v = trim((string) $v);
        if (str_contains($v, '\\')) {
            [$d, $v] = explode('\\', $v, 2);
            if ((string) $this->domain === '') {
                $this->domain = $d;
            }
        }

        return $v;
    }

    /** `\\fs2\205\RECORD\` → `//fs2/205/RECORD`. */
    public static function normalizeShare(string $v): string
    {
        $v = str_replace('\\', '/', trim($v));
        if ($v !== '' && !str_starts_with($v, '//')) {
            $v = '//' . ltrim($v, '/');
        }

        return rtrim($v, '/');
    }

    public function beforeSave($insert): bool
    {
        if (!parent::beforeSave($insert)) {
            return false;
        }
        if (!SecretBox::isUnset($this->newPassword)) {
            $this->password = SecretBox::encrypt((string) $this->newPassword);
        }
        $now = time();
        if ($insert) {
            $this->created_at = $now;
        }
        $this->updated_at = $now;

        return true;
    }

    public function password(): string
    {
        return $this->password !== null && $this->password !== '' ? (string) SecretBox::decrypt($this->password) : '';
    }

    /** Где диск подключён на сервере: /mnt/<проект>/<код>. */
    public function mountPoint(): string
    {
        return self::base() . '/' . $this->code;
    }

    public static function base(): string
    {
        return '/mnt/' . BackupStore::projectName();
    }

    /** Как показывать путь людям: `\\fs2\205\RECORD`. */
    public function windowsPath(): string
    {
        return str_replace('/', '\\', $this->share);
    }

    /** @return array<int, string> id => «Название (\\сервер\папка)» — для выбора диска в других модулях */
    public static function options(bool $enabledOnly = true): array
    {
        $q = self::find()->orderBy(['title' => SORT_ASC]);
        if ($enabledOnly) {
            $q->where(['enabled' => true]);
        }
        $out = [];
        foreach ($q->all() as $d) {
            $out[$d->id] = $d->title . ' (' . $d->windowsPath() . ')';
        }

        return $out;
    }
}
