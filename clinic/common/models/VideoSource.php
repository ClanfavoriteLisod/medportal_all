<?php
// namespace common\models

declare(strict_types=1);

namespace common\models;

use Medportal\Core\Modules\ModuleRegistry;
use Yii;
use yii\db\ActiveRecord;
use yii\db\Query;
use Medportal\Netshare\Models\NetShare;

/**
 * Источник видео процедур (spec/MODULES.md, 7.1): общая папка кабинета (`\\server\205\RECORD`) — сетевой диск модуля основы
 * «Сетевые диски» (+ подпапка) или любая папка на сервере клиники. Ведёт IT: backend → Модули → Видео процедур. Путь к файлам — path().
 *
 * @property int $id
 * @property string $title
 * @property int|null $netshare_id сетевой диск; null — папка на сервере (mount_path)
 * @property string $subdir подпапка на сетевом диске ('' — корень диска)
 * @property string $share_path путь на файловом сервере — для людей (только у «папки на сервере»)
 * @property string|null $mount_path папка на сервере (если не сетевой диск)
 * @property string $extensions расширения файлов записей через запятую
 * @property int $min_age_minutes файл моложе — ещё пишется, выбрать нельзя
 * @property string|null $name_patterns регулярные выражения (по одному в строке): время записи из пути файла
 * @property bool $enabled
 * @property string $publish_policy кто публикует записи этого источника: self (врач сам) | peer (коллега из групп источника) | medadmin
 * @property int|null $checked_at
 * @property bool|null $check_ok
 * @property string|null $check_message
 * @property int $created_at
 * @property int $updated_at
 */
class VideoSource extends ActiveRecord
{
    /** Где можно подключать общие папки: только эти каталоги (не системные). */
    public const MOUNT_ROOTS = ['/mnt/', '/media/', '/srv/'];

    /** Время записи из имени у плат захвата: папка `SDI20261201_125041_…`, файл `REC-SDI-20261201125041…`. */
    public const DEFAULT_PATTERNS = "SDI(\\d{8})_(\\d{6})\nREC-SDI-(\\d{14})";

    public const LOCATION_DISK = 'disk';
    public const LOCATION_FOLDER = 'folder';

    public const POLICIES = ['self' => 'врач сам, сразу после подготовки', 'peer' => 'коллега из групп этого источника', 'medadmin' => 'мед.администраторы'];

    /** @var int[]|null группы доступа для формы (пусто — все с правом «Додати відео») */
    public $groupIdsInput;

    /** @var string|null где файлы (форма): disk | folder */
    public $location;

    public static function tableName(): string
    {
        return '{{%video_source}}';
    }

    public function behaviors(): array
    {
        return [\yii\behaviors\TimestampBehavior::class];
    }

    public function rules(): array
    {
        return [
            [['title', 'mount_path', 'share_path', 'subdir'], 'trim'],
            ['title', 'required'],
            ['title', 'string', 'max' => 128],
            ['location', 'default', 'value' => fn () => $this->locationNow()],
            ['location', 'in', 'range' => [self::LOCATION_DISK, self::LOCATION_FOLDER]],
            // сетевой диск + подпапка
            ['netshare_id', 'required', 'when' => fn () => $this->location === self::LOCATION_DISK, 'whenClient' => self::whenClient(self::LOCATION_DISK), 'message' => 'Выберите сетевой диск.'],
            ['netshare_id', 'exist', 'targetClass' => NetShare::class, 'targetAttribute' => 'id', 'when' => fn () => $this->location === self::LOCATION_DISK],
            ['subdir', 'filter', 'filter' => static fn ($v) => trim(str_replace('\\', '/', (string) $v), '/')],
            ['subdir', 'string', 'max' => 255],
            ['subdir', 'match', 'enableClientValidation' => false, 'pattern' => '#^([^/\0]+(/[^/\0]+)*)?$#u', 'message' => 'Подпапка: путь внутри диска, например RECORD или 2026/RECORD.'],
            ['subdir', 'validateSubdir'],
            // папка на сервере
            // в браузере — только для выбранного варианта: поле другого варианта скрыто и пустое (иначе форма не отправляется)
            ['mount_path', 'required', 'when' => fn () => $this->location === self::LOCATION_FOLDER, 'whenClient' => self::whenClient(self::LOCATION_FOLDER)],
            ['share_path', 'string', 'max' => 255],
            ['mount_path', 'string', 'max' => 255],
            ['mount_path', 'filter', 'filter' => static fn ($v) => rtrim((string) $v, '/')],
            ['mount_path', 'validateMountPath', 'when' => fn () => $this->location === self::LOCATION_FOLDER],
            ['extensions', 'filter', 'filter' => static fn ($v) => implode(',', self::splitExtensions((string) $v))],
            ['extensions', 'required', 'message' => 'Укажите расширения файлов записей.'],
            ['min_age_minutes', 'integer', 'min' => 0, 'max' => 1440],
            ['name_patterns', 'string'],
            ['name_patterns', 'validatePatterns'],
            ['enabled', 'boolean'],
            ['groupIdsInput', 'each', 'rule' => ['integer']],
            ['publish_policy', 'default', 'value' => 'self'],
            ['publish_policy', 'in', 'range' => array_keys(self::POLICIES)],
        ];
    }

