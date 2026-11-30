<?php

namespace common\models;

use yii\db\ActiveRecord;

/**
 * Версия файла документа (А-8: замена файла с сохранением истории).
 *
 * @property int $id
 * @property int $document_id
 * @property int $version
 * @property string $filename
 * @property string $mime
 * @property int $size
 * @property string|null $sha256
 * @property int|null $uploaded_by
 * @property int $uploaded_at
 */
class PatientDocumentVersion extends ActiveRecord
{
    public static function tableName()
    {
        return '{{%patient_document_version}}';
    }
}
