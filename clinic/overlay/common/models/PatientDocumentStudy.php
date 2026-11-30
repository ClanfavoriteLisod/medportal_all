<?php

namespace common\models;

use yii\db\ActiveRecord;

/**
 * Привязка документа к исследованию (А-16): по Study UID, в PACS ничего не пишется. Одному исследованию — несколько документов.
 *
 * @property int $document_id
 * @property string $study_iuid
 * @property int|null $attached_by
 * @property int $attached_at
 */
class PatientDocumentStudy extends ActiveRecord
{
    public static function tableName()
    {
        return '{{%patient_document_study}}';
    }
}
