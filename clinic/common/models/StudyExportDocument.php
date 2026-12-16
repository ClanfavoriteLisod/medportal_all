<?php

declare(strict_types=1);

namespace common\models;

use yii\db\ActiveRecord;

/**
 * Документ в выгрузке для описания (spec/DOCUMENTS.md, раздел 5а): документ из карточки, документ МИС не из карточки или свой файл только для этой выгрузки.
 * В архив кладёт шаг «Документы» (ExportDocsStep) в папку «Документы».
 *
 * @property int $id
 * @property int $export_id
 * @property int|null $document_id документ из карточки
 * @property string $name имя файла в архиве
 * @property string|null $path свой файл: путь в папке задачи
 * @property int|null $mis_branch_id документ МИС не из карточки: подразделение
 * @property int|null $mis_doc_id документ МИС не из карточки: № в МИС
 * @property int|null $size
 */
class StudyExportDocument extends ActiveRecord
{
    public static function tableName()
    {
        return '{{%study_export_document}}';
    }
}
