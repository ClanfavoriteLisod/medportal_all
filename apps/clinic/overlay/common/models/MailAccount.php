<?php

declare(strict_types=1);

namespace common\models;

use common\components\AuditLogBehavior;
use common\components\security\SecretBox;
use yii\db\ActiveRecord;

/**
 * Почтовый ящик (экземпляр модуля «Почта», spec/MODULES.md): SMTP-сервер, учётка и адрес отправителя. Пароль — зашифрован (SecretBox).
 * Ящик по умолчанию — компонент `mailer` приложения (письма пациентам и сотрудникам, письма ядра); SMS выбирает свой ящик
 * в настройке sms.mail_account (шлюз брокера обычно на другом сервере). Собирает почтовые компоненты MailAccounts.
 *
 * @property int $id
 * @property string $code
 * @property string $title
 * @property string $transport smtp | file
 * @property string $host
 * @property int $port
 * @property string $encryption auto | ssl | none
 * @property int $verify_cert
 * @property string $username
 * @property string|null $password зашифровано; читать через password()
 * @property string $from_email
 * @property string $from_name
 * @property int $is_default
 * @property int $created_at
 * @property int $updated_at
 */
class MailAccount extends ActiveRecord
{
    public const TRANSPORT_SMTP = 'smtp';
    public const TRANSPORT_FILE = 'file';

    /** @var string|null новый пароль из формы; пустой или заглушка — не менять */
    public $newPassword;

    public static function tableName()
    {
        return '{{%mail_account}}';
    }

    public function behaviors()
    {
        return [
            [
                'class' => AuditLogBehavior::class,
                'entity' => 'mail_account',
                'maskedAttributes' => ['password'],
            ],
        ];
    }

    public static function transports(): array
    {
        return [self::TRANSPORT_SMTP => 'SMTP', self::TRANSPORT_FILE => 'В файл (runtime/mail) — для проверки, наружу не отправляет'];
    }

    public static function encryptions(): array
    {
        return ['auto' => 'STARTTLS, если сервер умеет (обычно порт 587 или 25)', 'ssl' => 'SSL/TLS сразу (обычно порт 465)', 'none' => 'без шифрования'];
    }

    public function rules()
    {
        return [
            [['code', 'title', 'host', 'username', 'from_email', 'from_name'], 'trim'],
            [['code', 'title', 'transport'], 'required'],
            ['code', 'match', 'pattern' => '/^[a-z][a-z0-9_-]*$/', 'message' => 'Латиница в нижнем регистре, цифры, «_», «-»; первой — буква.'],
            ['code', 'string', 'max' => 32],
            ['code', 'unique'],
            ['title', 'string', 'max' => 128],
            ['transport', 'in', 'range' => array_keys(self::transports())],
            ['host', 'required', 'when' => fn () => $this->transport === self::TRANSPORT_SMTP, 'whenClient' => "function () { return document.getElementById('mailaccount-transport').value === 'smtp'; }"],
            ['host', 'string', 'max' => 255],
            ['port', 'integer', 'min' => 0, 'max' => 65535],
            ['port', 'default', 'value' => 0],
            ['encryption', 'in', 'range' => array_keys(self::encryptions())],
            ['encryption', 'default', 'value' => 'auto'],
            [['verify_cert', 'is_default'], 'boolean'],
            ['username', 'string', 'max' => 255],
            ['username', 'default', 'value' => ''],
            ['newPassword', 'string', 'max' => 255],
            ['from_email', 'email'],
            ['from_email', 'string', 'max' => 255],
            ['from_email', 'default', 'value' => ''],
            ['from_name', 'string', 'max' => 128],
            ['from_name', 'default', 'value' => ''],
            ['host', 'default', 'value' => ''],
        ];
    }

    public function attributeLabels()
    {
        return [
            'code' => 'Код',
            'title' => 'Название',
            'transport' => 'Отправка',
            'host' => 'SMTP-сервер',
            'port' => 'Порт (0 — по умолчанию)',
            'encryption' => 'Шифрование',
            'verify_cert' => 'Проверять сертификат сервера',
            'username' => 'Логин',
            'newPassword' => 'Пароль',
            'from_email' => 'Адрес отправителя',
            'from_name' => 'Имя отправителя',
            'is_default' => 'Ящик по умолчанию',
        ];
    }

    public function beforeSave($insert)
    {
        if (!parent::beforeSave($insert)) {
            return false;
        }
        if (!SecretBox::isUnset($this->newPassword)) {
            $this->password = SecretBox::encrypt($this->newPassword);
        }
        $now = time();
        if ($insert) {
            $this->created_at = $now;
        }
        $this->updated_at = $now;

        return true;
    }

    public function afterSave($insert, $changedAttributes)
    {
        parent::afterSave($insert, $changedAttributes);
        // ящик по умолчанию один
        if ($this->is_default) {
            static::updateAll(['is_default' => 0], ['and', ['is_default' => 1], ['<>', 'id', $this->id]]);
        }
    }

    public function password(): ?string
    {
        return SecretBox::decrypt($this->password);
    }

    /** Подпись для списков: название и адрес. */
    public function label(): string
    {
        return $this->title . ($this->from_email !== '' ? ' (' . $this->from_email . ')' : '');
    }

    /** Определение транспорта для \yii\symfonymailer\Mailer. */
    public function transportConfig(): array
    {
        $options = [];
        if (!$this->verify_cert) {
            $options['verify_peer'] = 0;
        }
        if ($this->encryption === 'none') {
            $options['auto_tls'] = 'false';
        }
        $t = ['scheme' => $this->encryption === 'ssl' ? 'smtps' : 'smtp', 'host' => $this->host];
        if ((int) $this->port > 0) {
            $t['port'] = (int) $this->port;
        }
        if ($this->username !== '') {
            $t['username'] = $this->username;
            $t['password'] = (string) $this->password();
        }
        if ($options !== []) {
            $t['options'] = $options;
        }

        return $t;
    }
}
