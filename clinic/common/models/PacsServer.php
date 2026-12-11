<?php

namespace common\models;

use common\components\security\SecretBox;
use common\components\AuditLogBehavior;
use PDO;
use yii\behaviors\TimestampBehavior;
use yii\db\ActiveRecord;
use yii\db\Connection;

/**
 * Подключение к PACS (dcm4chee 2.x или dcm4chee-arc 5.x, только чтение базы). Серверов может быть несколько (на время переезда и дальше); хранится в БД, пароль зашифрован.
 *
 * @property int $id
 * @property string $name
 * @property string $dsn
 * @property string|null $username
 * @property string|null $password зашифрован (SecretBox)
 * @property int $active
 * @property string|null $wado_url только быстрый просмотр
 * @property string|null $web_url адрес DICOMweb (RS) для движка dicomweb, напр. http://pacs:8080/dcm4chee-arc/aets/DCM4CHEE/rs
 * @property string|null $web_user
 * @property string|null $web_password зашифрован (SecretBox)
 * @property string|null $web_token Bearer-токен, зашифрован (SecretBox)
 * @property string|null $dicom_host
 * @property int $dicom_port
 * @property string $dicom_aet AE title PACS
 * @property string $db_schema структура базы PACS: '2' — dcm4chee 2.x, '5' — dcm4chee-arc 5.x
 * @property string $engine чем скачивать исследования с этого сервера: python (C-MOVE на наш приёмник) или dicomweb (WADO-RS)
 * @property int $priority порядок серверов: меньше — раньше (выбор источника, если исследование есть на нескольких)
 * @property int $download_threads сколько скачиваний с этого сервера идёт одновременно (не больше числа его включённых приёмников)
 */
class PacsServer extends ActiveRecord
{
    public const DEFAULT_SPOOL = 'runtime/storage_disk/pacs-download';
    public const DEFAULT_ARCHIVES = 'runtime/storage_disk/pacs-archives';

    /** @var string|null новый пароль из формы (в БД не хранится как есть) */
    public $newPassword;
    /** @var string|null новые пароль и токен DICOMweb из формы */
    public $newWebPassword;
    public $newWebToken;

    /** @var array<string,Connection> подключения к базам PACS на время процесса (ключ — параметры подключения) */
    private static $connections = [];

    /** @var array<string,int> когда подключение использовали в последний раз */
    private static $lastUse = [];

    /** Через сколько секунд простоя подключение к базе PACS переоткрывается: воркеры живут сутками, а PACS перезапускают, и связь рвётся («server has gone away»). */
    private const IDLE_RECONNECT = 3;

    public static function tableName()
    {
        return '{{%pacs_server}}';
    }

    public function behaviors()
    {
        return [
            TimestampBehavior::class,
            ['class' => AuditLogBehavior::class, 'entity' => 'pacs_server', 'maskedAttributes' => ['password', 'web_password', 'web_token']],
        ];
    }

    public function rules()
    {
        return [
            [['dsn'], 'required'],
            ['dsn', 'trim'],
            ['dsn', 'string', 'max' => 255],
            ['dsn', 'match', 'pattern' => '/^(mysql|pgsql):/i', 'message' => 'Строка подключения должна начинаться с драйвера: mysql: …'],
            ['name', 'trim'],
            ['name', 'string', 'max' => 64],
            ['name', 'default', 'value' => 'PACS'],
            ['username', 'string', 'max' => 128],
            ['newPassword', 'string', 'max' => 200],
            [['newWebPassword', 'newWebToken'], 'string', 'max' => 2000],
            ['web_user', 'string', 'max' => 128],
            ['web_url', 'trim'],
            ['web_url', 'url', 'validSchemes' => ['http', 'https'], 'skipOnEmpty' => true],
            ['web_url', 'string', 'max' => 255],
            ['active', 'boolean'],
            [['wado_url', 'dicom_host'], 'trim'],
            ['download_threads', 'integer', 'min' => 1, 'max' => 32],
            ['download_threads', 'default', 'value' => 3],
            ['priority', 'integer'],
            ['db_schema', 'in', 'range' => ['2', '5']],
            ['db_schema', 'default', 'value' => '2'],
            ['engine', 'in', 'range' => ['python', 'dicomweb']],
            ['engine', 'default', 'value' => 'python'],
            ['wado_url', 'url', 'validSchemes' => ['http', 'https'], 'skipOnEmpty' => true],
            ['wado_url', 'string', 'max' => 255],
            ['dicom_host', 'match', 'pattern' => '/^[A-Za-z0-9._\-]+$/', 'message' => 'Адрес — имя или IP без порта и пробелов.', 'skipOnEmpty' => true],
            ['dicom_port', 'integer', 'min' => 1, 'max' => 65535],
            ['dicom_aet', 'match', 'pattern' => '/^[A-Za-z0-9_.\-]{1,16}$/', 'message' => 'AE title: до 16 символов, латиница, цифры, _ . -'],
        ];
    }

