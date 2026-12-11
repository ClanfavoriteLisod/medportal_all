<?php

namespace common\components\settings;

use common\models\AuditLog;
use common\models\Setting;
use InvalidArgumentException;
use Yii;
use yii\base\Component;

/**
 * Системные настройки: значения по умолчанию из common/config/settings-schema.php,
 * изменённые — из таблицы setting. Подключается компонентом `settings`:
 *
 *   Yii::$app->settings->get('pacs.download_timeout_min');     // 30
 *   Yii::$app->settings->set('sms.enabled', true);             // с записью в журнал аудита
 *
 * Читает БД не чаще одного раза за запрос (для долгоживущих воркеров — reload()).
 */
class SettingsService extends Component
{
    /** @var string файл схемы настроек */
    /** Значение настройки изменилось: SettingChangedEvent (set, reset). */
    public const EVENT_CHANGED = 'settingChanged';

    public $schemaFile = '@core-pkg/common/config/settings-schema.php';

    /** @var string|null ограничить схему настроек проектом (clinic | portal); null — все */
    public $project;

    /** @var array<string,array>|null */
    private $schema;

    /** @var array<string,string|null>|null значения из БД */
    private $stored;

    /** @return array<string,array> ключ => описание (с учётом $project) */
    public function definitions(): array
    {
        if ($this->schema === null) {
            $all = require Yii::getAlias($this->schemaFile);
            $this->schema = [];
            foreach ($all as $name => $def) {
                // клиника — единственное место, где задаются настройки: ей видны и настройки портала (они передаются порталу)
                $projects = $def['projects'] ?? [];
                if ($this->project === null || in_array($this->project, $projects, true) || ($this->project === 'clinic' && in_array('portal', $projects, true))) {
                    $this->schema[$name] = $def;
                }
            }
        }

        return $this->schema;
    }

    public function has(string $name): bool
    {
        return isset($this->definitions()[$name]);
    }

    /** Текущее значение (с приведением к типу). Неизвестный ключ — исключение: опечатка не должна молча дать null. */
    public function get(string $name)
    {
        $def = $this->definition($name);
        $stored = $this->storedValues();

        if (!array_key_exists($name, $stored) || $stored[$name] === null) {
            return $def['default'];
        }
        try {
            return $this->cast($def, $stored[$name]);
        } catch (InvalidArgumentException $e) {
            if ($def['type'] === 'enum') {
                return $def['default']; // значение убрано из списка допустимых (вариант удалён из проекта): действует умолчание, а не сбой
            }
            throw $e;
        }
    }

    /** @return array<string,mixed> все настройки: ключ => текущее значение */
    public function all(): array
    {
        $result = [];
        foreach (array_keys($this->definitions()) as $name) {
            $result[$name] = $this->get($name);
        }

        return $result;
    }

    /** Значение изменено относительно умолчания (есть запись в БД)? */
    public function isCustomized(string $name): bool
    {
        $this->definition($name);

        return array_key_exists($name, $this->storedValues());
    }

    /**
     * Сохранить значение. Проверяет тип; пишет событие в журнал аудита.
     *
     * @param mixed $value
     */
    public function set(string $name, $value): void
    {
        $def = $this->definition($name);
        $normalized = $this->normalize($def, $value);
        $old = $this->get($name);

        $row = Setting::findOne($name) ?? new Setting(['name' => $name]);
        $row->value = $this->serialize($def, $normalized);
        $row->updated_at = date('Y-m-d H:i:s');
        $row->updated_by = (Yii::$app->has('user') && !Yii::$app->user->isGuest) ? Yii::$app->user->id : null;
        $row->save(false);

        $this->stored = null;
        if ($old !== $normalized) {
            AuditLog::log('setting', $name, AuditLog::ACTION_UPDATE, ['value' => [$old, $normalized]]);
            $this->changed($name);
        }
    }

