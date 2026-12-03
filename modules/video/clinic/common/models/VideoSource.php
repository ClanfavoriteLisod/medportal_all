<?php
// namespace common\models

declare(strict_types=1);

namespace common\models;

use Yii;
use yii\db\ActiveRecord;
use yii\db\Query;

/**
 * Источник видео процедур (spec/MODULES.md, 7.1): общая папка кабинета (`\\server\205\RECORD`), подключённая к серверу клиники
 * только на чтение (`/mnt/video/205`, скрипт `setup-video-share.sh`). Ведёт IT: backend → Модули → Видео процедур.
 *
 * @property int $id
 * @property string $title
 * @property string $share_path путь на файловом сервере — для людей (подсказка, что подключено)
 * @property string $mount_path где папка подключена на сервере клиники
 * @property string $extensions расширения файлов записей через запятую
 * @property int $min_age_minutes файл моложе — ещё пишется, выбрать нельзя
 * @property string|null $name_patterns регулярные выражения (по одному в строке): время записи из пути файла
 * @property bool $enabled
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

    /** @var int[]|null рабочие места для формы (пусто — все) */
    public $workplaceIdsInput;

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
            [['title', 'mount_path'], 'trim'],
            [['title', 'mount_path'], 'required'],
            ['title', 'string', 'max' => 128],
            ['share_path', 'string', 'max' => 255],
            ['mount_path', 'string', 'max' => 255],
            ['mount_path', 'filter', 'filter' => static fn ($v) => rtrim((string) $v, '/')],
            ['mount_path', 'validateMountPath'],
            ['extensions', 'filter', 'filter' => static fn ($v) => implode(',', self::splitExtensions((string) $v))],
            ['extensions', 'required', 'message' => 'Укажите расширения файлов записей.'],
            ['min_age_minutes', 'integer', 'min' => 0, 'max' => 1440],
            ['name_patterns', 'string'],
            ['name_patterns', 'validatePatterns'],
            ['enabled', 'boolean'],
            ['workplaceIdsInput', 'each', 'rule' => ['integer']],
        ];
    }

    public function attributeLabels(): array
    {
        return [
            'title' => 'Название',
            'share_path' => 'Общая папка на файловом сервере',
            'mount_path' => 'Где подключена на сервере клиники',
            'extensions' => 'Расширения файлов',
            'min_age_minutes' => 'Не брать файлы моложе, минут',
            'name_patterns' => 'Время записи из имени (регулярные выражения)',
            'enabled' => 'Включён',
            'workplaceIdsInput' => 'Рабочие места',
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

    /** @return int[] рабочие места, которым виден источник; пусто — всем */
    public function workplaceIds(): array
    {
        if ($this->isNewRecord) {
            return [];
        }

        return array_map('intval', (new Query())->select('workplace_id')->from('{{%video_source_workplace}}')->where(['source_id' => $this->id])->column(static::getDb()));
    }

    /** @param int[] $ids */
    public function saveWorkplaces(array $ids): void
    {
        $db = static::getDb();
        $db->createCommand()->delete('{{%video_source_workplace}}', ['source_id' => $this->id])->execute();
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if ($ids !== []) {
            $ids = array_map('intval', Workplace::find()->select('id')->where(['id' => $ids])->column());
            $db->createCommand()->batchInsert('{{%video_source_workplace}}', ['source_id', 'workplace_id'], array_map(fn ($id) => [$this->id, $id], $ids))->execute();
        }
    }

    /**
     * Включённые источники, видимые рабочему месту (null — кабинет мед.администратора: все).
     *
     * @return self[]
     */
    public static function forWorkplace(?Workplace $w): array
    {
        $q = self::find()->where(['enabled' => true])->orderBy(['title' => SORT_ASC]);
        if ($w !== null) {
            $q->andWhere(['or',
                ['not exists', (new Query())->from('{{%video_source_workplace}} x')->where('x.source_id = {{%video_source}}.id')],
                ['exists', (new Query())->from('{{%video_source_workplace}} x')->where('x.source_id = {{%video_source}}.id')->andWhere(['x.workplace_id' => $w->id])],
            ]);
        }

        return $q->all();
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
