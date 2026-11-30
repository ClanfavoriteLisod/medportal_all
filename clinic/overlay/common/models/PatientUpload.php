<?php

namespace common\models;

use common\components\upload\UploadStatus;
use yii\db\ActiveRecord;

/**
 * Отправка пациента, забранная с портала. Файл — в хранилище «буфер» (storage_code); решение принимает медадмин.
 *
 * @property int $id
 * @property string $upload_uid
 * @property int $patient_id
 * @property string|null $moid
 * @property string $kind study | document
 * @property string $filename
 * @property int $size
 * @property string $storage_key
 * @property string|null $storage_code
 * @property string|null $result_key (не используется: приведённый PDF хранится локально)
 * @property string|null $local_path имя проверенного файла в каталоге upload-spool на сервере клиники
 * @property int|null $result_size
 * @property string $status см. UploadStatus
 * @property string|null $archive_password пароль архива от пациента, зашифрован (SecretBox)
 * @property string|null $doc_type тип документа (из формы пациента)
 * @property string|null $doc_date дата документа или исследования (из формы)
 * @property string|null $comment комментарий пациента
 * @property string|null $modality модальность (из формы, необязательно)
 * @property string|null $clinic_name клиника, где проводилось исследование (из формы)
 * @property string|null $reject_code password_required — отказ из-за пароля архива: файл оставлен в буфере, пациент может добавить пароль и отправить заново
 * @property string|null $sha256
 * @property string|null $report JSON: итог проверки
 * @property string|null $reason причина (для медадмина)
 * @property string|null $patient_reason причина, которую видит пациент
 * @property int $attempts
 * @property int|null $retry_after
 * @property string|null $error
 * @property int $result_sent сообщили порталу текущее состояние
 * @property int|null $decided_by
 * @property int|null $decided_at
 * @property int|null $uploaded_at
 * @property int|null $patient_removed_at пациент убрал отправку на портале (файл в буфере удалён порталом)
 * @property int|null $queue_claimed_at очередь программы загрузки в PACS: когда взята в работу
 * @property string|null $queue_client чем взята (имя компьютера)
 * @property string|null $queue_error последняя ошибка программы
 * @property int|null $queue_error_at
 * @property int $created_at
 * @property int $updated_at
 */
class PatientUpload extends ActiveRecord
{
    /** В БД тексты ошибок и причин пишутся кодами (Tr::store), на язык интерфейса их переводит Tr::out при выводе. */
    public function beforeSave($insert)
    {
        \common\components\i18n\Tr::storeAttrs($this, ['error', 'queue_error', 'reason']);

        return parent::beforeSave($insert);
    }

    public static function tableName()
    {
        return '{{%patient_upload}}';
    }

    public function plainPassword(): ?string
    {
        return $this->archive_password === null || $this->archive_password === '' ? null : \common\components\security\SecretBox::decrypt($this->archive_password);
    }

    /** Пароль больше не нужен (отправка рассмотрена или удалена) — стереть. */
    public function forgetPassword(): void
    {
        $this->archive_password = null;
    }

    public function report(): array
    {
        $r = $this->report === null || $this->report === '' ? [] : json_decode($this->report, true);

        return is_array($r) ? $r : [];
    }

    /**
     * Почему исследование может быть чужим (русские тексты для Tr::out): ФИО или дата рождения в снимках не совпадают с пациентом
     * либо в архиве снимки разных пациентов. Для старых записей — по тексту предупреждений отчёта.
     *
     * @return string[]
     */
    public function identityIssues(): array
    {
        $r = $this->report();
        if (isset($r['identity']) && is_array($r['identity'])) {
            return array_values($r['identity']);
        }
        $out = [];
        foreach ((array) ($r['warnings'] ?? []) as $w) {
            if (preg_match('/^(ФИО в снимках|Дата рождения в снимках|В архиве снимки с разными данными)/u', (string) $w) === 1) {
                $out[] = (string) $w;
            }
        }

        return $out;
    }

    /** Исследование из отправки, которое уже есть в PACS (или перенесено): к нему ведёт кнопка «К исследованию». Нет кнопки, если данные пациента в снимках не сходятся. */
    public function studyUid(): ?string
    {
        if ($this->kind !== UploadStatus::KIND_STUDY || $this->patient_id === null || $this->identityIssues() !== []) { // возможно, чужое исследование — в карточке этого пациента его нет, кнопку не показываем
            return null;
        }
        foreach ((array) ($this->report()['studies'] ?? []) as $s) {
            if (($s['known'] ?? null) === 'pacs' || $this->status === UploadStatus::DONE) {
                return (string) $s['uid'];
            }
        }

        return null;
    }

