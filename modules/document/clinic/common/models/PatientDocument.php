<?php

namespace common\models;

use yii\db\ActiveRecord;

/**
 * Документ пациента (выписка, назначение, заключение…). Файл — в хранилище «данные»; привязки к исследованиям — по Study UID (А-16).
 *
 * @property int $id
 * @property string $uid
 * @property int $patient_id
 * @property string $doc_type
 * @property string $doc_date
 * @property string|null $comment
 * @property string $filename
 * @property string $mime
 * @property int $size
 * @property string|null $sha256
 * @property string|null $storage_key
 * @property string|null $storage_code код профиля хранилища облачной копии (пусто — прежнее, из файла настроек)
 * @property int|null $cloud_version
 * @property int|null $cloud_uploaded_at
 * @property int $version
 * @property int $published
 * @property int $uploaded_at
 * @property int|null $expires_at
 * @property int|null $created_by
 * @property int $created_at
 * @property int $updated_at
 * @property int|null $deleted_at
 * @property int|null $deleted_by
 * @property int|null $files_purged_at
 * @property string $source clinic — загружено клиникой; patient — прислано самим пациентом и принято мед.администратором; иное — внешний источник (модуль-плагин, DocumentSources), напр. mis — «Документы из МИС»
 * @property string|null $source_ref документ во внешнем источнике (у mis — «<подразделение>:<DocumentID>»)
 * @property int|null $upload_id отправка пациента (patient_upload.id), из которой создан документ
 * @property string|null $retention_state NULL — хранится; hidden — скрыто от пациента по сроку; deleted — удалено из хранилища по сроку; pinned — бессрочно (администратор)
 * @property int|null $retention_at когда перешло в retention_state
 * @property int $extended_count сколько раз срок продлён автоматически
 * @property int $open_count сколько раз пациент скачал/открыл (по событиям портала)
 * @property int|null $first_open_at
 * @property int|null $last_open_at
 */
class PatientDocument extends ActiveRecord
{
    public static function tableName()
    {
        return '{{%patient_document}}';
    }

    /**
     * Типы, которые можно выбрать: список `document.types` (модуль «Списки», вид «Значения»: код => подпись на языке сотрудника),
     * не выбран — встроенные. Код хранится в doc_type и уходит порталу.
     *
     * @return array<string,string>
     */
    public static function typeLabels(): array
    {
        return \common\components\lists\Lists::values('document.types') ?? self::builtinTypeLabels();
    }

    /** Подписи типа на всех языках для портала (из списка; встроенные портал переводит сам — null). @return array<string,string>|null */
    public static function typeTexts(string $code): ?array
    {
        $t = \common\components\lists\Lists::valueTexts('document.types');

        return $t !== null && isset($t[$code]) && $t[$code] !== [] ? $t[$code] : null;
    }

    /** Встроенные типы (до списков и когда список не выбран). @return array<string,string> */
    public static function builtinTypeLabels(): array
    {
        return ['description' => \Yii::t('medadmin', 'Описание исследования'), 'conclusion' => \Yii::t('medadmin', 'Заключение'), 'discharge' => \Yii::t('medadmin', 'Выписка'), 'prescription' => \Yii::t('medadmin', 'Назначения'), 'other' => \Yii::t('medadmin', 'Другое')];
    }

    public function getTypeLabel(): string
    {
        // тип, убранный из списка, у старых документов — встроенная подпись или код
        return self::typeLabels()[$this->doc_type] ?? self::builtinTypeLabels()[$this->doc_type] ?? $this->doc_type;
    }

    public function getVersions()
    {
        return $this->hasMany(PatientDocumentVersion::class, ['document_id' => 'id'])->orderBy(['version' => SORT_DESC]);
    }

    public function getLinks()
    {
        return $this->hasMany(PatientDocumentStudy::class, ['document_id' => 'id']);
    }

    /** @return string[] Study UID прикреплённых исследований */
    public function studyUids(): array
    {
        return PatientDocumentStudy::find()->select('study_iuid')->where(['document_id' => $this->id])->orderBy(['attached_at' => SORT_ASC, 'study_iuid' => SORT_ASC])->column();
    }

    /** В облаке лежит копия именно текущей версии файла. */
    public function cloudCurrent(): bool
    {
        return $this->storage_key !== null && $this->storage_key !== '' && (int) $this->cloud_version === (int) $this->version;
    }

    public function isExpired(?int $now = null): bool
    {
        return $this->expires_at !== null && (int) $this->expires_at <= ($now ?? time());
    }

    /** Состояние в команде для портала. */
    public function portalPayload(): array
    {
        return \common\components\sync\PortalPublisher::documentPayload($this->attributes, $this->studyUids());
    }
}
