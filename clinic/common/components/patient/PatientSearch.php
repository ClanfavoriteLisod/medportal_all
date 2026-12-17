<?php

namespace common\components\patient;

use common\models\PatientMisCard;
use yii\web\BadRequestHttpException;

/**
 * Поиск карточек для внешних программ (живой поиск с 2 знаков). Одна таблица patient_mis_card, без связей.
 *
 * Параметры (нужен хотя бы один, несколько — через «И»):
 *   q            подсказка при вводе: ФИО, ИД карточки (moid) или branch_moid; от 2 знаков, регистр не важен.
 *                Сначала ищется по НАЧАЛУ значения (быстро, по индексам; ФИО в МИС начинается с фамилии); число без приставки («102330»)
 *                находит «BK102330» по индексу цифровой части ИД. Если так ничего не найдено — по ЛЮБОЙ части (медленнее, перебор
 *                таблицы): например, «Володимир» — по имени.
 *   moid, branch_moid   точное совпадение
 *   fullname     часть ФИО, от 2 знаков
 *   branch_id    номер подразделения;   dob — дата рождения YYYY-MM-DD
 *   limit        по умолчанию 20 (для подсказок), не больше 200;   offset — не больше 100000
 *   count        0 — не считать total (быстрее на каждый символ ввода); по умолчанию 1
 * Ответ: {total|null, limit, offset, items:[{moid,dob,fullname,branch_moid,branch_id}]}, новые карточки первыми.
 */
final class PatientSearch
{
    public const MIN_CHARS = 2;

    /** @throws BadRequestHttpException */
    public static function run(array $get): array
    {
        $str = static fn (string $k): string => trim((string) ($get[$k] ?? ''));

        $base = PatientMisCard::find()->select(['id', 'branch_id', 'moid', 'branch_moid', 'fullname', 'dob'])->where(PatientMisCard::current())->asArray();
        $filters = 0;
        $q = $str('q');
        if ($q !== '') {
            self::minChars('q', $q);
            $filters++;
        }
        if (($v = $str('fullname')) !== '') {
            self::minChars('fullname', $v);
            $base->andWhere(['like', 'fullname', $v]);
            $filters++;
        }
        foreach (['moid' => 'moid', 'branch_moid' => 'branch_moid'] as $param => $column) {
            if (($v = $str($param)) !== '') {
                $base->andWhere([$column => $v]);
                $filters++;
            }
        }
        if (($v = $str('branch_id')) !== '') {
            if (!ctype_digit($v)) {
                throw new BadRequestHttpException('branch_id: число.');
            }
            $base->andWhere(['branch_id' => (int) $v]);
            $filters++;
        }
        if (($v = $str('dob')) !== '') {
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
                throw new BadRequestHttpException('dob: формат YYYY-MM-DD.');
            }
            $base->andWhere(['dob' => $v]);
            $filters++;
        }
        if ($filters === 0) {
            throw new BadRequestHttpException('Нужен хотя бы один критерий: q, moid, branch_moid, branch_id, dob, fullname.');
        }

        $limit = max(1, min(200, (int) ($get['limit'] ?? 20)));
        $offset = max(0, min(100000, (int) ($get['offset'] ?? 0)));
        $withTotal = ((string) ($get['count'] ?? '1')) !== '0';

        if ($q === '') {
            $total = $withTotal ? (int) (clone $base)->count() : null;
            $rows = (clone $base)->orderBy(['id' => SORT_DESC])->limit($limit)->offset($offset)->all();
        } else {
            [$rows, $total] = self::byQ($base, $q, $limit, $offset, $withTotal);
        }

        $items = [];
        foreach ($rows as $c) {
            $b = trim((string) $c['branch_moid']);
            $items[] = [
                'moid' => (string) $c['moid'],
                'dob' => $c['dob'],
                'fullname' => $c['fullname'],
                'branch_moid' => $b === '' ? null : $b,
                'branch_id' => (int) $c['branch_id'],
            ];
        }

        return ['total' => $total, 'limit' => $limit, 'offset' => $offset, 'items' => $items];
    }

    /**
     * Поиск по q: три быстрых запроса по началу значения (каждый по своему индексу), результаты сливаются по id (новые первыми).
     * Нашлось хоть что-то — это и ответ. Ничего — один запрос «содержит» по тем же полям (перебор таблицы).
     * @return array{0:array[],1:?int} строки порции и total
     */
    private static function byQ(\yii\db\ActiveQuery $base, string $q, int $limit, int $offset, bool $withTotal): array
    {
        $need = $limit + $offset;
        $prefix = self::prefixConditions($q);
        $found = [];
        foreach ($prefix as $cond) {
            foreach ((clone $base)->andWhere($cond)->orderBy(['id' => SORT_DESC])->limit($need)->all() as $r) {
                $found[(int) $r['id']] = $r;
            }
        }
        if ($found !== []) {
            krsort($found);
            $total = $withTotal ? (int) (clone $base)->andWhere(array_merge(['or'], $prefix))->count() : null;

            return [array_slice(array_values($found), $offset, $limit), $total];
        }
        $contains = ['or', ['like', 'fullname', $q], ['like', 'moid', $q], ['like', 'branch_moid', $q]];
        $rows = (clone $base)->andWhere($contains)->orderBy(['id' => SORT_DESC])->limit($limit)->offset($offset)->all();

        return [$rows, $withTotal ? (int) (clone $base)->andWhere($contains)->count() : null];
    }

    /**
     * Условие над patient_mis_card для строки поиска $q (ФИО, ИД, branch_moid): по началу значения и цифровой части ИД (индексы);
     * если так не находится ни одной карточки — «содержит» (перебор). Для поиска пациентов в кабинете мед.администратора.
     */
    public static function cardCondition(string $q): array
    {
        $prefix = self::prefixConditions($q);
        if (PatientMisCard::find()->where(array_merge(['or'], $prefix))->exists()) {
            return array_merge(['or'], $prefix);
        }

        return ['or', ['like', 'fullname', $q], ['like', 'moid', $q], ['like', 'branch_moid', $q]];
    }

    /** Условия «начинается с» по индексированным полям карточки (и цифровой части ИД, если $q — число и столбцы есть). */
    private static function prefixConditions(string $q): array
    {
        $esc = addcslashes($q, '%_\\');
        $prefix = [
            ['like', 'fullname', $esc . '%', false],
            ['like', 'moid', $esc . '%', false],
            ['like', 'branch_moid', $esc . '%', false],
        ];
        if (ctype_digit($q) && PatientMisCard::getTableSchema()->getColumn('moid_digits') !== null) {
            $prefix[] = ['like', 'moid_digits', $esc . '%', false];
            $prefix[] = ['like', 'branch_moid_digits', $esc . '%', false];
        }

        return $prefix;
    }

    private static function minChars(string $name, string $value): void
    {
        if (mb_strlen($value) < self::MIN_CHARS) {
            throw new BadRequestHttpException("$name: не меньше " . self::MIN_CHARS . ' знаков.');
        }
    }
}
