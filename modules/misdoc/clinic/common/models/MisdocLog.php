<?php

namespace common\models;

use yii\db\ActiveRecord;

/**
 * Журнал модуля «Документы из МИС»: взято, обновлено, опубликовано/скрыто, удалено из МИС, пропущено, нет пациента, ошибки.
 *
 * @property int $id
 * @property int $branch_id
 * @property int|null $mis_doc_id
 * @property int|null $item_id
 * @property int|null $patient_id
 * @property int|null $document_id
 * @property string $event take | update | publish | hide | deleted | forbidden | skip | no_patient | error | start
 * @property string|null $message
 * @property int|null $user_id
 * @property int $created_at
 */
class MisdocLog extends ActiveRecord
{
    public static function tableName(): string
    {
        return '{{%misdoc_log}}';
    }

    /** @return array<string,string> */
    public static function eventLabels(): array
    {
        return ['take' => 'взят в карточку', 'update' => 'обновлён (изменён в МИС)', 'publish' => 'опубликован', 'hide' => 'скрыт от пациента',
            'deleted' => 'удалён из МИС', 'forbidden' => 'закрыт в МИС', 'removed' => 'удалён сотрудником у нас', 'skip' => 'не берётся', 'no_patient' => 'нет пациента у нас', 'error' => 'ошибка', 'start' => 'запуск'];
    }

    public static function add(int $branchId, string $event, string $message, ?MisdocItem $item = null, ?int $userId = null): void
    {
        (new self([
            'branch_id' => $branchId, 'event' => $event, 'message' => mb_substr($message, 0, 4000), 'user_id' => $userId, 'created_at' => time(),
            'mis_doc_id' => $item?->mis_doc_id, 'item_id' => $item?->id, 'patient_id' => $item?->patient_id, 'document_id' => $item?->document_id,
        ]))->save(false);
    }
}
