<?php

declare(strict_types=1);

namespace common\components\misdoc;

use common\components\mis\MisImportService;
use common\components\mis\MisTypes;
use common\models\MisUser;
use common\models\Branch;

/** Источник документов МИС подразделения: по типу МИС (branch.mis_type) из MisTypes пакета medportal/mis (ключ `documents` типа). */
final class MisDocSources
{
    /** @var array<int, MisDocSource> */
    private static array $made = [];

    public static function supports(Branch $b): bool
    {
        return MisTypes::hasDocuments((string) $b->mis_type) && $b->hasMisSource();
    }

    public static function for(Branch $b): MisDocSource
    {
        if (!self::supports($b)) {
            throw new \RuntimeException(\Yii::t('medadmin', 'Для МИС этого подразделения документы не поддерживаются.'));
        }
        $id = (int) $b->id;

        return self::$made[$id] ??= MisTypes::documents((string) $b->mis_type, (new MisImportService())->queryFor($b), $id, static fn (): array => self::userNames($id));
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

    /** Имена сотрудников МИС подразделения (справочник mis_user модуля «МИС»): логин, доменный логин и moid в нижнем регистре => полное имя. */
    private static function userNames(int $branchId): array
    {
        $out = [];
        foreach (MisUser::find()->where(['branch_id' => $branchId])->orderBy(['active' => SORT_DESC])->all() as $u) {
            foreach ([$u->mis_id, $u->login, $u->mis_ref] as $k) {
                $k = mb_strtolower(trim((string) $k));
                if ($k !== '') {
                    $out[$k] ??= (string) $u->full_name;
                    if (($pos = strrpos($k, '\\')) !== false) { // DOMAIN\login
                        $out[substr($k, $pos + 1)] ??= (string) $u->full_name;
                    }
                }
            }
        }

        return $out;
    }
}
