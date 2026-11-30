<?php
// namespace common\components\patient

declare(strict_types=1);

namespace common\components\patient;

use Yii;
use common\models\Branch;
use common\models\Patient;

/**
 * Подсказки при вводе в поиск пациентов: до 8 пациентов по тем же фильтрам, что и список (PatientListQuery), и пометка, ПО ЧЕМУ найден каждый
 * (ФИО, ИД карточки, ИД, телефон). Одно место для страницы мед.администратора и API (/api/v1/patients/suggest).
 */
final class PatientSuggest
{
    public const MIN_LENGTH = 2;
    public const LIMIT = 8;

    /**
     * @param array{q:string,admin:string,adminId:int,branch:int,deceased:int,test:int} $f фильтры списка
     * @return array{items:array<int,array{id:int,name:string,dob:string,why:string,text:string,branches:string,flags:string}>,total:int,q:string}
     */
    public static function run(array $f, int $userId): array
    {
        $q = (string) $f['q'];
        if (mb_strlen($q) < self::MIN_LENGTH) {
            return ['items' => [], 'total' => 0, 'q' => $q];
        }
        $query = PatientListQuery::build($f, $userId);
        $total = (int) (clone $query)->count();
        $patients = $query->with(['cards', 'cabinet'])->orderBy([Patient::nameSql(), 'id' => SORT_ASC])->limit(self::LIMIT)->all();
        $branchNames = Branch::find()->select('name')->indexBy('id')->column();
        $digits = preg_replace('/\D/', '', $q);
        $items = [];
        foreach ($patients as $p) {
            $why = Yii::t('medadmin', 'ФИО');
            $text = (string) $p->fullname;
            if ($text === '' || mb_stripos($text, $q) === false) {
                $why = null;
                foreach ($p->cards as $c) {
                    if ($c->mis_moid !== null && mb_stripos((string) $c->mis_moid, $q) !== false) {
                        $why = Yii::t('medadmin', 'ID карточки{branch}', ['branch' => count($p->cards) > 1 ? ' (' . ($branchNames[$c->branch_id] ?? '#' . $c->branch_id) . ')' : '']);
                        $text = (string) $c->mis_moid;
                        break;
                    }
                }
                if ($why === null && $p->moid !== null && mb_stripos((string) $p->moid, $q) !== false) {
                    $why = Yii::t('medadmin', 'ID');
                    $text = (string) $p->moid;
                } elseif ($why === null && strlen($digits) >= 5 && $p->cabinet !== null && $p->cabinet->phone !== null && str_contains((string) $p->cabinet->phone, $digits)) {
                    $why = Yii::t('medadmin', 'телефон');
                    $text = (string) $p->cabinet->phone;
                } elseif ($why === null) {
                    $why = Yii::t('medadmin', 'ФИО');
                    $text = (string) $p->fullname;
                }
            }
            $branches = [];
            foreach ($p->cards as $c) {
                $branches[$c->branch_id] = $branchNames[$c->branch_id] ?? '#' . $c->branch_id;
            }
            $items[] = [
                'id' => (int) $p->id,
                'name' => $p->fullname ?: Yii::t('medadmin', '— без имени —'),
                'dob' => (string) ($p->dob ?? ''),
                'why' => $why,
                'text' => $text,
                'branches' => implode(', ', $branches),
                'flags' => trim(($p->is_deceased ? Yii::t('medadmin', 'умер') . ' ' : '') . ($p->is_test ? Yii::t('medadmin', 'тест') : '')),
            ];
        }

        return ['items' => $items, 'total' => $total, 'q' => $q];
    }
}