    public function attributeLabels()
    {
        return [
            'name' => 'Название',
            'dsn' => 'Строка подключения (DSN)',
            'username' => 'Пользователь PACS (только чтение)',
            'newPassword' => 'Пароль PACS',
            'active' => 'Подключение включено',
            'wado_url' => 'Адрес WADO (только быстрый просмотр)',
            'web_url' => 'Адрес DICOMweb (RS) для скачивания',
            'web_user' => 'Пользователь DICOMweb',
            'newWebPassword' => 'Пароль DICOMweb',
            'newWebToken' => 'Bearer-токен DICOMweb (вместо логина и пароля)',
            'dicom_host' => 'Адрес PACS для DICOM (C-MOVE)',
            'dicom_port' => 'Порт DICOM PACS',
            'dicom_aet' => 'AE title PACS',
            'db_schema' => 'Версия PACS (структура базы)',
            'engine' => 'Чем скачивать исследования с этого сервера',
            'priority' => 'Порядок',
            'download_threads' => 'Одновременных скачиваний с этого сервера',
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
        if (!SecretBox::isUnset($this->newWebPassword)) {
            $this->web_password = SecretBox::encrypt($this->newWebPassword);
        }
        if (!SecretBox::isUnset($this->newWebToken)) {
            $this->web_token = SecretBox::encrypt($this->newWebToken);
        }

        return true;
    }

    /** Корень проекта (там, где лежит yii). */
    public static function projectRoot(): string
    {
        return dirname(\Yii::getAlias('@common'));
    }

    /** Абсолютный путь: пусто — $default, абсолютный — как есть, относительный — от корня проекта. */
    public static function resolvePath(?string $value, string $default): string
    {
        $value = trim((string) $value);
        if ($value === '') {
            $value = $default;
        }

        return $value[0] === '/' ? rtrim($value, '/') : self::projectRoot() . '/' . trim($value, '/');
    }

    /** Каталог, внутри которого создаются папки заданий скачивания (общая настройка pacs.spool_dir; пусто — в проекте). */
    public static function spoolDir(): string
    {
        return self::resolvePath((string) \Yii::$app->settings->get('pacs.spool_dir'), self::DEFAULT_SPOOL);
    }

    /** Каталог готовых архивов исследований (общая настройка pacs.archive_dir; пусто — в проекте). */
    public static function archiveDir(): string
    {
        return self::resolvePath((string) \Yii::$app->settings->get('pacs.archive_dir'), self::DEFAULT_ARCHIVES);
    }

    /** Расшифрованный пароль; null, если не задан. */
    public function plainPassword(): ?string
    {
        return SecretBox::decrypt($this->password);
    }

    /** Расшифрованные пароль и токен DICOMweb; null, если не заданы. */
    public function plainWebPassword(): ?string
    {
        return SecretBox::decrypt($this->web_password);
    }

    public function plainWebToken(): ?string
    {
        return SecretBox::decrypt($this->web_token);
    }

    /** Все серверы по порядку (для списка в backend). @return self[] */
    public static function allOrdered(): array
    {
        return static::find()->orderBy(['priority' => SORT_ASC, 'id' => SORT_ASC])->all();
    }

    /** Включённые серверы по порядку; пусто — PACS не настроен. @return self[] */
    public static function actives(): array
    {
        // в веб-запросе — один раз (поиск исследований спрашивает несколько раз); воркеры читают заново
        if (!\Yii::$app instanceof \yii\web\Application) {
            return static::find()->where(['active' => 1])->orderBy(['priority' => SORT_ASC, 'id' => SORT_ASC])->all();
        }

        return self::$actives ??= static::find()->where(['active' => 1])->orderBy(['priority' => SORT_ASC, 'id' => SORT_ASC])->all();
    }

    /** @var self[]|null */
    private static ?array $actives = null;

    /** Включённый сервер по id; null — нет такого или выключен. */
    public static function activeById(?int $id): ?self
    {
        return $id ? static::find()->where(['id' => $id, 'active' => 1])->one() : null;
    }

    /** Подключение к базе PACS этого сервера (на процесс; запросы только на чтение). */
    public function db(): Connection
    {
        $key = $this->connectionKey();
        if (isset(self::$connections[$key]) && time() - (self::$lastUse[$key] ?? time()) > self::IDLE_RECONNECT) {
            self::$connections[$key]->close(); // долго не использовалось — вдруг порвалось; следующий запрос откроет заново
        }
        self::$lastUse[$key] = time();
        if (!isset(self::$connections[$key])) {
            self::$connections[$key] = new Connection([
                'dsn' => $this->dsn,
                'username' => (string) $this->username,
                'password' => (string) $this->plainPassword(),
                'charset' => 'utf8',
                'enableSchemaCache' => false,
                'attributes' => [PDO::ATTR_TIMEOUT => 5],
            ]);
        }

        return self::$connections[$key];
    }

    /** Закрыть все подключения к базам PACS (конец прохода воркера, конец проверки): без работы с PACS соединений с ним нет. */
    public static function closeAll(): void
    {
        foreach (self::$connections as $c) {
            try {
                $c->close();
            } catch (\Throwable $e) {
                // уже оборвано
            }
        }
    }

    /** Закрыть подключение к базе PACS (после сбоя): следующий запрос откроет новое, а не будет биться в оборванное. */
    public function resetDb(): void
    {
        $key = $this->connectionKey();
        if (isset(self::$connections[$key])) {
            try {
                self::$connections[$key]->close();
            } catch (\Throwable $e) {
                unset(self::$connections[$key]);
            }
        }
    }

    private function connectionKey(): string
    {
        return md5($this->id . '|' . $this->dsn . '|' . $this->username . '|' . $this->password);
    }
}