    /** Вернуть умолчание (удалить запись из БД). */
    public function reset(string $name): void
    {
        $this->definition($name);
        $old = $this->get($name);
        Setting::deleteAll(['name' => $name]);
        $this->stored = null;
        $new = $this->get($name);
        if ($old !== $new) {
            AuditLog::log('setting', $name, AuditLog::ACTION_UPDATE, ['value' => [$old, $new]]);
            $this->changed($name);
        }
    }

    /**
     * Событие «настройка изменилась» (SettingChangedEvent): приложение подписывается в конфиге компонента
     * (`'on settingChanged' => …`; в клинике — передача настроек порталу, PortalPublisher).
     */
    private function changed(string $name): void
    {
        $this->trigger(self::EVENT_CHANGED, new SettingChangedEvent(['setting' => $name]));
    }

    /** Сбросить кеш значений — для воркеров, которые живут часами и должны подхватывать правки. */
    public function reload(): void
    {
        $this->stored = null;
    }

    /** @return array */
    private function definition(string $name): array
    {
        $defs = $this->definitions();
        if (!isset($defs[$name])) {
            throw new InvalidArgumentException("Неизвестная настройка: {$name}");
        }

        return $defs[$name];
    }

    /** @return array<string,string|null> */
    private function storedValues(): array
    {
        if ($this->stored === null) {
            $this->stored = [];
            foreach (Setting::find()->select(['name', 'value'])->asArray()->all() as $row) {
                $this->stored[$row['name']] = $row['value'];
            }
        }

        return $this->stored;
    }

    /** Значение из БД (строка) -> тип настройки. */
    private function cast(array $def, string $raw)
    {
        switch ($def['type']) {
            case 'int':
                return (int) $raw;
            case 'bool':
                return $raw === '1';
            default:
                return $raw;
        }
    }

    /** Введённое значение -> нормализованное с проверкой. */
    private function normalize(array $def, $value)
    {
        switch ($def['type']) {
            case 'int':
                if (!is_int($value) && !(is_string($value) && preg_match('/^-?\d+$/', trim($value)))) {
                    throw new InvalidArgumentException('Ожидается целое число.');
                }
                $value = (int) $value;
                if ($value < 0) {
                    throw new InvalidArgumentException('Число не может быть отрицательным.');
                }
                if (isset($def['min']) && $value < (int) $def['min']) {
                    throw new InvalidArgumentException('Не меньше ' . (int) $def['min'] . '.');
                }
                if (isset($def['max']) && $value > (int) $def['max']) {
                    throw new InvalidArgumentException('Не больше ' . (int) $def['max'] . '.');
                }

                return $value;
            case 'bool':
                if (is_bool($value)) {
                    return $value;
                }
                $text = strtolower(trim((string) $value));
                if (in_array($text, ['1', 'true', 'yes', 'on', 'да'], true)) {
                    return true;
                }
                if (in_array($text, ['0', 'false', 'no', 'off', 'нет', ''], true)) {
                    return false;
                }
                throw new InvalidArgumentException('Ожидается да/нет.');
            case 'enum':
                $value = (string) $value;
                if (!isset($def['options'][$value])) {
                    throw new InvalidArgumentException('Допустимые значения: ' . implode(', ', array_keys($def['options'])));
                }

                return $value;
            default:
                $value = trim(str_replace("\r\n", "\n", (string) $value));
                if ($def['type'] === 'text' && mb_strlen($value) > (int) ($def['max'] ?? 8000)) {
                    throw new InvalidArgumentException('Не больше ' . (int) ($def['max'] ?? 8000) . ' символов.');
                }
                if (isset($def['pattern']) && $value !== '' && preg_match($def['pattern'], $value) !== 1) {
                    throw new InvalidArgumentException($def['patternHint'] ?? 'Недопустимое значение.');
                }

                return $value;
        }
    }

    private function serialize(array $def, $normalized): string
    {
        return $def['type'] === 'bool' ? ($normalized ? '1' : '0') : (string) $normalized;
    }
}
