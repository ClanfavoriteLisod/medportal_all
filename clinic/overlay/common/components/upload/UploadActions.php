<?php

declare(strict_types=1);

namespace common\components\upload;

use common\components\i18n\Tr;
use common\components\action\ActionException;
use common\components\storage\StorageRegistry;
use common\models\PatientEvent;
use common\models\PatientUpload;
use Yii;

/**
 * Решения мед.администратора по отправкам пациентов (исследования ZIP и документы): принять, отклонить, вернуть на рассмотрение,
 * «Перенесено», убрать из списка, получить файл. Общий код страницы «Від пацієнтів» (UploadController) и API (/api/v1).
 * Успех — строка-сообщение для показа, отказ — ActionException (409 — сейчас невозможно, 404 — нет такой отправки).
 */
final class UploadActions
{
    /** Фильтры списка → статусы. */
    public const FILTERS = [
        'open' => [UploadStatus::UPLOADED, UploadStatus::CHECKING, UploadStatus::REVIEW, UploadStatus::ACCEPTED],
        'review' => [UploadStatus::REVIEW],
        'accepted' => [UploadStatus::ACCEPTED],
        'closed' => [UploadStatus::DONE, UploadStatus::REJECTED, UploadStatus::DUPLICATE, UploadStatus::FAILED],
    ];

    public static function find(int $id): PatientUpload
    {
        return PatientUpload::findOne($id) ?? throw new ActionException(Yii::t('medadmin', 'Отправка не найдена.'), 404);
    }

    /** Сколько отправок в каждом фильтре. @return array<string,int> */
    public static function counts(): array
    {
        $counts = [];
        foreach (self::FILTERS as $k => $statuses) {
            $counts[$k] = (int) PatientUpload::find()->where(['status' => $statuses])->count();
        }

        return $counts;
    }

    /**
     * Принять отправку. Документ при настройке upload.doc_accept_mode=documents сразу становится документом пациента, иначе — «принято»,
     * дальше файл переносят в PACS/МИС вручную.
     */
    public static function accept(PatientUpload $u, int $userId): string
    {
        if ($u->status !== UploadStatus::REVIEW) {
            throw new ActionException(Yii::t('medadmin', 'Принять можно только отправку, ожидающую решения.'));
        }
        if ($u->kind === UploadStatus::KIND_DOCUMENT && (string) Yii::$app->settings->get('upload.doc_accept_mode') === 'documents') {
            // документ от пациента сразу становится документом пациента («от пациента») и показывается ему на портале; файл из буфера больше не нужен
            try {
                $doc = (new \common\components\document\DocumentService())->createFromUpload($u, $userId);
            } catch (\Throwable $e) {
                throw new ActionException(Yii::t('medadmin', 'Не удалось добавить документ к документам пациента: {error}', ['error' => $e->getMessage()]));
            }
            self::decide($u, UploadStatus::DONE, $userId); // файл остаётся в буфере на срок buffer.keep_days (повторное скачивание), потом его уберёт воркер

            return Yii::t('medadmin', 'Принято: документ добавлен к документам пациента с пометкой «от пациента»{shown} В МИС при необходимости перенесите его вручную, скачав с карточки.', ['shown' => $doc->published ? Yii::t('medadmin', 'и показан ему на портале.') : Yii::t('medadmin', '(скрыт от пациента: см. настройку document.publish_on_upload).')]);
        }
        self::decide($u, UploadStatus::ACCEPTED, $userId);

        return Yii::t('medadmin', 'Принято. {next}', ['next' => $u->kind === UploadStatus::KIND_STUDY ? Yii::t('medadmin', 'Скачайте архив, загрузите исследование в PACS и нажмите «Перенесено».') : Yii::t('medadmin', 'Скачайте документ, перенесите его (в МИС) и нажмите «Перенесено».')]);
    }

    /** Отклонить с причиной (её увидит пациент). Файлы не удаляются: отклонённое можно вернуть. */
    public static function reject(PatientUpload $u, int $userId, string $reason): string
    {
        if (!in_array($u->status, [UploadStatus::REVIEW, UploadStatus::ACCEPTED], true)) {
            throw new ActionException(Yii::t('medadmin', 'Отклонить можно только отправку, ожидающую решения.'));
        }
        $reason = trim($reason);
        $u->reject_code = null;
        $u->patient_reason = mb_substr($reason !== '' ? $reason : Tr::src('Отклонено администратором. Обратитесь к своему администратору.') /* текст для пациента: русский, портал переводит на язык пациента */, 0, 300);
        $u->reason = $reason !== '' ? Tr::fmt('Отклонено мед.администратором: {reason}', ['reason' => mb_substr($reason, 0, 400)]) : Tr::src('Отклонено мед.администратором.');
        self::decide($u, UploadStatus::REJECTED, $userId); // файлы (в буфере и на сервере клиники) НЕ удаляются: уберёт «Убрать» или срок хранения

        return Yii::t('medadmin', 'Отклонено, пациент увидит причину. Файл сохранён: пока вы не нажали «Убрать» и не истёк срок хранения, отправку можно вернуть («Вернуть»); после возврата файл можно скачать.');
    }

