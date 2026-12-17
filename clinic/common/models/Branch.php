<?php

namespace common\models;

use common\components\AuditLogBehavior;
use common\components\mis\MisTypes;
use common\components\security\SecretBox;
use yii\db\ActiveRecord;

/**
 * Подразделение (А-21): главная клиника и любое число филиалов. Добавляются и редактируются в backend
 * (Система → Подразделения); в коде и конфигурации подразделений нет. Подключение к МИС хранится здесь же,
 * пароль — зашифрованным (SecretBox).
 *
 * @property int $id
 * @property string $name
 * @property int $is_main главная клиника (у неё приоритет профиля пациента)
 * @property int|null $archive_of архивная МИС: подразделение, чья это прежняя МИС (spec/MIS-ARCHIVE.md); карточки — только связь по MOID, на профиль не влияют
 * @property string $moid_prefix приставка MOID в этом подразделении: в МИС номер уже с ней (BK65432), здесь — чтобы узнавать филиал по MOID (у главной клиники обычно пусто)
 * @property string $moid_external_suffix хвост Patient ID в PACS для исследований, сделанных не у нас (MOID + «-P»); задан только у главной клиники
 * @property string $mis_type none | doctoreleks | aria
 * @property string|null $mis_dsn строка подключения PDO (dblib:…, odbc:…)
 * @property string|null $mis_username
 * @property string|null $mis_password зашифровано; читать через misPassword()
 * @property string $mis_charset кодировка источника (CharsetFix)
 * @property int $import_enabled
 * @property int $active
 */
class Branch extends ActiveRecord
{
    /** @var string|null новый пароль МИС из формы; пустой — пароль не менять */
    public $newPassword;

    public static function tableName()
    {
        return '{{%branch}}';
    }

    public function behaviors()
    {
        return [
            [
                'class' => AuditLogBehavior::class,
                'entity' => 'branch',
                'maskedAttributes' => ['mis_password'],
            ],
        ];
    }

    public function rules()
    {
        return [
            [['name'], 'trim'],
            [['name'], 'required'],
            [['name'], 'string', 'max' => 128],
            [['is_main', 'active', 'import_enabled'], 'boolean'],
            ['moid_prefix', 'trim'],
            ['moid_prefix', 'string', 'max' => 16],
            ['moid_prefix', 'default', 'value' => ''],
            ['moid_external_suffix', 'trim'],
            ['moid_external_suffix', 'string', 'max' => 16],
            ['moid_external_suffix', 'default', 'value' => ''],
            ['mis_type', 'in', 'range' => array_keys(MisTypes::labels())],
            [['mis_dsn', 'mis_username'], 'trim'],
            // обязателен только когда выбран тип МИС; условие дублируется для проверки в браузере (whenClient), иначе форма требует DSN всегда
            ['mis_dsn', 'required', 'when' => fn () => $this->mis_type !== MisTypes::NONE,
                'whenClient' => "function () { return document.getElementById('branch-mis_type').value !== 'none'; }",
                'message' => 'Укажите строку подключения к МИС.'],
            ['mis_dsn', 'string', 'max' => 255],
            ['mis_dsn', 'match', 'pattern' => '/^(dblib|odbc|sqlsrv|mysql|pgsql|sybase):/i', 'message' => 'Строка подключения должна начинаться с драйвера: dblib:, odbc: …'],
            ['mis_username', 'string', 'max' => 128],
            ['newPassword', 'string', 'max' => 200],
            ['mis_charset', 'in', 'range' => array_keys(MisTypes::charsets())],
            ['is_main', 'validateSingleMain'],
            ['archive_of', 'default', 'value' => null],
            ['archive_of', 'integer'],
            ['archive_of', 'validateArchiveOf'],
        ];
    }

    public function attributeLabels()
    {
        return [
            'name' => 'Название',
            'is_main' => 'Главная клиника',
            'moid_prefix' => 'Приставка MOID',
            'moid_external_suffix' => 'Суффикс исследований других клиник',
            'mis_type' => 'Тип МИС',
            'mis_dsn' => 'Строка подключения (DSN)',
            'mis_username' => 'Пользователь МИС (только чтение)',
            'newPassword' => 'Пароль МИС',
            'mis_charset' => 'Кодировка источника',
            'import_enabled' => 'Импорт карточек включён',
            'active' => 'Подразделение активно',
            'archive_of' => 'Прежняя МИС подразделения',
        ];
    }

