<?php
// namespace common\components\handout\tpl

declare(strict_types=1);

namespace common\components\handout\tpl;

use common\modules\ModuleRegistry;
use Yii;
use yii\db\Query;

/**
 * Хранилище конструктора документов пациенту: типы блоков, документы, оформление, версии, картинки.
 *
 * Встроенное лежит файлами в коде (типы блоков — `tpl/blocks/<код>/`, документы — у модуля-владельца, см. TplSource::defaultDocument()),
 * изменённое в backend — строкой в таблице (handout_block_type, handout_document; оформление — handout_document с кодом `_theme`).
 * «Вернуть по умолчанию» удаляет строку. Каждое сохранение пишет версию (handout_version) — её можно вернуть.
 */
final class Tpl
{
    public const LANGS = ['uk' => 'Українська', 'ru' => 'Русский', 'en' => 'English'];
    public const CODES = ['uk' => 'uk-UA', 'ru' => 'ru-RU', 'en' => 'en-US'];
    public const THEME = '_theme';

    /** Оформление по умолчанию: цвета, шрифт, письмо. */
    public const THEME_DEFAULT = [
        'primary' => '#0f9d78', 'primary_dark' => '#0b7a5d', 'text' => '#1b2a26', 'muted' => '#55645f', 'faint' => '#8a9a94',
        'border' => '#cfe3dc', 'soft' => '#eaf7f2', 'warn_bg' => '#fff7e0', 'warn_border' => '#f0d78a',
        'font' => 'Arial, Helvetica, "DejaVu Sans", sans-serif', 'mono' => '"Courier New", "DejaVu Sans Mono", monospace', 'font_size' => '10.5pt',
        'mail_bg' => '#eef1f0', 'mail_card' => '#ffffff', 'mail_width' => '720', 'mail_padding' => '45px 53px', 'mail_font' => 'Arial,Helvetica,sans-serif',
        'brand_text' => 'LISOD', 'brand_color' => '#b5835f',
    ];

    /** Подписи полей оформления (редактор). */
    public const THEME_LABELS = [
        'primary' => ['Основной цвет (линии, номера, рамка пароля)', 'color'], 'primary_dark' => ['Тёмный основной (заголовки блоков, телефоны)', 'color'],
        'text' => ['Цвет текста', 'color'], 'muted' => ['Приглушённый текст (примечания)', 'color'], 'faint' => ['Бледный текст (даты, подписи)', 'color'],
        'border' => ['Рамка блоков', 'color'], 'soft' => ['Светлый фон (пароль)', 'color'], 'warn_bg' => ['Фон предупреждения', 'color'], 'warn_border' => ['Рамка предупреждения', 'color'],
        'font' => ['Шрифт печати и PDF (CSS font-family)', 'text'], 'mono' => ['Моноширинный шрифт (ссылки, пароль)', 'text'], 'font_size' => ['Размер текста печати (например 10.5pt)', 'text'],
        'mail_bg' => ['Письмо: фон вокруг', 'color'], 'mail_card' => ['Письмо: фон карточки', 'color'], 'mail_width' => ['Письмо: ширина карточки, px', 'text'],
        'mail_padding' => ['Письмо: отступы внутри карточки (CSS padding)', 'text'], 'mail_font' => ['Письмо: шрифт', 'text'],
        'brand_text' => ['Надпись вместо логотипа (если логотип не загружен)', 'text'], 'brand_color' => ['Цвет надписи вместо логотипа', 'color'],
    ];

    /** @var array<string,array>|null */
    private static ?array $types = null;

    // ---- источники (документы модулей) ----

    /** @return array<string,TplSource> код документа => источник данных (точка handout.document включённых модулей) */
    public static function sources(): array
    {
        $out = [];
        foreach (ModuleRegistry::extensions(TplSource::POINT) as $key => $ext) {
            if ($ext['enabled'] && is_subclass_of($ext['class'], TplSource::class)) {
                $out[$key] = new $ext['class']();
            }
        }

        return $out;
    }

