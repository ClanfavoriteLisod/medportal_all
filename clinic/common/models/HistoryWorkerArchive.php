<?php

namespace common\models;

use yii\db\ActiveRecord;

/**
 * След удалённого архива исследования (история воркеров «Упаковка архивов» и «Выгрузка в хранилище»).
 *
 * @property int $id
 * @property int $archive_id
 * @property int|null $job_id
 * @property int|null $patient_id
 * @property string $study_iuid
 * @property string|null $name
 * @property int|null $size
 * @property string $status как закончилась упаковка (queued | running | ready | error)
 * @property string $upload_status как закончилась выгрузка (pending | uploading | uploaded | error)
 * @property string|null $error
 * @property string|null $upload_error
 * @property int $created_at
 * @property int|null $finished_at
 * @property int|null $uploaded_at
 * @property int $removed_at
 * @property string|null $reason почему удалён (русский текст, Tr::out)
 */
class HistoryWorkerArchive extends ActiveRecord
{
    /** В БД тексты ошибок и причин пишутся кодами (Tr::store), на язык интерфейса их переводит Tr::out при выводе. */
    public function beforeSave($insert)
    {
        \common\components\i18n\Tr::storeAttrs($this, ['error', 'upload_error', 'reason']);

        return parent::beforeSave($insert);
    }

    /** Причины удаления архива воркером сроков хранения (как их пишет RetentionService). */
    public const RETENTION_REASONS = ['удалён по сроку хранения', 'скрытый архив удалён по сроку'];

    /** Причины удаления по сроку хранения, как они лежат в БД: кодами и (у старых записей) русским текстом. */
    public static function retentionReasons(): array
    {
        $list = [];
        foreach (self::RETENTION_REASONS as $ru) {
            $list[] = \common\components\i18n\Tr::codeOf($ru) ?? $ru;
            $list[] = $ru;
        }

        return array_values(array_unique($list));
    }

    /** Последнее удаление архива исследования по сроку хранения, если с тех пор архива нет (иначе null). */
    public static function retentionRemoval(int $patientId, string $iuid): ?self
    {
        $who = $patientId > 0 ? ['patient_id' => $patientId] : [];
        if ($patientId > 0 && \Yii::$app instanceof \yii\web\Application) {
            // карточка пациента: по всем его исследованиям — два запроса на пациента, а не три на каждое исследование
            if (isset(StudyArchive::latestByStudy($patientId)[$iuid])) {
                return null;
            }
            self::$removals[$patientId] ??= (function () use ($patientId): array {
                $out = [];
                foreach (static::find()->where(['patient_id' => $patientId])->orderBy(['removed_at' => SORT_ASC, 'id' => SORT_ASC])->all() as $r) {
                    $out[(string) $r->study_iuid] = $r; // остаётся самое последнее удаление
                }

                return $out;
            })();
            $last = self::$removals[$patientId][$iuid] ?? null;

            return $last !== null && in_array((string) $last->reason, self::retentionReasons(), true) ? $last : null;
        }
        if (StudyArchive::find()->where(['study_iuid' => $iuid] + $who)->exists()) {
            return null;
        }

        // берём самое последнее удаление: если после срока архив убрали иначе (отмена решения, администратор), это уже не «удалён по сроку»
        $last = static::find()->where(['study_iuid' => $iuid] + $who)->orderBy(['removed_at' => SORT_DESC, 'id' => SORT_DESC])->one();

        return $last !== null && in_array((string) $last->reason, self::retentionReasons(), true) ? $last : null;
    }

    /** @var array<int, array<string, self>> */
    private static array $removals = [];

    public static function tableName()
    {
        return '{{%history_worker_archive}}';
    }
}
