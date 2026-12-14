<?php
// namespace common\models

declare(strict_types=1);

namespace common\models;

use yii\db\ActiveRecord;

/**
 * Видео процедуры на портале (передано клиникой командой video.upsert). Пациент видит только опубликованное, срок которого не вышел.
 *
 * @property string $video_uid
 * @property int $patient_id
 * @property string $title
 * @property string|null $titles JSON язык (uk, ru, en) => название — если клиника взяла название из списка частых
 * @property int|null $recorded_at
 * @property int|null $duration секунд
 * @property int|null $width
 * @property int|null $height
 * @property int $size
 * @property string $storage_key
 * @property string|null $poster_key
 * @property string|null $storage_code
 * @property int $published
 * @property int|null $expires_at
 * @property int $created_at
 * @property int $updated_at
 */
class Video extends ActiveRecord
{
    public static function tableName()
    {
        return '{{%video_record}}';
    }

    public function isVisible(?int $now = null): bool
    {
        return (int) $this->published === 1 && ($this->expires_at === null || (int) $this->expires_at > ($now ?? time()));
    }

    /** Видимые пациенту видео, новые сверху. @return self[] */
    public static function visibleFor(int $patientId, ?int $now = null): array
    {
        if (static::getDb()->getTableSchema(static::tableName()) === null) {
            return []; // миграции портала ещё не выполнены
        }

        return static::find()->where(['patient_id' => $patientId, 'published' => 1])
            ->andWhere(['or', ['expires_at' => null], ['>', 'expires_at', $now ?? time()]])
            ->orderBy(['recorded_at' => SORT_DESC, 'created_at' => SORT_DESC])->all();
    }

    /** Есть ли у пациента видимые видео (пункт меню «Відео»). */
    public static function hasVisible(int $patientId): bool
    {
        if (static::getDb()->getTableSchema(static::tableName()) === null) {
            return false;
        }

        return static::find()->where(['patient_id' => $patientId, 'published' => 1])
            ->andWhere(['or', ['expires_at' => null], ['>', 'expires_at', time()]])->exists();
    }

    /** Название на языке страницы (из переводов списка частых названий), иначе как написала клиника. */
    public function titleText(?string $lang = null): string
    {
        $all = $this->titles !== null && $this->titles !== '' ? json_decode($this->titles, true) : null;
        $want = substr($lang ?? \Yii::$app->language, 0, 2);
        if (is_array($all) && isset($all[$want]) && is_string($all[$want]) && $all[$want] !== '') {
            return $all[$want];
        }

        return (string) $this->title;
    }

    /** Длительность «1:02:03» / «12:34». */
    public function durationText(): string
    {
        $s = (int) $this->duration;
        if ($s <= 0) {
            return '';
        }

        return $s >= 3600 ? sprintf('%d:%02d:%02d', intdiv($s, 3600), intdiv($s % 3600, 60), $s % 60) : sprintf('%d:%02d', intdiv($s, 60), $s % 60);
    }

    /** Имя файла для скачивания: дата и название. */
    public function fileName(): string
    {
        $t = trim(preg_replace('/[^\p{L}\p{N} ._-]+/u', ' ', $this->titleText()) ?? '');

        return ($this->recorded_at ? date('Y-m-d', (int) $this->recorded_at) . ' ' : '') . mb_substr($t !== '' ? $t : 'video', 0, 80) . '.mp4';
    }
}