    public function attributeLabels(): array
    {
        return [
            'title' => 'Название',
            'location' => 'Где файлы',
            'netshare_id' => 'Сетевой диск',
            'subdir' => 'Подпапка на диске',
            'share_path' => 'Общая папка на файловом сервере',
            'mount_path' => 'Папка на сервере клиники',
            'extensions' => 'Расширения файлов',
            'min_age_minutes' => 'Не брать файлы моложе, минут',
            'name_patterns' => 'Время записи из имени (регулярные выражения)',
            'enabled' => 'Включён',
            'groupIdsInput' => 'Группы доступа',
            'publish_policy' => 'Кто публикует видео пациенту',
        ];
    }

    public function validateMountPath(string $attribute): void
    {
        $p = (string) $this->$attribute;
        if (!preg_match('#^/[A-Za-z0-9._/-]+$#', $p) || str_contains($p, '..') || str_contains($p, '//')) {
            $this->addError($attribute, 'Путь на сервере: абсолютный, латиница, цифры, «-», «_», «.», без «..».');
        } elseif (!array_filter(self::MOUNT_ROOTS, static fn ($root) => str_starts_with($p . '/', $root) && strlen($p) > strlen($root))) {
            $this->addError($attribute, 'Папка должна быть внутри ' . implode(', ', self::MOUNT_ROOTS) . ' (например, /mnt/video/205).');
        }
    }

    /** Условие для проверки в браузере: выбран вариант «Где файлы» (форма video-source/form). */
    private static function whenClient(string $location): string
    {
        return "function () { var c = document.querySelector('#vs-location input:checked'); return !!c && c.value === '" . $location . "'; }";
    }

    public function validateSubdir(string $attribute): void
    {
        if (in_array('..', explode('/', (string) $this->$attribute), true)) {
            $this->addError($attribute, 'Подпапка без «..».');
        }
    }

    public function beforeSave($insert): bool
    {
        if (!parent::beforeSave($insert)) {
            return false;
        }
        // одно из двух: сетевой диск (+ подпапка) или папка на сервере
        if ($this->location === self::LOCATION_DISK) {
            $this->mount_path = null;
            $this->share_path = '';
        } elseif ($this->location === self::LOCATION_FOLDER) {
            $this->netshare_id = null;
            $this->subdir = '';
        }

        return true;
    }

    /** disk | folder — как источник устроен сейчас. */
    public function locationNow(): string
    {
        return $this->netshare_id !== null || ($this->isNewRecord && (string) $this->mount_path === '' && self::disksAvailable())
            ? self::LOCATION_DISK : self::LOCATION_FOLDER;
    }

    /** Модуль «Сетевые диски» включён (у источника можно выбрать диск). */
    public static function disksAvailable(): bool
    {
        return ModuleRegistry::isEnabled('netshare');
    }

    public function getNetshare(): \yii\db\ActiveQuery
    {
        return $this->hasOne(NetShare::class, ['id' => 'netshare_id']);
    }

    /** Папка с записями на сервере клиники: диск + подпапка или папка на сервере. */
    public function path(): string
    {
        if ($this->netshare_id !== null) {
            $d = $this->netshare;

            return $d === null ? '' : $d->mountPoint() . ($this->subdir !== '' ? '/' . $this->subdir : '');
        }

        return (string) $this->mount_path;
    }

    /** Откуда записи — для людей: `\\fs2\205\RECORD` (диск + подпапка) или share_path. */
    public function sourceLabel(): string
    {
        if ($this->netshare_id !== null) {
            $d = $this->netshare;

            return $d === null ? '' : $d->windowsPath() . ($this->subdir !== '' ? '\\' . str_replace('/', '\\', $this->subdir) : '');
        }

        return (string) $this->share_path;
    }

    public function validatePatterns(string $attribute): void
    {
        foreach (self::patternLines((string) $this->$attribute) as $re) {
            if (@preg_match(self::regex($re), '') === false) {
                $this->addError($attribute, 'Неверное выражение: ' . $re);
            }
        }
    }

