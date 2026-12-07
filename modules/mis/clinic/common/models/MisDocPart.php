<?php

namespace common\models;

use yii\db\ActiveRecord;

/**
 * Шапка или подвал документов, загруженные из МИС подразделения (dbo.DocumentHeader / dbo.DocumentFooter).
 *
 * @property int $id
 * @property int $branch_id
 * @property string $kind header|footer
 * @property int $mis_id ИД в МИС
 * @property string $name
 * @property string|null $html HTML с картинками внутри (data:)
 * @property string|null $mis_dlc
 * @property int $synced_at
 */
class MisDocPart extends ActiveRecord
{
    public const HEADER = 'header';
    public const FOOTER = 'footer';

    public static function tableName(): string
    {
        return '{{%mis_doc_part}}';
    }
}