    /** Источник документа или его варианта (`study.2` → `study`). */
    public static function source(string $code): ?TplSource
    {
        return self::sources()[self::base($code)] ?? null;
    }

    // ---- варианты документа ----

    /** Код документа без варианта: `study.2` → `study`. */
    public static function base(string $code): string
    {
        return explode('.', $code, 2)[0];
    }

    /** @return array<string,string> варианты документа: код => название (основной — первым) */
    public static function variants(string $base): array
    {
        $src = self::source($base);
        if ($src === null) {
            return [];
        }
        $out = [$base => (string) (self::rows('handout_document')[$base]['title'] ?? '') ?: $src->title()];
        foreach (self::rows('handout_document') as $code => $body) {
            if (str_starts_with((string) $code, $base . '.')) {
                $out[(string) $code] = (string) ($body['title'] ?? '') ?: $src->title() . ' (' . substr((string) $code, strlen($base) + 1) . ')';
            }
        }

        return $out;
    }

    /** Новый вариант — копия существующего (или документа по умолчанию). @return string код варианта */
    public static function createVariant(string $from, string $title): string
    {
        $base = self::base($from);
        $n = 2;
        while (isset(self::rows('handout_document')[$base . '.' . $n])) {
            $n++;
        }
        $doc = self::document($from) ?? throw new \InvalidArgumentException('Нет такого документа.');
        unset($doc['customized'], $doc['variant']);
        $doc['title'] = trim($title) !== '' ? trim($title) : self::source($base)->title() . ' — вариант ' . $n;
        self::saveDocument($base . '.' . $n, $doc, 'создан копией «' . (self::variants($base)[$from] ?? $from) . '»');

        return $base . '.' . $n;
    }

    /** Варианты для выбора в настройке модуля (`'options_from' => Tpl::class . '::variantOptions', 'options_arg' => код документа`); '' — основной. */
    public static function variantOptions(string $base): array
    {
        $out = [];
        foreach (self::variants($base) as $code => $title) {
            $out[$code === $base ? '' : $code] = $title . ($code === $base ? ' (основной)' : '');
        }

        return $out;
    }

    /** Какой вариант выбран в настройке модуля; нет такого (удалён) — основной. */
    public static function chosen(string $setting, string $base): string
    {
        $v = Yii::$app->has('settings') && Yii::$app->settings->has($setting) ? (string) Yii::$app->settings->get($setting) : '';

        return $v !== '' && self::base($v) === $base && isset(self::variants($base)[$v]) ? $v : $base;
    }

    /** @return list<string> где вариант выбран: названия настроек модулей */
    public static function usage(string $code): array
    {
        $out = [];
        if (!Yii::$app->has('settings')) {
            return $out;
        }
        foreach (Yii::$app->settings->definitions() as $name => $def) {
            if (($def['options_from'] ?? '') === self::class . '::variantOptions' && ($def['options_arg'] ?? '') === self::base($code)
                && self::chosen($name, self::base($code)) === $code) {
                $out[] = (string) ($def['label'] ?? $name);
            }
        }

        return $out;
    }

    /** Изменилась настройка (SettingsService → settingChanged): выбран другой вариант документа — обновить его копии (страницу инструкции на портале). */
    public static function settingChanged(string $name): void
    {
        $def = Yii::$app->settings->definitions()[$name] ?? [];
        if (($def['options_from'] ?? '') === self::class . '::variantOptions' && self::ready()) {
            self::published('document', (string) ($def['options_arg'] ?? ''));
        }
    }

    // ---- типы блоков ----

    /** Встроенные типы блоков: каталоги tpl/blocks/<код>. @return array<string,array> */
    public static function builtinTypes(): array
    {
        $out = [];
        foreach (glob(__DIR__ . '/blocks/*', GLOB_ONLYDIR) ?: [] as $dir) {
            $code = basename($dir);
            $meta = json_decode((string) file_get_contents($dir . '/block.json'), true) ?: [];
            $read = static fn (string $f): string => is_file($dir . '/' . $f) ? (string) file_get_contents($dir . '/' . $f) : '';
            $out[$code] = self::normType($meta + ['print' => $read('print.twig'), 'mail' => $read('mail.twig'), 'text' => $read('text.twig'), 'css' => $read('style.css')], $code);
        }
        uasort($out, static fn ($a, $b) => [$a['order'], $a['title']] <=> [$b['order'], $b['title']]);

        return $out;
    }

