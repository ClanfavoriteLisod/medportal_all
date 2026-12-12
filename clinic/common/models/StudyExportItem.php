<?php

declare(strict_types=1);

namespace common\models;

use yii\db\ActiveRecord;

/**
 * Исследование в выгрузке для описания: снимок строки PACS (для письма и списка) и задание скачивания (профиль export).
 *
 * @property int $id
 * @property int $export_id
 * @property string $study_iuid
 * @property int|null $server_id
 * @property int|null $job_id
 * @property string|null $pat_id
 * @property string|null $study_date
 * @property string|null $modality
 * @property string|null $description
 *
 * @property-read PacsDownloadJob|null $job
 */
class StudyExportItem extends ActiveRecord
{
    public static function tableName()
    {
        return '{{%study_export_item}}';
    }

    public function getJob()
    {
        return $this->hasOne(PacsDownloadJob::class, ['id' => 'job_id']);
    }

    /** Строка для письма: «2026-12-01 CT Грудная клетка». */
    public function line(): string
    {
        $date = (string) $this->study_date;
        if (preg_match('/^(\d{4})(\d{2})(\d{2})/', $date, $m) === 1) {
            $date = "$m[1]-$m[2]-$m[3]";
        }

        return trim(implode(' ', array_filter([substr($date, 0, 10), (string) $this->modality, (string) $this->description], static fn ($v) => $v !== '')));
    }
}
