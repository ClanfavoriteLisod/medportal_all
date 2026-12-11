<?php

namespace common\models;

use common\components\AuditLogBehavior;
use common\components\security\SecretBox;
use yii\behaviors\TimestampBehavior;
use yii\db\ActiveRecord;

/**
 * Подключение к порталу пациента (одна запись). Секрет HMAC хранится зашифрованным и в форме не показывается.
 *
 * @property int $id
 * @property string $url
 * @property string $key_id
 * @property string|null $secret
 * @property int $active
 * @property int $allow_insecure
 * @property int $timeout_sec
 * @property string|null $ca_cert закреплённый сертификат портала (PEM), для самоподписанных
 * @property int $verify_host сверять имя узла с сертификатом
 * @property string|null $settings_hash хеш последних переданных на портал настроек
 * @property int $events_cursor номер последнего полученного с портала события (скачивания, заявки «Підготувати образ»)
 */
class PortalServer extends ActiveRecord
{
    /** @var string|null новый секрет из формы */
    public $newSecret;

    public static function tableName()
    {
        return '{{%portal_server}}';
    }

    public function behaviors()
    {
        return [
            TimestampBehavior::class,
            ['class' => AuditLogBehavior::class, 'entity' => 'portal_server', 'maskedAttributes' => ['secret']],
        ];
    }

    public function beforeValidate()
    {
        if ($this->newSecret === SecretBox::MASK) {
            $this->newSecret = null; // нетронутая заглушка поля — секрет не меняется
        }

        return parent::beforeValidate();
    }

    public function rules()
    {
        return [
            ['url', 'required'],
            ['url', 'trim'],
            ['url', 'string', 'max' => 255],
            ['url', 'match', 'pattern' => '#^https?://[A-Za-z0-9.\-]+(:\d{1,5})?(/[^\s]*)?$#', 'message' => 'Адрес вида https://portal.example.com'],
            ['url', 'validateScheme'],
            ['key_id', 'trim'],
            ['key_id', 'match', 'pattern' => '/^[A-Za-z0-9_\-]{1,16}$/', 'message' => 'Номер ключа: до 16 символов (латиница, цифры).'],
            ['key_id', 'default', 'value' => '1'],
            ['newSecret', 'string', 'min' => 16, 'max' => 200, 'tooShort' => 'Секрет — не короче 16 символов.'],
            [['active', 'allow_insecure'], 'boolean'],
            ['ca_cert', 'trim'],
            ['ca_cert', 'validatePem'],
            ['verify_host', 'boolean'],
            ['timeout_sec', 'integer', 'min' => 3, 'max' => 120],
            ['timeout_sec', 'default', 'value' => 20],
        ];
    }

    /** В поле — один или несколько сертификатов PEM (не закрытый ключ!). */
    public function validatePem(string $attribute): void
    {
        $v = (string) $this->$attribute;
        if ($v === '') {
            return;
        }
        if (stripos($v, 'PRIVATE KEY') !== false) {
            $this->addError($attribute, 'Это закрытый ключ. Нужен только сертификат (публичная часть, -----BEGIN CERTIFICATE-----).');

            return;
        }
        if (preg_match_all('/-----BEGIN CERTIFICATE-----[A-Za-z0-9+\/=\s]+-----END CERTIFICATE-----/', $v) < 1) {
            $this->addError($attribute, 'Вставьте сертификат целиком, вместе со строками -----BEGIN CERTIFICATE----- и -----END CERTIFICATE-----.');

            return;
        }
        if (function_exists('openssl_x509_parse') && @openssl_x509_parse($v) === false) {
            $this->addError($attribute, 'Сертификат не читается: проверьте, что вставлен без искажений.');
        }
    }

    public function validateScheme(string $attribute): void
    {
        if (stripos((string) $this->$attribute, 'http://') === 0 && !(int) $this->allow_insecure) {
            $this->addError($attribute, 'http:// допустим только при включённом «Разрешить http (только разработка)»: данные пациентов должны идти по HTTPS.');
        }
    }

    public function attributeLabels()
    {
        return [
            'url' => 'Адрес портала',
            'key_id' => 'Номер ключа',
            'newSecret' => 'Секрет (HMAC)',
            'active' => 'Связь с порталом включена',
            'allow_insecure' => 'Разрешить http (только разработка)',
            'ca_cert' => 'Сертификат портала (PEM) — для самоподписанного',
            'verify_host' => 'Проверять имя узла в сертификате',
            'timeout_sec' => 'Таймаут запроса, секунд',
        ];
    }

    public function beforeSave($insert)
    {
        if (!parent::beforeSave($insert)) {
            return false;
        }
        if (!SecretBox::isUnset($this->newSecret)) {
            $this->secret = SecretBox::encrypt($this->newSecret);
        }

        return true;
    }

    public function plainSecret(): ?string
    {
        return SecretBox::decrypt($this->secret);
    }

    public static function first(): ?self
    {
        return static::find()->orderBy('id')->one();
    }

    /** Включённое и полностью настроенное подключение или null: пока портала нет, клиника работает без него, очередь не копится. */
    public static function current(): ?self
    {
        // в веб-запросе — один раз (карточка спрашивает на каждое исследование); воркеры читают заново
        $memo = \Yii::$app instanceof \yii\web\Application;
        if ($memo && self::$current !== false) {
            return self::$current;
        }
        $s = static::find()->where(['active' => 1])->orderBy('id')->one();
        $s = $s !== null && $s->secret !== null && $s->secret !== '' ? $s : null;
        if ($memo) {
            self::$current = $s;
        }

        return $s;
    }

    /** @var self|null|false false — ещё не читали */
    private static self|null|false $current = false;

    public function afterSave($insert, $changedAttributes)
    {
        parent::afterSave($insert, $changedAttributes);
        self::$current = false;
    }
}