    /** Вернуть отклонённую медадмином отправку на рассмотрение (файлы ещё сохранены). */
    public static function restore(PatientUpload $u, int $userId): string
    {
        if (!$u->rejectedByAdmin()) {
            throw new ActionException(Yii::t('medadmin', 'Вернуть можно только отправку, отклонённую мед.администратором.'));
        }
        $hasFile = UploadIntake::localPath($u) !== null;
        if (!$hasFile) {
            try {
                $hasFile = $u->storage_key !== '' && StorageRegistry::forCode($u->storage_code)->exists($u->storage_key);
            } catch (\Throwable $e) {
                $hasFile = false;
            }
        }
        if (!$hasFile) {
            throw new ActionException(Yii::t('medadmin', 'Файл уже удалён из хранилища (срок хранения истёк): вернуть нельзя, пациент должен прислать его заново.'));
        }
        $u->reason = null;
        $u->patient_reason = null;
        self::decide($u, UploadStatus::REVIEW, $userId);

        return Yii::t('medadmin', 'Возвращено на рассмотрение: теперь можно принять или отклонить заново. Пациент видит, что отправку снова рассматривают.');
    }

    /** «Перенесено» в PACS/МИС: файл остаётся в буфере на срок buffer.keep_days (повторное скачивание), потом его уберёт воркер. */
    public static function done(PatientUpload $u, int $userId): string
    {
        if ($u->status !== UploadStatus::ACCEPTED) {
            throw new ActionException(Yii::t('medadmin', 'Отметить «Перенесено» можно только принятую отправку.'));
        }
        self::decide($u, UploadStatus::DONE, $userId);

        return Yii::t('medadmin', 'Отмечено как перенесённое. Файл ещё какое-то время можно скачать из буфера: срок задан настройкой «Сколько хранить файл в буфере после решения».');
    }

    /** Записи об отправках не удаляются: они остаются историей, а файл из буфера убирает воркер по сроку хранения (buffer.keep_days). */
    public static function delete(PatientUpload $u): string
    {
        throw new ActionException(Yii::t('medadmin', 'Записи об отправках не удаляются: они остаются историей, а файл убирает воркер по сроку хранения.'));
    }

    /**
     * Откуда взять файл: ['path'=>…] — локальная копия на сервере клиники (S3 повторно не читается), ['url'=>…] — ссылка на 15 минут из хранилища.
     *
     * @return array{path?:string,url?:string,name:string}
     */
    public static function source(PatientUpload $u, bool $inline = false): array
    {
        if (!$u->canFetch()) {
            throw new ActionException($u->hasFile() ? Yii::t('medadmin', 'Файл этой отправки сейчас недоступен.') : Yii::t('medadmin', 'Файл уже убран из буфера: срок хранения после решения истёк. Запись осталась как история.'));
        }
        $local = UploadIntake::localPath($u);
        if ($local !== null) {
            return ['path' => $local, 'name' => $u->fileName()];
        }
        try {
            $store = StorageRegistry::forCode($u->storage_code);
            if ((string) $u->storage_key === '' || !$store->exists($u->storage_key)) {
                // файла нет ни на сервере клиники, ни в бакете (убрали вручную): запоминаем это, кнопки «Скачать» и «Просмотр» исчезают, запись остаётся историей
                $u->local_path = null;
                $u->storage_key = '';
                $u->result_key = null;
                $u->updated_at = time();
                $u->save(false);
                throw new ActionException(Yii::t('medadmin', 'Файл не найден в буфере (его удалили вручную). Запись осталась как история.'), 404);
            }

            return ['url' => $store->presignDownload($u->storage_key, 900, $u->fileName(), $inline), 'name' => $u->fileName()];
        } catch (ActionException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new ActionException(Yii::t('medadmin', 'Не удалось получить ссылку: {error}', ['error' => $e->getMessage()]), 502);
        }
    }

    private static function decide(PatientUpload $u, string $status, int $userId): void
    {
        $old = $u->status;
        $u->status = $status;
        $u->decided_by = $userId;
        $u->decided_at = time();
        $u->updated_at = time();
        $u->result_sent = 0;
        $u->save(false);
        PatientEvent::log((int) $u->patient_id, 'upload', (string) $u->id, 'status', Tr::fmt('отправка «{name}»: {from} → {to}', ['name' => $u->fileName(), 'from' => UploadStatus::labelsRu()[$old] ?? $old, 'to' => UploadStatus::labelsRu()[$status] ?? $status]));
    }
}