    /** Все типы блоков: встроенные (с правками из БД) и свои. @return array<string,array{code:string,title:string,description:string,container:bool,system:bool,fields:list<array>,print:string,mail:string,text:string,css:string,builtin:bool,customized:bool,order:int}> */
    public static function types(): array
    {
        if (self::$types !== null) {
            return self::$types;
        }
        $out = self::builtinTypes();
        foreach ($out as &$t) {
            $t['builtin'] = true;
            $t['customized'] = false;
        }
        unset($t);
        foreach (self::rows('handout_block_type') as $code => $body) {
            $t = self::normType($body, $code);
            $t['builtin'] = isset($out[$code]);
            $t['customized'] = true;
            if ($t['builtin']) {
                $t['system'] = $out[$code]['system']; // особые блоки (лист, низ листа, рамка письма) остаются особыми
            }
            $out[$code] = $t;
        }

        return self::$types = $out;
    }

    public static function type(string $code): ?array
    {
        return self::types()[$code] ?? null;
    }

    /** Предпросмотр несохранённого типа блока: до forgetTypes() вместо сохранённого действует этот. */
    public static function tryType(string $code, array $body): void
    {
        $types = self::types();
        $types[$code] = self::normType($body, $code) + ['builtin' => $types[$code]['builtin'] ?? false, 'customized' => true];
        self::$types = $types;
    }

    public static function forgetTypes(): void
    {
        self::$types = null;
    }

    public static function saveType(string $code, array $body, string $note = ''): void
    {
        self::store('handout_block_type', 'block', $code, self::normType($body, $code), $note);
        self::$types = null;
    }

    public static function resetType(string $code): void
    {
        self::drop('handout_block_type', 'block', $code);
        self::$types = null;
    }

    /** Поля типа блока приведены к виду: код, подпись, тип, умолчание, варианты, подсказка, переводится ли. */
    public static function normType(array $t, string $code): array
    {
        $fields = [];
        foreach ((array) ($t['fields'] ?? []) as $f) {
            if (!is_array($f) || !is_string($f['key'] ?? null) || preg_match('/^[a-z][a-z0-9_]*$/', $f['key']) !== 1) {
                continue;
            }
            $type = in_array($f['type'] ?? '', TplFields::TYPES, true) ? $f['type'] : 'text';
            $fields[] = ['key' => $f['key'], 'label' => (string) ($f['label'] ?? $f['key']), 'type' => $type, 'default' => $f['default'] ?? TplFields::empty($type),
                'options' => is_array($f['options'] ?? null) ? $f['options'] : [], 'hint' => (string) ($f['hint'] ?? '')];
        }

        return [
            'code' => $code, 'title' => (string) ($t['title'] ?? $code), 'description' => (string) ($t['description'] ?? ''), 'container' => !empty($t['container']),
            'system' => (string) ($t['system'] ?? ''), 'order' => (int) ($t['order'] ?? 100), 'fields' => $fields,
            'print' => (string) ($t['print'] ?? ''), 'mail' => (string) ($t['mail'] ?? ''), 'text' => (string) ($t['text'] ?? ''), 'css' => (string) ($t['css'] ?? ''),
        ];
    }

    // ---- документы ----

    /** Документ: изменённый в backend или по умолчанию от модуля. null — нет такого (или модуль выключен). */
    /** Документ или его вариант (`study.2`): изменённый в backend или по умолчанию от модуля. null — нет такого (модуль выключен, вариант удалён). */
    public static function document(string $code): ?array
    {
        $src = self::source($code);
        if ($src === null) {
            return null;
        }
        $row = self::rows('handout_document')[$code] ?? null;
        $variant = $code !== self::base($code);
        if ($variant && $row === null) {
            return null;
        }

        return self::normDoc($row ?? $src->defaultDocument()) + ['customized' => $row !== null, 'variant' => $variant];
    }

