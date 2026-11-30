<?php

namespace common\models;

use yii\db\ActiveRecord;

/**
 * Размер исследования в PACS (считается по запросу и запоминается).
 *
 * @property string $study_iuid
 * @property int $bytes
 * @property int $files_count
 * @property int $instances_count
 * @property int $computed_at
 */
class PacsStudySize extends ActiveRecord
{
    public static function tableName()
    {
        return '{{%pacs_study_size}}';
    }

    /** @return array<string,self> по study_iuid */
    public static function forIuids(array $iuids): array
    {
        if ($iuids === []) {
            return [];
        }
        $out = [];
        foreach (static::find()->where(['study_iuid' => array_values($iuids)])->all() as $s) {
            $out[$s->study_iuid] = $s;
        }

        return $out;
    }
}
