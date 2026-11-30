<?php

namespace common\models;

use yii\db\ActiveRecord;

/**
 * Заявка пациента «Підготувати образ» (Син-13): пришла событием с портала. Мед.администратор видит заявки, но отклонить их не может (ТЗ).
 *
 * @property int $id
 * @property int $patient_id
 * @property string $study_uid
 * @property int $event_id номер события на портале (вместе с requested_at: повтор того же события не создаёт вторую заявку)
 * @property string $status new | done | error
 * @property string|null $note
 * @property int $requested_at
 * @property int|null $done_at
 */
class RetentionRequest extends ActiveRecord
{
    /** В БД тексты ошибок и причин пишутся кодами (Tr::store), на язык интерфейса их переводит Tr::out при выводе. */
    public function beforeSave($insert)
    {
        \common\components\i18n\Tr::storeAttrs($this, ['note']);

        return parent::beforeSave($insert);
    }

    public const NEW = 'new';
    public const DONE = 'done';
    public const ERROR = 'error';

    public static function tableName()
    {
        return '{{%retention_request}}';
    }

    public function finish(string $status, string $note): void
    {
        $this->status = $status;
        $this->note = mb_substr($note, 0, 255);
        $this->done_at = time();
        $this->save(false);
    }

    public static function statusLabels(): array
    {
        return [self::NEW => \Yii::t('medadmin', 'принято'), self::DONE => \Yii::t('medadmin', 'выполняется'), self::ERROR => \Yii::t('medadmin', 'не выполнено')];
    }

    public function afterSave($insert, $changedAttributes)
    {
        parent::afterSave($insert, $changedAttributes);
        if ($insert && $this->status === self::NEW) {
            \common\components\notify\StaffEvents::requestCreated($this); // заявка пациента мед.администраторам
        }
    }
}