    /** @return string[] расширения без точки, в нижнем регистре */
    public function extensionList(): array
    {
        return self::splitExtensions($this->extensions);
    }

    /** @return string[] выражения для времени записи (свои или по умолчанию) */
    public function patterns(): array
    {
        $own = self::patternLines((string) $this->name_patterns);

        return $own !== [] ? $own : self::patternLines(self::DEFAULT_PATTERNS);
    }

    /**
     * Время записи из пути файла (относительно источника): первое подошедшее выражение; цифры его групп — ГГГГММДДччммсс.
     * Например, `SDI20261201_125041_123671/REC-SDI-202612011250411236711.mp4` → 2026-12-01 12:50:41.
     */
    public function recordedAt(string $relPath): ?int
    {
        foreach ($this->patterns() as $re) {
            if (@preg_match(self::regex($re), $relPath, $m) === 1) {
                $digits = preg_replace('/\D/', '', implode('', array_slice($m, 1)));
                if (strlen($digits) >= 14) {
                    $d = \DateTimeImmutable::createFromFormat('!YmdHis', substr($digits, 0, 14), new \DateTimeZone(Yii::$app->timeZone));
                    if ($d !== false && $d->format('YmdHis') === substr($digits, 0, 14)) {
                        return $d->getTimestamp();
                    }
                }
            }
        }

        return null;
    }

    /** @return int[] id групп доступа источника (пусто — все с правом «Додати відео») */
    public function groupIds(): array
    {
        if ($this->isNewRecord) {
            return [];
        }

        return array_map('intval', (new Query())->select('group_id')->from('{{%video_source_group}}')->where(['source_id' => $this->id])->column(static::getDb()));
    }

    /** @return string[] роли (имена групп доступа) источника */
    public function groupRoles(): array
    {
        $ids = $this->groupIds();

        return $ids === [] ? [] : array_map('strval', (new Query())->select('name')->from('{{%access_group}}')->where(['id' => $ids])->column(static::getDb()));
    }

    /** @param int[] $ids */
    public function saveGroups(array $ids): void
    {
        $db = static::getDb();
        $db->createCommand()->delete('{{%video_source_group}}', ['source_id' => $this->id])->execute();
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if ($ids !== []) {
            $ids = array_map('intval', (new Query())->select('id')->from('{{%access_group}}')->where(['id' => $ids])->column($db));
            $db->createCommand()->batchInsert('{{%video_source_group}}', ['source_id', 'group_id'], array_map(fn ($id) => [$this->id, $id], $ids))->execute();
        }
    }

    /** Область списков источника (модуль «Списки»): частые названия и врачи — Lists::strings('video.titles', $s->listScope()). */
    public function listScope(): string
    {
        return 'video_source:' . $this->id;
    }

    /** Источник сотрудника: без групп, с его группой или у сотрудника право «все записи» (video.view_all — мед.администраторы). */
    public function isForUser(int $userId): bool
    {
        if (Yii::$app->authManager->checkAccess($userId, 'video.view_all')) {
            return true;
        }
        $roles = $this->groupRoles();
        if ($roles === []) {
            return true;
        }

        return array_intersect($roles, array_keys(Yii::$app->authManager->getRolesByUser($userId))) !== [];
    }

    /**
     * Включённые источники сотрудника (isForUser). Сотрудник в двух группах видит источники обеих.
     *
     * @return self[]
     */
    public static function forUser(int $userId): array
    {
        return array_values(array_filter(
            self::find()->where(['enabled' => true])->orderBy(['title' => SORT_ASC])->all(),
            static fn (self $s): bool => $s->isForUser($userId),
        ));
    }

    /** @return int[] id источников (включённых и нет), чьи записи видит сотрудник в «Записях» без права «все записи» */
    public static function idsForUser(int $userId): array
    {
        return array_map(static fn (self $s): int => (int) $s->id, array_filter(self::find()->all(), static fn (self $s): bool => $s->isForUser($userId)));
    }

    /** @return string[] */
    private static function splitExtensions(string $v): array
    {
        $out = [];
        foreach (preg_split('/[\s,;]+/', strtolower($v), -1, PREG_SPLIT_NO_EMPTY) as $e) {
            $e = ltrim($e, '.*');
            if (preg_match('/^[a-z0-9]{1,8}$/', $e)) {
                $out[$e] = $e;
            }
        }

        return array_values($out);
    }

    /** @return string[] */
    private static function patternLines(string $v): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/\R/', $v)), static fn ($l) => $l !== ''));
    }

    private static function regex(string $re): string
    {
        return '#' . str_replace('#', '\\#', $re) . '#u';
    }
}
