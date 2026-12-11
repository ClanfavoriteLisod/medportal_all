<?php
// namespace common\modules

declare(strict_types=1);

namespace common\modules;

use InvalidArgumentException;

/**
 * Реестр модулей (spec/MODULES.md, раздел 2): список из common/config/modules.php (основа) и app-modules.php (приложение), состояние «включён/выключен»
 * из таблицы system_module (нет строки — включён; нет таблицы, как на портале до перехода, — включены все).
 *
 * Выключенный модуль: его права (`<id>.*`) для всех — false (ViewAsAuthManager), его воркеры простаивают (BaseWorker),
 * его настройки скрыты в backend. Данные не удаляются.
 *
 * Список и схема настроек работают без Yii (settings-schema.php собирается из модулей); состояние — только внутри приложения.
 */
final class ModuleRegistry
{
    /** Таблицы Core: им владелец-модуль не нужен. */
    public const CORE_TABLES = ['user', 'user_profile', 'audit_log', 'auth_assignment', 'auth_item', 'auth_item_child', 'auth_rule', 'migration'];

    /** @var array<string,AppModule>|null */
    private static ?array $modules = null;
    /** @var array<string,bool>|null id => enabled (только строки из system_module) */
    private static ?array $states = null;

    /** Явно заданный каталог конфигов (до старта приложения, когда алиасов ещё нет). */
    public static ?string $configPath = null;

    /**
     * Каталог конфигов приложения (app-modules.php, modules-off.php, app-tables.php); базовый modules.php всегда рядом с классом.
     * Класс не зависит от Yii (схема строится до старта приложения), поэтому порядок такой:
     * явный $configPath → алиас @common/config (если Yii и алиас уже есть) → соседний каталог config (монорепозиторий).
     * Благодаря алиасу класс можно вынести в пакет: файлы конфигов остаются в приложении.
     */
    public static function configDir(): string
    {
        if (self::$configPath !== null) {
            return rtrim(self::$configPath, '/\\');
        }
        if (class_exists('Yii', false)) {
            $alias = \Yii::getAlias('@common', false);
            if (is_string($alias) && is_dir($alias . '/config')) {
                return $alias . '/config';
            }
        }

        return dirname(__DIR__) . '/config';
    }

    /** @return array<string,AppModule> id => модуль: сначала модули основы, затем приложения */
    public static function all(): array
    {
        if (self::$modules === null) {
            $list = [];
            $config = self::configDir();
            $classes = (array) require dirname(__DIR__) . '/config/modules.php'; // основа: лежит рядом с классом (в пакете — в пакете)
            if (is_file($config . '/app-modules.php')) {
                $classes = array_merge($classes, (array) require $config . '/app-modules.php'); // приложение
            }
            foreach ($classes as $class) {
                /** @var AppModule $m */
                $m = new $class();
                if (isset($list[$m->id()])) {
                    throw new InvalidArgumentException("Модуль «{$m->id()}» объявлен дважды.");
                }
                $list[$m->id()] = $m;
            }
            self::$modules = $list;
        }

        return self::$modules;
    }

    public static function get(string $id): ?AppModule
    {
        return self::all()[$id] ?? null;
    }

    /** Модуль включён. Неизвестный id считается включённым (не наш префикс — не наше дело). */
    public static function isEnabled(string $id): bool
    {
        $m = self::get($id);
        if ($m === null || !$m->canDisable()) {
            return true;
        }

        return self::states()[$id] ?? !in_array($id, self::offByDefault(), true);
    }

    /** @var string[]|null */
    private static ?array $off = null;

    /**
     * Модули, выключенные по умолчанию в этом приложении (пока в system_module нет строки): common/config/modules-off.php.
     * Например, на портале — ldap и mail (включить можно командой php yii module/enable <id>).
     *
     * @return string[]
     */
    public static function offByDefault(): array
    {
        if (self::$off === null) {
            $file = self::configDir() . '/modules-off.php';
            self::$off = is_file($file) ? array_values(array_map('strval', (array) require $file)) : [];
        }

        return self::$off;
    }

    /** Модуль, которому принадлежит право (`video.add` → `video`); null — право не модульное (старые accessMedadmin, manageSystem…). */
    public static function moduleOfPermission(string $permission): ?string
    {
        $p = strpos($permission, '.');
        if ($p === false) {
            return null;
        }
        $id = substr($permission, 0, $p);

        return self::get($id) !== null ? $id : null;
    }

