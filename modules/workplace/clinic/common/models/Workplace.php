<?php
// namespace common\models

declare(strict_types=1);

namespace common\models;

use Yii;
use yii\db\ActiveRecord;

/**
 * Рабочее место (spec/MODULES.md, раздел 5): экземпляр кабинета сотрудников со своим адресом `/<code>/…` и правом `workplace.<code>`.
 *
 * @property int $id
 * @property string $code
 * @property string $title
 * @property bool $enabled
 * @property string $scope own | all
 * @property string|null $sections JSON: ключи разделов меню (ModuleRegistry::sections('workplace')); пусто — все
 * @property string|null $blocks JSON: ключи вкладок карточки (ModuleRegistry::blocks('medadmin.patient')); пусто — все
 * @property string $publish_policy self | peer | medadmin
 * @property string|null $title_presets частые названия процедур, по одному в строке
 * @property int $created_at
 * @property int $updated_at
 */
class Workplace extends ActiveRecord
{
    public const SCOPES = ['own' => 'Только данные этого рабочего места', 'all' => 'Все пациенты и материалы'];
    public const POLICIES = ['self' => 'Врач публикует сам', 'peer' => 'Публикует другой сотрудник этого рабочего места', 'medadmin' => 'Публикует мед.администратор'];

    /** Адреса, занятые приложением: модули и контроллеры frontend, служебные пути. */
    public const RESERVED = ['medadmin', 'api', 'patientapi', 'site', 'home', 'local-storage', 'storage-local', 'admin', 'debug', 'gii', 'assets', 'css', 'js', 'images', 'live', 'workplace'];

    /** @var array<string,self>|null включённые рабочие места по коду (на запрос) */
    private static $enabledCache;

    public static function tableName(): string
    {
        return '{{%workplace}}';
    }

    public function behaviors(): array
    {
        return [\yii\behaviors\TimestampBehavior::class];
    }

    public function rules(): array
    {
        return [
            [['code', 'title'], 'required'],
            ['code', 'match', 'pattern' => '/^[a-z][a-z0-9-]{1,30}[a-z0-9]$/', 'message' => 'Код: латиница в нижнем регистре, цифры и «-», 3–32 знака; это адрес (/код/…) и имя права.'],
            ['code', 'in', 'range' => self::RESERVED, 'not' => true, 'message' => 'Код «{value}» занят приложением.'],
            ['code', 'unique'],
            ['title', 'string', 'max' => 128],
            ['enabled', 'boolean'],
            ['scope', 'in', 'range' => array_keys(self::SCOPES)],
            ['publish_policy', 'in', 'range' => array_keys(self::POLICIES)],
            [['sections', 'blocks', 'title_presets'], 'string'],
        ];
    }

    public function attributeLabels(): array
    {
        return ['code' => 'Код (адрес)', 'title' => 'Название', 'enabled' => 'Включено', 'scope' => 'Область данных', 'publish_policy' => 'Публикация видео', 'title_presets' => 'Частые названия процедур'];
    }

    /** Право доступа к рабочему месту. */
    public function permission(): string
    {
        return 'workplace.' . $this->code;
    }

    /** @return string[]|null ключи разделов меню; null — все */
    public function sectionKeys(): ?array
    {
        return self::keys($this->sections);
    }

    /** @return string[]|null ключи вкладок карточки; null — все */
    public function blockKeys(): ?array
    {
        return self::keys($this->blocks);
    }

    /** @return string[] */
    public function presets(): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/\R/', (string) $this->title_presets) ?: [])));
    }

    private static function keys(?string $json): ?array
    {
        $list = $json !== null && $json !== '' ? json_decode($json, true) : null;

        return is_array($list) && $list !== [] ? array_values(array_map('strval', $list)) : null;
    }

    /** @return array<string,self> включённые рабочие места; нет таблицы (миграции не выполнены) — пусто */
    public static function enabledAll(): array
    {
        if (self::$enabledCache === null) {
            try {
                self::$enabledCache = Yii::$app->db->getTableSchema(self::tableName(), true) === null ? []
                    : self::find()->where(['enabled' => true])->orderBy(['title' => SORT_ASC])->indexBy('code')->all();
            } catch (\Throwable $e) {
                Yii::warning('Рабочие места не прочитаны: ' . $e->getMessage(), 'workplace');
                self::$enabledCache = [];
            }
        }

        return self::$enabledCache;
    }

    public static function byCode(string $code): ?self
    {
        return self::enabledAll()[$code] ?? null;
    }
}
