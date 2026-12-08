<?php

declare(strict_types=1);

namespace common\components\misdoc;

use common\models\Branch;

/** Реализации источника документов по типу МИС подразделения (branch.mis_type). Новая МИС — класс MisDocSource и строка здесь. */
final class MisDocSources
{
    /** @var array<string, class-string<MisDocSource>> */
    public const TYPES = ['doctoreleks' => DoctorEleksSource::class];

    /** @var array<int, MisDocSource> */
    private static array $made = [];

    public static function supports(Branch $b): bool
    {
        return isset(self::TYPES[$b->mis_type]) && $b->hasMisSource();
    }

    public static function for(Branch $b): MisDocSource
    {
        if (!self::supports($b)) {
            throw new \RuntimeException(\Yii::t('medadmin', 'Для МИС этого подразделения документы не поддерживаются.'));
        }

        return self::$made[(int) $b->id] ??= new (self::TYPES[$b->mis_type])($b);
    }

    /** @return Branch[] активные подразделения, для МИС которых есть реализация */
    public static function branches(): array
    {
        return array_values(array_filter(Branch::find()->where(['active' => 1])->orderBy(['id' => SORT_ASC])->all(), [self::class, 'supports']));
    }

    /** Для проверок с подставной МИС. */
    public static function set(int $branchId, ?MisDocSource $s): void
    {
        if ($s === null) {
            unset(self::$made[$branchId]);
        } else {
            self::$made[$branchId] = $s;
        }
    }
}