    /** Право не отключено выключенным модулем. */
    public static function permissionAllowed(string $permission): bool
    {
        $id = self::moduleOfPermission($permission);

        return $id === null || self::isEnabled($id);
    }

    /**
     * Схема всех настроек из модулей — то, что раньше лежало в settings-schema.php. Каждому описанию добавлен ключ 'module'.
     *
     * @return array<string,array>
     */
    public static function settingsSchema(): array
    {
        $schema = [];
        foreach (self::all() as $id => $m) {
            foreach ($m->settings() as $name => $def) {
                if (isset($schema[$name])) {
                    throw new InvalidArgumentException("Настройка «{$name}» объявлена в двух модулях: {$schema[$name]['module']} и {$id}.");
                }
                $def['module'] = $id;
                $schema[$name] = $def;
            }
        }

        return $schema;
    }

    /** Модуль, которому принадлежит воркер; null — воркер ничей (не выключается). */
    public static function moduleOfWorker(string $worker): ?string
    {
        foreach (self::all() as $id => $m) {
            if (in_array($worker, $m->workers(), true)) {
                return $id;
            }
        }

        return null;
    }

    public static function workerEnabled(string $worker): bool
    {
        $id = self::moduleOfWorker($worker);

        return $id === null || self::isEnabled($id);
    }

    /** @var array<string,array<string,string>>|null [интерфейс => [маршрут => право]] */
    private static $actions;

    /**
     * Право, которое нужно маршруту интерфейса (AppModule::actions): сначала `контроллер/действие`, затем `контроллер/*`.
     * null — маршрут модулями не описан (интерфейс решает сам, обычно общим правом входа).
     */
    public static function actionPermission(string $surface, string $route): ?string
    {
        if (self::$actions === null) {
            self::$actions = [];
            foreach (self::all() as $m) {
                foreach ($m->actions() as $s => $map) {
                    self::$actions[$s] = array_merge(self::$actions[$s] ?? [], $map);
                }
            }
        }
        $map = self::$actions[$surface] ?? [];
        $route = ltrim($route, '/');
        $slash = strpos($route, '/');

        return $map[$route] ?? ($slash !== false ? ($map[substr($route, 0, $slash) . '/*'] ?? null) : null);
    }

    /** Можно ли текущему пользователю действие интерфейса (для кнопок и ссылок): маршрут без права — можно. */
    public static function canRoute(string $surface, string $route): bool
    {
        $p = self::actionPermission($surface, $route);

        return $p === null || \Yii::$app->user->can($p);
    }

