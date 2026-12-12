<?php

declare(strict_types=1);

namespace common\components\patient;

use Yii;
use yii\db\Expression;

/**
 * MOID — номер пациента в клинике: номер карточки в МИС филиала, как он записан в МИС (12345, BK65432). Приставка закреплена
 * за филиалом (branch.moid_prefix) и уже входит в MOID; по ней узнаём филиал. Первичный MOID персоны — patient.moid.
 *
 * Patient ID исследования в PACS = MOID + необязательный хвост. Всё, что после MOID начинается не с цифры, — исследования этого
 * пациента (12345, 12345-P, 12345a, 12345aa, 12345-K); с цифры — другой пациент (123456). Хвост — не часть MOID:
 *  - внешний — суффикс исследований других клиник подразделения, которому принадлежит MOID (branch.moid_external_suffix, задаётся
 *    в подключении к МИС; есть только у главной клиники: 12345-P) — исследование сделано не у нас, пациент принёс его;
 *  - любой другой — внутреннее исследование клиники (12345a — КТ-симуляция и т. п.).
 * Какие исследования искать в PACS и показывать — настройка `moid.suffixed_studies` (действует везде, где исследования ищутся по MOID).
 */
final class Moid
{
    /** Хвост: нет (сам MOID), внешний («-P»), внутренний (любой другой). */
    public const PLAIN = 'plain';
    public const EXTERNAL = 'external';
    public const INTERNAL = 'internal';

    /** moid.suffixed_studies: все хвосты · только внешний · только без хвоста. */
    public const SHOW_ALL = 'all';
    public const SHOW_EXTERNAL = 'external';
    public const SHOW_NONE = 'none';

    /** @var array<int,array{prefix:string,suffix:string,main:bool}>|null подразделения (кэш на минуту: воркеры работают долго) */
    private static ?array $branches = null;

    private static int $loadedAt = 0;

    private static bool $fixed = false;

    /**
     * Подразделения для MOID: id => приставка, суффикс исследований других клиник, главная ли. Для тестов — задать вручную.
     *
     * @param array<int,array{prefix:string,suffix:string,main:bool}>|null $branches null — перечитать из базы
     */
    public static function setBranches(?array $branches): void
    {
        self::$branches = $branches;
        self::$fixed = $branches !== null;
    }

    /** @return array<int,array{prefix:string,suffix:string,main:bool}> */
    private static function branches(): array
    {
        if (self::$branches === null || (!self::$fixed && time() - self::$loadedAt > 60)) {
            self::$loadedAt = time();
            self::$branches = [];
            $rows = (new \yii\db\Query())->select(['id', 'moid_prefix', 'moid_external_suffix', 'is_main'])->from('{{%branch}}')->orderBy(['is_main' => SORT_DESC, 'id' => SORT_ASC])->all();
            foreach ($rows as $r) {
                self::$branches[(int) $r['id']] = ['prefix' => trim((string) $r['moid_prefix']), 'suffix' => trim((string) $r['moid_external_suffix']), 'main' => (bool) $r['is_main']];
            }
        }

        return self::$branches;
    }

    /** Подразделение, которому принадлежит MOID: по приставке; MOID из цифр — главная клиника без приставки. null — не узнали. */
    public static function branchIdOf(string $moid): ?int
    {
        $prefixes = [];
        $plain = null;
        foreach (self::branches() as $id => $b) {
            if ($b['prefix'] !== '') {
                $prefixes[$id] = $b['prefix'];
            } elseif ($plain === null || $b['main']) {
                $plain ??= $id; // первая по порядку: главные идут первыми
            }
        }

        return self::branchOf($moid, $prefixes, $plain);
    }

    /** Главная ли клиника это подразделение. */
    public static function isMain(int $branchId): bool
    {
        return (self::branches()[$branchId]['main'] ?? false) === true;
    }

    /** Суффикс исследований других клиник для MOID — из подключения к МИС его подразделения («-P» у главной; у филиалов пусто). */
    public static function externalSuffix(string $moid): string
    {
        $id = self::branchIdOf($moid);

        return $id !== null ? self::branches()[$id]['suffix'] : '';
    }

    /** Какие исследования с хвостом искать и показывать (moid.suffixed_studies). */
    public static function show(): string
    {
        $v = (string) (Yii::$app?->settings?->get('moid.suffixed_studies') ?? self::SHOW_ALL);

        return in_array($v, [self::SHOW_ALL, self::SHOW_EXTERNAL, self::SHOW_NONE], true) ? $v : self::SHOW_ALL;
    }