    /** Имя, под которым медадмин сохраняет файл: для приведённого документа — .pdf. */
    public function fileName(): string
    {
        return !empty($this->report()['normalized']) ? pathinfo($this->filename, PATHINFO_FILENAME) . '.pdf' : $this->filename;
    }

    /** Пациент убрал отправку на портале: портал удалил объект в буфере, у нас остаётся запись и (до срока хранения) копия на сервере клиники. */
    public function markRemovedByPatient(int $at): void
    {
        $resultKey = $this->result_key;
        $this->patient_removed_at = $at;
        $this->storage_key = '';
        $this->result_key = null;
        $this->updated_at = time();
        if (!$this->local_path) {
            $this->forgetPassword();
        }
        $this->save(false);
        if ($resultKey) {
            try {
                \common\components\storage\StorageRegistry::forCode($this->storage_code)->delete((string) $resultKey);
            } catch (\Throwable $e) {
                \Yii::warning('Не удалось удалить ' . $resultKey . ' из буфера: ' . $e->getMessage(), 'upload');
            }
        }
    }

    /** Файл ещё лежит в буфере или на сервере клиники (после срока хранения воркер его убирает, запись остаётся историей). */
    public function hasFile(): bool
    {
        return ($this->local_path !== null && $this->local_path !== '') || (string) $this->storage_key !== '';
    }

    /** Файл можно скачать или посмотреть: отправка проверена (ждёт решения, принята, перенесена, отклонена, дубликат), а файл ещё не убран по сроку. */
    public function canFetch(): bool
    {
        return in_array($this->status, [\common\components\upload\UploadStatus::REVIEW, \common\components\upload\UploadStatus::ACCEPTED, \common\components\upload\UploadStatus::DONE, \common\components\upload\UploadStatus::REJECTED, \common\components\upload\UploadStatus::DUPLICATE], true) && $this->hasFile();
    }

    /**
     * До какого момента файл лежит в буфере (его убирает воркер, запись остаётся историей); null — бессрочно (срок в настройках не задан) или файла нет.
     * Ждёт решения — buffer.retention_days от последнего изменения; решение принято (принято, перенесено, отклонено, дубликат) — buffer.keep_days от решения,
     * а у дубликата и отклонённого проверкой решения нет, считается от последнего изменения (как это делает воркер).
     */
    public function keepUntil(): ?int
    {
        if (!$this->hasFile()) {
            return null;
        }
        $settings = \Yii::$app->settings;
        if ($this->status === \common\components\upload\UploadStatus::REVIEW) {
            $days = (int) $settings->get('buffer.retention_days');

            return $days > 0 ? (int) $this->updated_at + $days * 86400 : null;
        }
        if (!in_array($this->status, [\common\components\upload\UploadStatus::ACCEPTED, \common\components\upload\UploadStatus::DONE, \common\components\upload\UploadStatus::REJECTED, \common\components\upload\UploadStatus::DUPLICATE], true)) {
            return null;
        }
        $days = (int) $settings->get('buffer.keep_days');

        return $days > 0 ? (int) ($this->decided_at ?? $this->updated_at) + $days * 86400 : null;
    }

    /** Можно ли открыть файл прямо в браузере (документ PDF, JPG, PNG): MIME для просмотра или null. Исследования (ZIP) не просматриваются. */
    public function previewMime(): ?string
    {
        if ($this->kind !== 'document') {
            return null;
        }

        return ['pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png'][strtolower(pathinfo($this->fileName(), PATHINFO_EXTENSION))] ?? null;
    }

    /** Отклонено медадмином (а не проверкой) — файлы сохранены, отправку можно вернуть на рассмотрение. */
    public function rejectedByAdmin(): bool
    {
        return $this->status === UploadStatus::REJECTED && $this->decided_by !== null;
    }

    public function statusLabel(): string
    {
        return \Yii::t('medadmin', UploadStatus::labelsRu()[$this->status] ?? $this->status);
    }

    /** @var bool|null */
    private static $sectionVisible;

    /**
     * Показывать ли разделы «От пациентов» (меню) и «От пациента» (карточка): приём включён настройкой upload.enabled, либо остались
     * отправки, которые ещё не рассмотрены (иначе выключение приёма спрятало бы то, что медадминистратору нужно решить).
     */
    public static function sectionVisible(): bool
    {
        if (self::$sectionVisible === null) {
            self::$sectionVisible = (bool) \Yii::$app->settings->get('upload.enabled')
                || static::find()->where(['status' => ['uploaded', 'checking', 'review', 'accepted']])->exists();
        }

        return self::$sectionVisible;
    }

    public function afterSave($insert, $changedAttributes)
    {
        parent::afterSave($insert, $changedAttributes);
        if ($insert) {
            \common\components\notify\StaffEvents::uploadCreated($this); // «пациент прислал…» мед.администраторам
        }
    }
}