    /**
     * Блоки экрана от включённых модулей, по порядку (при равном — по порядку модулей).
     *
     * @return array<string,CardBlock> ключ => блок
     */
    public static function blocks(string $screen): array
    {
        $rows = [];
        $pos = 0;
        foreach (self::all() as $id => $m) {
            if (!self::isEnabled($id)) {
                continue;
            }
            foreach ($m->blocks()[$screen] ?? [] as $key => [$class, $order]) {
                $rows[$key] = [(int) $order, $pos++, $class];
            }
        }
        uasort($rows, static fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

        return array_map(static fn (array $r): CardBlock => new $r[2](), $rows);
    }

    /**
     * Расширения точки от всех модулей (и выключенных — чтобы читающий модуль отличал «нет такого» от «модуль выключен»), в порядке модулей.
     *
     * @return array<string,array{class:class-string,module:string,enabled:bool}> ключ => расширение
     */
    public static function extensions(string $point): array
    {
        $out = [];
        foreach (self::all() as $id => $m) {
            foreach ($m->extensions()[$point] ?? [] as $key => $class) {
                $out[(string) $key] ??= ['class' => $class, 'module' => (string) $id, 'enabled' => self::isEnabled((string) $id)];
            }
        }

        return $out;
    }

    /**
     * Разделы меню экрана от включённых модулей, по порядку.
     *
     * @return array<string,array{label:string,route:string,module:string}> ключ => раздел
     */
    public static function sections(string $screen): array
    {
        $rows = [];
        $pos = 0;
        foreach (self::all() as $id => $m) {
            if (!self::isEnabled($id)) {
                continue;
            }
            foreach ($m->sections()[$screen] ?? [] as $key => [$label, $route, $order]) {
                $rows[$key] = [(int) $order, $pos++, ['label' => (string) $label, 'route' => (string) $route, 'module' => $id]];
            }
        }
        uasort($rows, static fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

        return array_map(static fn (array $r): array => $r[2], $rows);
    }

    /** @return array<string,string> таблица => модуль */
    public static function tableOwners(): array
    {
        $owners = [];
        foreach (self::all() as $id => $m) {
            foreach ($m->tables() as $t) {
                $owners[$t] = $id;
            }
        }
        // таблицы самого приложения (не модульные): common/config/app-tables.php — [таблица => модуль]
        $file = self::configDir() . '/app-tables.php';

        return is_file($file) ? array_merge($owners, (array) require $file) : $owners;
    }

    /** @return string[] включённые модули, которые требуют модуль $id */
    public static function enabledDependents(string $id): array
    {
        $out = [];
        foreach (self::all() as $other => $m) {
            if ($other !== $id && in_array($id, $m->requires(), true) && self::isEnabled($other)) {
                $out[] = $other;
            }
        }

        return $out;
    }

    /** @return string[] выключенные модули, без которых модуль $id не работает */
    public static function disabledRequirements(string $id): array
    {
        $m = self::get($id);
        if ($m === null) {
            return [];
        }

        return array_values(array_filter($m->requires(), static fn (string $r): bool => !self::isEnabled($r)));
    }

    /**
     * Включить или выключить модуль. Выключить нельзя системный модуль и модуль, от которого зависят включённые;
     * включить — пока выключены его зависимости.
     *
     * @throws InvalidArgumentException с понятной причиной
     */
    public static function setEnabled(string $id, bool $enabled, ?int $userId = null): void
    {
        $m = self::get($id) ?? throw new InvalidArgumentException("Нет модуля «{$id}».");
        if (!$enabled && !$m->canDisable()) {
            throw new InvalidArgumentException("Модуль «{$m->title()}» выключить нельзя.");
        }
        if (!$enabled && ($deps = self::enabledDependents($id)) !== []) {
            throw new InvalidArgumentException("Сначала выключите модули, которые от него зависят: " . self::titles($deps) . '.');
        }
        if ($enabled && ($req = self::disabledRequirements($id)) !== []) {
            throw new InvalidArgumentException("Сначала включите модули, без которых он не работает: " . self::titles($req) . '.');
        }
        $was = self::isEnabled($id);
        $db = \Yii::$app->db;
        $row = ['enabled' => $enabled ? 1 : 0, 'updated_by' => $userId, 'updated_at' => time()];
        if ((new \yii\db\Query())->from('{{%system_module}}')->where(['id' => $id])->exists($db)) {
            $db->createCommand()->update('{{%system_module}}', $row, ['id' => $id])->execute();
        } else {
            $db->createCommand()->insert('{{%system_module}}', ['id' => $id] + $row)->execute();
        }
        \common\models\AuditLog::log('system_module', $id, \common\models\AuditLog::ACTION_UPDATE, ['enabled' => [$was, $enabled]]);
        self::$states = null;
        if ($was !== $enabled) { // приложение может подписаться (Event::on(ModuleRegistry::class, EVENT_CHANGED)), напр. сообщить состояние другому приложению
            \yii\base\Event::trigger(self::class, self::EVENT_CHANGED, new ModuleChangedEvent(['module' => $id, 'enabled' => $enabled]));
        }
    }

    /** Модуль включён или выключен (событие класса; ModuleChangedEvent). */
    public const EVENT_CHANGED = 'moduleChanged';

    /** @return string[] ИД включённых модулей (всех: основы и приложения), по порядку */
    public static function enabledIds(): array
    {
        return array_values(array_filter(array_keys(self::all()), static fn ($id): bool => self::isEnabled((string) $id)));
    }

    /** Перечитать состояние (воркеры — в начале каждого прохода, как настройки). */
    public static function refresh(): void
    {
        self::$states = null;
    }

    /** @param string[] $ids */
    public static function titles(array $ids): string
    {
        return implode(', ', array_map(static fn (string $i): string => '«' . (self::get($i)?->title() ?? $i) . '»', $ids));
    }

    /** @return array<string,bool> */
    private static function states(): array
    {
        if (self::$states !== null) {
            return self::$states;
        }
        self::$states = [];
        if (!class_exists('Yii', false) || \Yii::$app === null || !\Yii::$app->has('db')) {
            return self::$states;
        }
        try {
            $rows = (new \yii\db\Query())->select(['id', 'enabled'])->from('{{%system_module}}')->all(\Yii::$app->db);
        } catch (\Throwable $e) {
            // таблицы ещё нет (миграции не выполнены, портал) — все модули включены
            return self::$states;
        }
        foreach ($rows as $r) {
            self::$states[(string) $r['id']] = (bool) $r['enabled'];
        }

        return self::$states;
    }
}
