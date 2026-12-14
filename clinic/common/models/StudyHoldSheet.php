<?php

declare(strict_types=1);

namespace common\models;

use yii\db\ActiveRecord;

/**
 * Итог последнего чтения таблицы врачей (spec/STUDY-HOLD.md): одна строка (id = 1). Показ — страница «Ожидают разрешения» и backend.
 *
 * @property int $id
 * @property int|null $read_at
 * @property int $ok
 * @property string|null $error
 * @property int|null $rows сколько строк прочитано
 * @property int|null $last_row последняя непустая строка таблицы (с неё отсчитывается окно следующего чтения)
 */
class StudyHoldSheet extends ActiveRecord
{
    public static function tableName()
    {
        return '{{%study_hold_sheet}}';
    }

    public static function state(): ?self
    {
        return static::findOne(1);
    }

    public static function saveRead(bool $ok, ?string $error, int $rows, ?int $lastRow): void
    {
        $row = static::findOne(1) ?? new static(['id' => 1]);
        $row->setAttributes(['read_at' => time(), 'ok' => $ok ? 1 : 0, 'error' => $error !== null ? mb_substr($error, 0, 1000) : null, 'rows' => $rows], false);
        if ($lastRow !== null) {
            $row->last_row = $lastRow;
        }
        $row->save(false);
    }
}