    /** Архивная МИС: ссылается на рабочее подразделение (не на себя и не на другую архивную), сама не главная. */
    public function validateArchiveOf(string $attribute): void
    {
        if ($this->archive_of === null) {
            return;
        }
        $owner = static::findOne((int) $this->archive_of);
        if ($owner === null || (int) $owner->id === (int) $this->id || $owner->archive_of !== null) {
            $this->addError($attribute, 'Выберите рабочее подразделение (не архивную МИС и не это же).');
        }
        if ($this->is_main) {
            $this->addError($attribute, 'Архивная МИС не может быть главной клиникой.');
        }
        if (!$this->isNewRecord && static::find()->where(['archive_of' => $this->id])->exists()) {
            $this->addError($attribute, 'У этого подразделения есть своя архивная МИС: оно само архивным быть не может.');
        }
    }

    public function isArchive(): bool
    {
        return $this->archive_of !== null;
    }

    /** Подзапрос id архивных МИС (для условий «карточка не из архива»: PatientMisCard::current()). */
    public static function archiveIdsQuery(): \yii\db\Query
    {
        return (new \yii\db\Query())->select('id')->from(static::tableName())->where(['not', ['archive_of' => null]]);
    }

    /** @return self[] архивные МИС подразделения $id (или все, если null) */
    public static function archives(?int $id = null): array
    {
        return static::find()->where($id === null ? ['not', ['archive_of' => null]] : ['archive_of' => $id])->orderBy('id')->all();
    }

    public function validateSingleMain(string $attribute): void
    {
        if (!$this->is_main) {
            return;
        }
        $query = static::find()->where(['is_main' => 1]);
        if (!$this->isNewRecord) {
            $query->andWhere(['<>', 'id', $this->id]);
        }
        if ($query->exists()) {
            $this->addError($attribute, 'Главная клиника уже есть. Сначала снимите отметку у неё.');
        }
    }

    public function beforeSave($insert)
    {
        if (!parent::beforeSave($insert)) {
            return false;
        }
        if (!SecretBox::isUnset($this->newPassword)) {
            $this->mis_password = SecretBox::encrypt($this->newPassword);
        }

        return true;
    }

    /** Расшифрованный пароль подключения к МИС; null, если не задан. */
    public function misPassword(): ?string
    {
        return SecretBox::decrypt($this->mis_password);
    }

    /** Подключение к МИС настроено полностью. */
    public function hasMisSource(): bool
    {
        return $this->mis_type !== MisTypes::NONE && $this->mis_type !== '' && $this->mis_dsn !== null && $this->mis_dsn !== '';
    }

    public function getMisTypeLabel(): string
    {
        return MisTypes::labels()[$this->mis_type] ?? $this->mis_type;
    }

    /** Активная главная клиника или null (пока не добавлена). */
    public static function main(): ?self
    {
        return static::find()->where(['is_main' => 1, 'active' => 1])->one();
    }

    /** @return self[] активные рабочие подразделения в порядке id (архивные МИС — Branch::archives(), в списках выбора их нет) */
    public static function allActive(): array
    {
        return static::find()->where(['active' => 1, 'archive_of' => null])->orderBy('id')->all();
    }

    /** @return int[] id главных клиник (приоритет профиля пациента) */
    public static function mainIds(): array
    {
        // Вызывается для каждого пациента в списке (порядок карточек): читаем один раз за запрос/процесс, а не по запросу к БД на строку
        if (self::$mainIdsCache === null) {
            self::$mainIdsCache = array_map('intval', static::find()->select('id')->where(['is_main' => 1, 'archive_of' => null])->column());
        }

        return self::$mainIdsCache;
    }

    /** @var int[]|null */
    private static $mainIdsCache;

    /** Сбросить запомненные id главных клиник (после изменения подразделения; в долгих процессах — воркерах — тоже). */
    public static function resetMainIdsCache(): void
    {
        self::$mainIdsCache = null;
    }

    public function afterSave($insert, $changedAttributes)
    {
        parent::afterSave($insert, $changedAttributes);
        self::$mainIdsCache = null;
    }

    public function afterDelete()
    {
        parent::afterDelete();
        self::$mainIdsCache = null;
    }
}