    public static function defaultDocument(string $code): ?array
    {
        $src = self::source($code);

        return $src === null ? null : self::normDoc($src->defaultDocument());
    }

    public static function saveDocument(string $code, array $doc, string $note = ''): void
    {
        self::store('handout_document', 'document', $code, self::normDoc($doc), $note);
    }

    public static function resetDocument(string $code): void
    {
        self::drop('handout_document', 'document', $code);
    }

    /** Документ приведён к виду: тема письма (по языкам), блоки (дерево). */
    public static function normDoc(array $d): array
    {
        $clean = static function (array $blocks) use (&$clean): array {
            $out = [];
            foreach ($blocks as $b) {
                if (!is_array($b) || !is_string($b['type'] ?? null)) {
                    continue;
                }
                $out[] = ['type' => $b['type'], 'if' => trim((string) ($b['if'] ?? '')), 'set' => is_array($b['set'] ?? null) ? $b['set'] : [],
                    'children' => $clean(is_array($b['children'] ?? null) ? $b['children'] : [])] + (isset($b['note']) && is_string($b['note']) && $b['note'] !== '' ? ['note' => $b['note']] : []);
            }

            return $out;
        };

        return ['subject' => is_array($d['subject'] ?? null) || is_string($d['subject'] ?? null) ? $d['subject'] : '', 'blocks' => $clean((array) ($d['blocks'] ?? []))]
            + (is_string($d['title'] ?? null) && trim($d['title']) !== '' ? ['title' => trim($d['title'])] : []);
    }

    // ---- оформление ----

    /** @return array<string,string> */
    public static function theme(): array
    {
        $row = self::rows('handout_document')[self::THEME] ?? [];

        return array_map('strval', array_intersect_key($row, self::THEME_DEFAULT) + self::THEME_DEFAULT) + ['css' => (string) ($row['css'] ?? '')];
    }

    public static function saveTheme(array $theme): void
    {
        $out = [];
        foreach (self::THEME_DEFAULT as $k => $v) {
            $val = trim((string) ($theme[$k] ?? $v));
            $out[$k] = preg_match('/[<>{}]/', $val) === 1 ? $v : $val; // в CSS и атрибуты — без разметки
        }
        $out['css'] = (string) ($theme['css'] ?? '');
        self::store('handout_document', 'theme', self::THEME, $out, '');
    }

    public static function resetTheme(): void
    {
        self::drop('handout_document', 'theme', self::THEME);
    }

    // ---- версии ----

    /** @return list<array{id:int,created_at:int,created_by:?int,note:?string,reset:bool}> последние версии (новые сверху) */
    public static function versions(string $kind, string $code, int $limit = 30): array
    {
        if (!self::ready()) {
            return [];
        }

        return array_map(static fn ($r) => ['id' => (int) $r['id'], 'created_at' => (int) $r['created_at'], 'created_by' => $r['created_by'] !== null ? (int) $r['created_by'] : null, 'note' => $r['note'], 'reset' => $r['body'] === null],
            (new Query())->select(['id', 'created_at', 'created_by', 'note', 'body' => new \yii\db\Expression('CASE WHEN body IS NULL THEN NULL ELSE 1 END')])->from('{{%handout_version}}')
                ->where(['kind' => $kind, 'code' => $code])->orderBy(['id' => SORT_DESC])->limit($limit)->all());
    }

    /** Содержимое версии; null — версия «вернули по умолчанию» (или нет такой). */
    public static function version(int $id, string $kind, string $code): ?array
    {
        $body = (new Query())->select('body')->from('{{%handout_version}}')->where(['id' => $id, 'kind' => $kind, 'code' => $code])->scalar();

        return is_string($body) ? (json_decode($body, true) ?: null) : null;
    }

