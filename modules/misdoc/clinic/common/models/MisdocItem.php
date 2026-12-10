<?php

namespace common\models;

use yii\db\ActiveRecord;

/**
 * Учёт документа МИС модулем «Документы из МИС» (spec/MIS-DOCS.md): один на документ МИС подразделения.
 *
 * @property int $id
 * @property int $branch_id
 * @property int $mis_doc_id
 * @property string|null $mis_patient ключ пациента в МИС
 * @property int|null $patient_id наш пациент (null — нет у нас)
 * @property int|null $template_id
 * @property int|null $version_id
 * @property string $title
 * @property string $kind вид (группа) шаблона в МИС
 * @property string $status статус утверждения в МИС ('' — без статуса)
 * @property int $forbidden «закрыт в МИС»
 * @property string|null $doc_date
 * @property string $state new | no_patient | skipped | taken | removed | deleted | error
 * @property int|null $document_id наш документ пациента
 * @property string|null $taken_by auto | user
 * @property string|null $src_hash отпечаток источника (HTML + настройки) — изменился в МИС → документ собирается заново
 * @property string|null $error
 * @property int|null $changed_at последнее изменение в МИС (по журналу)
 * @property string|null $published_by auto | user — кто опубликовал пациенту
 * @property string|null $hidden_reason unapproved — скрыт: в МИС снято подтверждение; staff — скрыл сотрудник (правила не публикуют снова); no_cabinet — правило не опубликовало: у пациента нет кабинета; no_rule — правила публикации не публикуют (hidden_info: none | hide:<правило> | mis:<правило>)
 * @property string|null $hidden_info «дата, кто» снятия подтверждения (история МИС)
 * @property int|null $hidden_at
 * @property int|null $sent_seen_at когда в журнале МИС видели отправку на почту
 * @property int|null $removed_at наш документ удалил сотрудник (state = removed)
 * @property int|null $removed_by
 * @property int $created_at
 * @property int $updated_at
 */
class MisdocItem extends ActiveRecord
{
    public const NEW = 'new';
    public const NO_PATIENT = 'no_patient';
    public const SKIPPED = 'skipped';
    public const TAKEN = 'taken';
    public const REMOVED = 'removed';
    public const DELETED = 'deleted';
    public const ERROR = 'error';

    public static function tableName(): string
    {
        return '{{%misdoc_item}}';
    }

    public function beforeSave($insert)
    {
        $now = time();
        if ($insert) {
            $this->created_at = $now;
        }
        $this->updated_at = $now;

        return parent::beforeSave($insert);
    }

    /** @return array<string,string> */
    public static function stateLabels(): array
    {
        return [self::NEW => 'новый', self::NO_PATIENT => 'нет пациента у нас', self::SKIPPED => 'не берётся (правила)', self::TAKEN => 'в карточке', self::REMOVED => 'удалён сотрудником у нас',
            self::DELETED => 'удалён из МИС', self::ERROR => 'ошибка'];
    }

    public function afterSave($insert, $changedAttributes)
    {
        parent::afterSave($insert, $changedAttributes);
        \common\components\misdoc\MisSource::forget();
    }
}