    /**
     * Хвост Patient ID после MOID: '' — ровно MOID; null — это не исследование этого пациента (другой MOID или после MOID идёт цифра).
     */
    public static function tail(string $patId, string $moid): ?string
    {
        $patId = trim($patId);
        $moid = trim($moid);
        if ($moid === '' || !str_starts_with($patId, $moid)) {
            return null;
        }
        $tail = (string) substr($patId, strlen($moid));

        return $tail === '' || !ctype_digit($tail[0]) ? $tail : null;
    }

    /** Относится ли Patient ID к MOID (12345, 12345-P, 12345a — да; 123456 — нет). Без учёта настройки показа. */
    public static function matches(string $patId, string $moid): bool
    {
        return self::tail($patId, $moid) !== null;
    }

    /**
     * Вид хвоста после MOID: plain | external (хвост — ровно суффикс других клиник подразделения этого MOID: 12345-P) | internal (любой другой).
     */
    public static function kind(string $tail, string $moid): string
    {
        $tail = trim($tail);
        if ($tail === '') {
            return self::PLAIN;
        }
        $ext = self::externalSuffix($moid);

        return $ext !== '' && $tail === $ext ? self::EXTERNAL : self::INTERNAL;
    }

    /** Показывать ли исследование MOID + хвост при настройке $show (по умолчанию — из настроек). */
    public static function shown(string $tail, string $moid, ?string $show = null): bool
    {
        $kind = self::kind($tail, $moid);

        return match ($show ?? self::show()) {
            self::SHOW_NONE => $kind === self::PLAIN,
            self::SHOW_EXTERNAL => $kind !== self::INTERNAL,
            default => true,
        };
    }

    /**
     * Условие по Patient ID в PACS для списка MOID с учётом настройки показа: начало MOID и следом не цифра (по индексу);
     * «только внешний» — ровно MOID или MOID + суффикс его подразделения (12345-P); «без хвоста» — ровно MOID. Для Query::andWhere().
     * Строки всё равно перепроверяются в PHP ({@see tail()}, {@see shown()}): коллация сервера может сравнивать иначе.
     *
     * @param string[] $moids
     */
    public static function pacsCondition(string $column, array $moids, ?string $show = null, string $param = 'moid'): array
    {
        $moids = array_values(array_unique(array_filter(array_map('trim', $moids), static fn ($m) => $m !== '')));
        if ($moids === []) {
            return ['0=1'];
        }
        $show ??= self::show();
        if ($show !== self::SHOW_ALL) {
            $exact = $moids;
            foreach ($show === self::SHOW_EXTERNAL ? $moids : [] as $m) {
                $ext = self::externalSuffix($m);
                if ($ext !== '') {
                    $exact[] = $m . $ext;
                }
            }

            return ['in', $column, $exact];
        }
        $or = ['or'];
        foreach ($moids as $i => $m) {
            $or[] = [
                'and',
                // начало Patient ID (по индексу); % и _ внутри MOID экранируем, шаблон — без повторного экранирования
                ['like', $column, addcslashes($m, '%_\\') . '%', false],
                // сразу после MOID — не цифра (позиция в символах)
                new Expression("SUBSTRING($column, :{$param}{$i}, 1) NOT BETWEEN '0' AND '9'", [":{$param}{$i}" => mb_strlen($m) + 1]),
            ];
        }

        return $or;
    }

    /** Цифровая часть MOID (BK65432 → 65432): поиск по номеру без приставки. */
    public static function digits(string $moid): string
    {
        return (string) preg_replace('/\D+/', '', $moid);
    }

    /**
     * Филиал по MOID: подразделение, чья приставка стоит в начале MOID и за ней цифра (самая длинная подходящая приставка);
     * подразделения без приставки — по MOID из одних цифр (главная клиника). null — не узнали.
     *
     * @param array<int,string> $prefixes id подразделения => приставка MOID
     * @param int|null $plainBranchId чей MOID без приставки (обычно главная клиника)
     */
    public static function branchOf(string $moid, array $prefixes, ?int $plainBranchId = null): ?int
    {
        $moid = trim($moid);
        $best = null;
        $bestLen = 0;
        foreach ($prefixes as $id => $p) {
            $p = trim((string) $p);
            if ($p !== '' && str_starts_with($moid, $p) && strlen($moid) > strlen($p) && ctype_digit($moid[strlen($p)]) && strlen($p) > $bestLen) {
                [$best, $bestLen] = [(int) $id, strlen($p)];
            }
        }
        if ($best !== null) {
            return $best;
        }

        return $moid !== '' && ctype_digit($moid[0]) ? $plainBranchId : null;
    }

    /** MOID (без хвоста) из Patient ID PACS: начало строки — приставка из букв и цифры номера (BK65432-P → BK65432, 12345a → 12345). */
    public static function fromPacsId(string $patId): string
    {
        return preg_match('/^\D*\d+/u', trim($patId), $m) === 1 ? $m[0] : '';
    }
}
