<?php

namespace common\models;

use yii\db\ActiveRecord;

/**
 * Какие шапку и подвал подставлять в документы МИС подразделения: строка с template_id = 0 — по умолчанию,
 * остальные — для шаблона документа МИС (dbo.DocumentTemplate).
 * header_id / footer_id — ИД части в МИС (mis_doc_part.mis_id); 0 — без; null — у шаблона «как по умолчанию», у строки по умолчанию — без.
 *
 * @property int $id
 * @property int $branch_id
 * @property int $template_id
 * @property string $template_name
 * @property int|null $header_id
 * @property int|null $footer_id
 * @property int $updated_at
 */
class MisDocLayout extends ActiveRecord
{
    public static function tableName(): string
    {
        return '{{%mis_doc_layout}}';
    }
}
