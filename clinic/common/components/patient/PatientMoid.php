<?php

declare(strict_types=1);

namespace common\components\patient;

use common\models\Patient;

/**
 * Пациента сотрудникам показываем по MOID (первичный MOID персоны), а не по внутреннему id. Подписи кэшируются на время запроса.
 * Он же — подписи пациентов задач для пакета medportal/tasks (параметр `tasks.patients`).
 */
final class PatientMoid implements \Medportal\Tasks\PatientLabelsInterface
{
    /** @var array<int,string> */
    private static array $cache = [];

    /** MOID пациента; пациента нет (удалён) или MOID пуст — «#id». */
    public static function of(int $id): string
    {
        return self::labels([$id])[$id];
    }

    public static function labels(array $ids): array
    {
        $need = array_values(array_diff(array_unique(array_map('intval', $ids)), array_keys(self::$cache)));
        if ($need !== []) {
            $found = Patient::find()->select(['moid', 'id'])->where(['id' => $need])->indexBy('id')->column();
            foreach ($need as $id) {
                $m = trim((string) ($found[$id] ?? ''));
                self::$cache[$id] = $m !== '' ? $m : '#' . $id;
            }
        }
        $out = [];
        foreach ($ids as $id) {
            $out[(int) $id] = self::$cache[(int) $id];
        }

        return $out;
    }

    /** Поиск по MOID (первичному и MOID любой карточки МИС); «#123» — по внутреннему id. */
    public static function find(string $text): array
    {
        $text = trim($text);
        if (preg_match('/^#(\d+)$/', $text, $m)) {
            return [(int) $m[1]];
        }
        $ids = Patient::find()->select('id')->where(['moid' => $text])->column();
        $ids = array_merge($ids, \common\models\PatientMisCard::find()->select('patient_id')->where(['moid' => $text])->column());

        return array_values(array_unique(array_map('intval', $ids)));
    }
}