    // ---- картинки ----

    public static function addAsset(string $name, string $mime, string $data): int
    {
        Yii::$app->db->createCommand()->insert('{{%handout_asset}}', ['name' => mb_substr($name, 0, 255), 'mime' => $mime, 'data' => $data, 'created_at' => time(), 'created_by' => self::userId()])->execute();

        return (int) Yii::$app->db->getLastInsertID();
    }

    /** @return array{name:string,mime:string,data:string}|null */
    public static function asset(int $id): ?array
    {
        static $cache = [];
        if (!array_key_exists($id, $cache)) {
            $cache[$id] = self::ready() ? ((new Query())->select(['name', 'mime', 'data'])->from('{{%handout_asset}}')->where(['id' => $id])->one() ?: null) : null;
        }

        return $cache[$id];
    }

    /** @return list<array{id:int,name:string,mime:string}> */
    public static function assets(): array
    {
        return self::ready() ? array_map(static fn ($r) => ['id' => (int) $r['id'], 'name' => $r['name'], 'mime' => $r['mime']],
            (new Query())->select(['id', 'name', 'mime'])->from('{{%handout_asset}}')->orderBy(['id' => SORT_DESC])->all()) : [];
    }

    // ---- служебное ----

    /** Таблицы есть (миграция выполнена). */
    public static function ready(): bool
    {
        static $ok = null;

        return $ok ??= Yii::$app->db->getTableSchema('{{%handout_version}}') !== null;
    }

    /** @var array<string,array<string,array>> таблица => код => содержимое (в пределах запроса; сбрасывается при записи) */
    private static array $rows = [];

    /** @return array<string,array> код => содержимое */
    private static function rows(string $table): array
    {
        if (!self::ready()) {
            return [];
        }

        return self::$rows[$table] ??= array_map(static fn ($b) => json_decode((string) $b, true) ?: [], (new Query())->select(['body', 'code'])->from('{{%' . $table . '}}')->indexBy('code')->column());
    }

    private static function store(string $table, string $kind, string $code, array $body, string $note): void
    {
        $json = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $db = Yii::$app->db;
        $db->createCommand()->upsert('{{%' . $table . '}}', ['code' => $code, 'body' => $json, 'updated_at' => time(), 'updated_by' => self::userId()], ['body' => $json, 'updated_at' => time(), 'updated_by' => self::userId()])->execute();
        $db->createCommand()->insert('{{%handout_version}}', ['kind' => $kind, 'code' => $code, 'body' => $json, 'note' => $note !== '' ? mb_substr($note, 0, 255) : null, 'created_at' => time(), 'created_by' => self::userId()])->execute();
        self::forget($table);
        self::published($kind, $code);
    }

    private static function drop(string $table, string $kind, string $code): void
    {
        $db = Yii::$app->db;
        $db->createCommand()->delete('{{%' . $table . '}}', ['code' => $code])->execute();
        $db->createCommand()->insert('{{%handout_version}}', ['kind' => $kind, 'code' => $code, 'body' => null, 'note' => 'возвращено по умолчанию', 'created_at' => time(), 'created_by' => self::userId()])->execute();
        self::forget($table);
        self::published($kind, $code);
    }

    /** Обновить копии документов (TplPublisher): после документа — его, после типа блока или оформления — всех. Сбой копии сохранение не отменяет. */
    public static function published(string $kind, string $code): void
    {
        foreach (self::sources() as $c => $src) {
            if ($src instanceof TplPublisher && ($kind !== 'document' || $c === self::base($code))) {
                try {
                    $src->publish();
                } catch (\Throwable $e) {
                    Yii::warning('Документ «' . $c . '»: копия не обновлена: ' . $e->getMessage(), 'handout');
                }
            }
        }
    }

    private static function forget(string $table): void
    {
        unset(self::$rows[$table]);
        self::$types = null;
    }

    private static function userId(): ?int
    {
        return Yii::$app->has('user') && !Yii::$app->user->isGuest ? (int) Yii::$app->user->id : null;
    }
}
