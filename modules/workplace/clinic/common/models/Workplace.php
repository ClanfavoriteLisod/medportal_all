<?php
// namespace common\models

declare(strict_types=1);

namespace common\models;

use common\modules\ModuleRegistry;
use Yii;
use yii\db\ActiveRecord;

/**
 * Рабочее место (spec/MODULES.md, раздел 5): экземпляр кабинета сотрудников со своим адресом `/<code>/…` и правом `workplace.<code>`.
 *
 * @property int $id
 * @property string $code
 * @property string $title
 * @property bool $enabled
 * @property string|null $sections JSON: ключи разделов меню (ModuleRegistry::sections('workplace')); null — все, [] — ни одного
 * @property string|null $blocks JSON: ключи вкладок карточки (ModuleRegistry::blocks('medadmin.patient')); null — все, [] — ни одной
 * @property string|null $options JSON: настройки модулей для этого места (AppModule::workplaceSettings()), ключ => значение
 * @property int $created_at
 * @property int $updated_at
 */
class Workplace extends ActiveRecord
{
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
            [['sections', 'blocks', 'options'], 'string'],
        ];
    }

    public function attributeLabels(): array
    {
        return ['code' => 'Код (адрес)', 'title' => 'Название', 'enabled' => 'Включено'];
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

    /**
     * Настройка модуля для этого места (AppModule::workplaceSettings()): сохранённое значение или умолчание из описания.
     * Например, `Workplace::option('video.publish_policy')`.
     */
    public function option(string $key)
    {
        $values = $this->optionValues();
        if (array_key_exists($key, $values)) {
            return $values[$key];
        }

        return self::optionSchema()[$key]['default'] ?? null;
    }

    /** @return array<string,mixed> сохранённые настройки модулей */
    public function optionValues(): array
    {
        $v = $this->options !== null && $this->options !== '' ? json_decode($this->options, true) : [];

        return is_array($v) ? $v : [];
    }

    /** @return array<string,array> ключ => описание (с ключом `module`) — настройки рабочих мест всех включённых модулей */
    public static function optionSchema(): array
    {
        $out = [];
        foreach (ModuleRegistry::all() as $id => $m) {
            if (!ModuleRegistry::isEnabled($id)) {
                continue;
            }
            foreach ($m->workplaceSettings() as $key => $def) {
                $out[$key] = $def + ['module' => $id];
            }
        }

        return $out;
    }

    /** Используется ли модуль этим местом: отмечен его раздел меню или вкладка карточки (настройки модуля нужны только тогда). */
    public function usesModule(string $moduleId): bool
    {
        $sections = $this->sectionKeys();
        foreach (ModuleRegistry::sections('workplace') as $key => $s) {
            if ($s['module'] === $moduleId && ($sections === null || in_array($key, $sections, true))) {
                return true;
            }
        }
        $blocks = $this->blockKeys();
        $m = ModuleRegistry::get($moduleId);
        foreach (array_keys($m !== null ? ($m->blocks()['medadmin.patient'] ?? []) : []) as $key) {
            if ($blocks === null || in_array($key, $blocks, true)) {
                return true;
            }
        }

        return false;
    }

    private static function keys(?string $json): ?array
    {
        $list = $json !== null && $json !== '' ? json_decode($json, true) : null;

        return is_array($list) ? array_values(array_map('strval', $list)) : null; // [] — ничего не выбрано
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
