<?php

declare(strict_types=1);

namespace common\components\mis;

use Yii;
use yii\db\Query;

/**
 * Пары персон «разные люди» (spec/PATIENT-MERGE.md, 13.1): отметил сотрудник при разборе проблемной карточки МИС (близнецы, однофамильцы).
 * Импорт такие персоны не сводит и не предлагает объединить; объединение пары отклоняется (обработчик карточек МИС).
 * Хранится парой patient_a < patient_b.
 */
final class PatientDistinct
{
    public static function mark(int $a, int $b, ?string $note = null): void
    {
        if ($a === $b || $a < 1 || $b < 1 || self::is($a, $b)) {
            return;
        }
        $uid = Yii::$app instanceof \yii\web\Application && !Yii::$app->user->isGuest ? (int) Yii::$app->user->id : null;
        Yii::$app->db->createCommand()->insert('{{%patient_distinct}}', [
            'patient_a' => min($a, $b), 'patient_b' => max($a, $b), 'note' => $note === null || $note === '' ? null : mb_substr($note, 0, 1000),
            'created_by' => $uid, 'created_at' => time(),
        ])->execute();
    }

    public static function unmark(int $a, int $b): bool
    {
        return Yii::$app->db->createCommand()->delete('{{%patient_distinct}}', ['patient_a' => min($a, $b), 'patient_b' => max($a, $b)])->execute() > 0;
    }

    public static function is(int $a, int $b): bool
    {
        return $a !== $b && self::exists() && (new Query())->from('{{%patient_distinct}}')->where(['patient_a' => min($a, $b), 'patient_b' => max($a, $b)])->exists();
    }

    /** @return array<int,array{other:int,note:?string,created_by:?int,created_at:int}> персоны, отмеченные «разные люди» с $id */
    public static function of(int $id): array
    {
        if (!self::exists()) {
            return [];
        }
        $out = [];
        foreach ((new Query())->from('{{%patient_distinct}}')->where(['or', ['patient_a' => $id], ['patient_b' => $id]])->all() as $r) {
            $other = (int) $r['patient_a'] === $id ? (int) $r['patient_b'] : (int) $r['patient_a'];
            $out[$other] = ['other' => $other, 'note' => $r['note'], 'created_by' => $r['created_by'] === null ? null : (int) $r['created_by'], 'created_at' => (int) $r['created_at']];
        }

        return $out;
    }

    private static function exists(): bool
    {
        static $has = null;

        return $has ??= Yii::$app->db->getTableSchema('{{%patient_distinct}}') !== null;
    }
}
