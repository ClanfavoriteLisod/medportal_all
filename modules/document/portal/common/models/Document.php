<?php

namespace common\models;

use Yii;
use yii\db\ActiveRecord;

/**
 * Документ пациента на портале (передан клиникой).
 *
 * @property string $document_uid
 * @property int $patient_id
 * @property string $doc_type description | conclusion | discharge | prescription | other
 * @property string $doc_date
 * @property string|null $comment
 * @property string $filename
 * @property string $mime
 * @property int $size
 * @property string $storage_key
 * @property string|null $storage_code код профиля хранилища (пусто — по умолчанию)
 * @property int $published
 * @property int|null $expires_at
 * @property string|null $type_labels подписи типа из списка клиники: JSON язык => подпись (null — встроенный тип)
 * @property int $from_patient документ прислал сам пациент (принят мед.администратором): подпись «надіслано вами»
 */
class Document extends ActiveRecord
{
    public static function tableName()
    {
        return '{{%document}}';
    }

    /** Названия типов для пациента на языке запроса (словарь `portal`). */
    public static function typeLabels(): array
    {
        return ['description' => Yii::t('portal', 'Описание исследования'), 'conclusion' => Yii::t('portal', 'Заключение'), 'discharge' => Yii::t('portal', 'Выписка'), 'prescription' => Yii::t('portal', 'Назначение'), 'other' => Yii::t('portal', 'Другое')];
    }

    public function getTypeLabel(): string
    {
        // тип из списка клиники — подпись, присланная с документом (на языке пациента); встроенные — словарь портала
        $own = $this->type_labels !== null && $this->type_labels !== '' ? json_decode((string) $this->type_labels, true) : null;
        if (is_array($own) && ($t = \common\components\lists\Lists::translate(array_map('strval', $own))) !== '') {
            return $t;
        }

        return self::typeLabels()[$this->doc_type] ?? $this->doc_type;
    }

    public function isExpired(?int $now = null): bool
    {
        return $this->expires_at !== null && (int) $this->expires_at <= ($now ?? time());
    }

    /** Документ можно показывать пациенту и отдавать файл: опубликован и срок хранения не вышел. */
    public function isVisible(?int $now = null): bool
    {
        return (int) $this->published === 1 && !$this->isExpired($now);
    }

    /** Документы пациента, видимые ему (опубликованные, срок не вышел), новые сверху. @return self[] */
    public static function visibleFor(int $patientId, ?int $now = null): array
    {
        $now ??= time();

        return static::find()->where(['patient_id' => $patientId, 'published' => 1])
            ->andWhere(['or', ['expires_at' => null], ['>', 'expires_at', $now]])
            ->orderBy(['doc_date' => SORT_DESC, 'created_at' => SORT_DESC])->all();
    }

    /**
     * Видимые документы пациента, сгруппированные по исследованиям (П-14): study_uid => Document[].
     *
     * @param string[] $studyUids
     * @return array<string,self[]>
     */
    public static function forStudies(int $patientId, array $studyUids, ?int $now = null): array
    {
        if ($studyUids === []) {
            return [];
        }
        $now ??= time();
        $rows = (new \yii\db\Query())->select(['ds.study_uid', 'ds.document_uid'])->from(['ds' => '{{%document_study}}'])
            ->innerJoin(['d' => static::tableName()], 'd.document_uid = ds.document_uid')
            ->where(['ds.study_uid' => $studyUids, 'd.patient_id' => $patientId, 'd.published' => 1])
            ->andWhere(['or', ['d.expires_at' => null], ['>', 'd.expires_at', $now]])->all();
        if ($rows === []) {
            return [];
        }
        $docs = static::find()->where(['document_uid' => array_unique(array_column($rows, 'document_uid'))])->orderBy(['doc_date' => SORT_DESC])->indexBy('document_uid')->all();
        $out = [];
        foreach ($rows as $r) {
            if (isset($docs[$r['document_uid']])) {
                $out[$r['study_uid']][] = $docs[$r['document_uid']];
            }
        }

        return $out;
    }
}
