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
 * @property string $state new | no_patient | skipped | taken | deleted | error
 * @property int|null $document_id наш документ пациента
 * @property string|null $taken_by auto | user
 * @property string|null $src_hash отпечаток источника (HTML + настройки) — изменился в МИС → документ собирается заново
 * @property string|null $error
 * @property int|null $changed_at последнее изменение в МИС (по журналу)
 * @property int $created_at
 * @property int $updated_at
 */
class MisdocItem extends ActiveRecord
{
    public const NEW = 'new';
    public const NO_PATIENT = 'no_patient';
    public const SKIPPED = 'skipped';
    public const TAKEN = 'taken';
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
        return [self::NEW => 'новый', self::NO_PATIENT => 'нет пациента у нас', self::SKIPPED => 'не берётся (правила)', self::TAKEN => 'в карточке',
            self::DELETED => 'удалён из МИС', self::ERROR => 'ошибка'];
    }
}
