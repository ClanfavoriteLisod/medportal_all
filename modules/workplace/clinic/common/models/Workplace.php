<?php
// namespace common\models

declare(strict_types=1);

namespace common\models;

use common\modules\ModuleRegistry;
use Yii;
use yii\db\ActiveRecord;

/**
 * Рабочее место (spec/MODULES.md, раздел 5): экземпляр кабинета сотрудников со своим адресом `/<code>/…` и правом `workplace.<code>`.
 * Что на месте видно и можно делать (разделы меню, вкладки карточки, кнопки), решают права групп доступа, у которых есть это право.
 *
 * @property int $id
 * @property string $code
 * @property string $title
 * @property bool $enabled
 * @property string|null $options JSON: настройки модулей для этого места (AppModule::workplaceSettings()), ключ => значение
 * @property int $created_at
 * @property int $updated_at
 */
class Workplace extends ActiveRecord
{
    /** Адреса, занятые приложением: модули и контроллеры frontend, служебные пути. */
    public const RESERVED = ['medadmin', 'api', 'patientapi', 'site', 'home', 'local-storage', 'storage-local', 'admin', 'debug', 'gii', 'assets', 'css', 'js', 'images', 'live', 'workplace'];

    /** @var array<string,true>|null */
    private $groupPermissionCache;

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
            ['options', 'string'],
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

    /** @return string[] группы доступа (имена ролей), у которых есть право этого места */
    public function groupNames(): array
    {
        $auth = Yii::$app->authManager;
        $p = $this->code ? $auth->getPermission($this->permission()) : null;
        if ($p === null) {
            return [];
        }
        $out = [];
        foreach (AccessGroup::find()->select('name')->column() as $name) {
            $role = $auth->getRole($name);
            if ($role !== null && $auth->hasChild($role, $p)) {
                $out[] = $name;
            }
        }

        return $out;
    }

    /** @return array<string,true> права, которые есть хотя бы у одной группы места */
    public function groupPermissions(): array
    {
        if ($this->groupPermissionCache === null) {
            $this->groupPermissionCache = [];
            foreach ($this->groupNames() as $name) {
                foreach (array_keys(Yii::$app->authManager->getPermissionsByRole($name)) as $perm) {
                    $this->groupPermissionCache[$perm] = true;
                }
            }
        }

        return $this->groupPermissionCache;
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

    /** Используется ли модуль этим местом: у групп места есть хоть одно право модуля (настройки модуля нужны только тогда). */
    /** Область списков этого места (модуль «Списки»): Lists::ids($slot, $w->listScope()). */
    public function listScope(): string
    {
        return 'workplace:' . $this->id;
    }

    public function usesModule(string $moduleId): bool
    {
        $m = ModuleRegistry::get($moduleId);

        return $m !== null && array_intersect_key($m->permissions(), $this->groupPermissions()) !== [];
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
