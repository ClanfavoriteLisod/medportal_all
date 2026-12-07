<?php

declare(strict_types=1);

namespace common\models;

use yii\db\ActiveRecord;

/**
 * Элемент списка: ref_id — объект (сотрудник, источник…), text — JSON переводов строки {"uk-UA": "…", "ru-RU": "…"}.
 *
 * @property int $id
 * @property int $list_id
 * @property int|null $ref_id
 * @property string|null $code код значения (вид «Значения»)
 * @property string|null $text
 * @property int $sort
 */
class ListItem extends ActiveRecord
{
    public static function tableName(): string
    {
        return '{{%list_item}}';
    }

    /** @return array<string,string> язык => текст */
    public function texts(): array
    {
        $v = $this->text !== null && $this->text !== '' ? json_decode($this->text, true) : [];

        return is_array($v) ? array_map('strval', $v) : [];
    }
}
