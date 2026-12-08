<?php

declare(strict_types=1);

namespace common\components\document;

use common\components\i18n\Tr;
use common\components\pacs\ArchiveUploadService;
use common\components\storage\StorageCheck;
use common\components\storage\StorageRegistry;
use common\components\sync\PortalCommand;
use common\components\sync\PortalPublisher;
use common\models\Patient;
use common\models\PatientDocument;
use common\models\PortalServer;
use Yii;

/**
 * Облачная копия документа: выгрузка ТЕКУЩЕЙ версии в хранилище «данные», команда порталу, повторная выгрузка и удаление объекта.
 * Сбой облака документ не теряет: он остаётся «не опубликован» и публикуется повторно кнопкой. Вызывается из `DocumentService`
 * (загрузка, замена, публикация, прикрепление), из `DocumentController` («Вивантажити заново»).
 */
class DocumentCloud
{
    /**
     * Облачная копия (если её нет и документ показывается пациенту) и команда порталу. Портал не настроен — ничего не делает.
     * Ошибка облака не пробрасывается: документ остаётся сохранённым, статус «не опубликован».
     *
     * @return string|null текст ошибки облака
     */
    public function sync(PatientDocument $doc, bool $ensureCloud): ?string
    {
        if (PortalServer::current() === null || $doc->deleted_at !== null) {
            return null;
        }
        // скрыт по сроку хранения — пока мед.администратор не вернёт (иначе любая правка снова показала бы его пациенту); удалён по сроку — только осознанной повторной выгрузкой
        if ($doc->retention_state === \common\components\retention\RetentionPolicy::STATE_HIDDEN || ($doc->retention_state === \common\components\retention\RetentionPolicy::STATE_DELETED && !$ensureCloud)) {
            return null;
        }
        try {
            if (!$doc->cloudCurrent() && $doc->published && $ensureCloud) {
                $this->uploadCloud($doc);
            }
            if (PortalPublisher::document($doc) && $doc->published) {
                // внешний источник может не уведомлять (напр. «Документы из МИС» при автоматической публикации — по настройкам модуля)
                $notify = DocumentSources::for($doc)?->notifyChannels($doc) ?? ['sms' => true, 'email' => true];
                if ($notify['sms']) {
                    \common\components\sms\SmsQueue::newDocument(Patient::findOne((int) $doc->patient_id), (string) $doc->uid); // одна SMS на документ
                }
                try {
                    if ($notify['email']) {
                        \common\components\email\EmailQueue::newDocument(Patient::findOne((int) $doc->patient_id), (string) $doc->uid, (string) $doc->doc_date, null, $doc->expires_at !== null ? (int) $doc->expires_at : null); // и одно письмо
                    }
                } catch (\Throwable $e) {
                    Yii::warning('Очередь писем: ' . $e->getMessage(), 'portal');
                }
            }
        } catch (\Throwable $e) {
            Yii::warning('Документ ' . $doc->uid . ': ' . $e->getMessage(), 'portal');

            return mb_strimwidth($e->getMessage(), 0, 300, '…');
        }

        return null;
    }

    /** Кладёт текущую версию в хранилище «данные» и проверяет размер. */
    public function uploadCloud(PatientDocument $doc): void
    {
        $handler = DocumentSources::for($doc);
        $tmp = null;
        if ($handler !== null) {
            // внешний источник: файл собирается сейчас и кладётся только в облако
            [$bytes, $name] = $handler->content($doc);
            $tmp = tempnam(\common\components\storage\WorkDir::tmp(), 'dsrc');
            file_put_contents($tmp, $bytes);
            $info = DocumentFile::inspect($tmp, $name, PHP_INT_MAX);
            $doc->filename = $info['filename'];
            $doc->mime = $info['mime'];
            $doc->size = $info['size'];
            $doc->sha256 = $info['sha256'];
            \common\models\PatientDocumentVersion::updateAll(['filename' => $info['filename'], 'mime' => $info['mime'], 'size' => $info['size'], 'sha256' => $info['sha256']],
                ['document_id' => $doc->id, 'version' => $doc->version]);
            $path = $tmp;
        } else {
            $path = DocumentFiles::localPath($doc);
        }
        try {
            $this->putCloud($doc, $path, $handler === null);
        } finally {
            if ($tmp !== null) {
                @unlink($tmp);
            }
        }
    }

    private function putCloud(PatientDocument $doc, string $path, bool $local): void
    {
        if (!is_file($path)) {
            throw new DocumentException(Yii::t('medadmin', 'Оригинал файла не найден на сервере клиники.'));
        }
        $key = StorageKeys::document(Patient::findOne((int) $doc->patient_id)?->moid, (int) $doc->patient_id, (string) $doc->uid, (int) $doc->version, PortalCommand::DOC_MIME[$doc->mime] ?? 'bin');
        try {
            $code = StorageRegistry::codeForUpload('document'); // новая выгрузка — в хранилище назначения «Документы пациентов» (не задано — ошибка)
            $storage = StorageRegistry::forCode($code);
        } catch (\Throwable $e) {
            throw new DocumentException($e->getMessage());
        }
        $previous = $doc->storage_key;
        $previousCode = $doc->storage_code;
        $storage->putFile($key, $path, ['contentType' => $doc->mime]);
        if ($storage->size($key) !== (int) filesize($path)) {
            $storage->delete($key);
            throw new DocumentException(Yii::t('medadmin', 'Размер файла в хранилище не совпал с оригиналом.'));
        }
        $now = time();
        $doc->storage_key = $key;
        $doc->storage_code = $code;
        $doc->cloud_version = (int) $doc->version;
        $doc->cloud_uploaded_at = $now;
        $doc->retention_state = null; // новая облачная копия — срок хранения начинается заново
        $doc->retention_at = null;
        $doc->extended_count = 0;
        $s = Yii::$app->settings;
        $doc->expires_at = ArchiveUploadService::expiresAt($now, \common\components\retention\RetentionPolicy::documentRetentionDays((string) $doc->source, ['storage_days' => (int) $s->get('storage.retention_days'), 'mode' => (string) $s->get('upload.doc_retention'), 'days' => (int) $s->get('upload.doc_retention_days')]), 'upload');
        $doc->updated_at = $now;
        $doc->save(false);
        if ($previous !== null && $previous !== '' && $previous !== $key) {
            self::dropCloud($previous, $previousCode); // заменённая версия в облаке больше не нужна (в истории она остаётся на сервере клиники)
        }
        if ($local && (bool) $s->get('document.delete_local_after_upload')) {
            @unlink($path); // файл проверен в хранилище: локальный оригинал текущей версии не нужен
            \common\models\PatientEvent::document((int) $doc->patient_id, (int) $doc->id, 'local_deleted', Tr::src('локальный оригинал удалён после выгрузки в хранилище'));
        }
    }

    /**
     * Выгрузить облачную копию заново (после смены или потери хранилища): оригинал берётся с сервера клиники, ключ новый, портал получает новую ссылку.
     *
     * @return string|null текст ошибки
     */
    public function reuploadCloud(PatientDocument $doc): ?string
    {
        DocumentService::assertActive($doc);
        if (DocumentSources::for($doc) === null && !is_file(DocumentFiles::localPath($doc))) {
            return Yii::t('medadmin', 'Оригинал файла не найден на сервере клиники.'); // облачная копия — единственная: не трогаем её
        }
        $old = $doc->storage_key;
        $oldCode = $doc->storage_code;
        $doc->storage_key = null;
        $doc->storage_code = null;
        $doc->cloud_version = null;
        $doc->cloud_uploaded_at = null;
        $doc->expires_at = null;
        $doc->updated_at = time();
        $doc->save(false);
        StorageCheck::dropQuietly($old, $oldCode);
        \common\models\PatientEvent::document((int) $doc->patient_id, (int) $doc->id, 'reupload', Tr::src('повторная выгрузка в хранилище'));

        return $this->sync($doc, true);
    }

    /** Удаляет объект из облачного хранилища; ошибки хранилища не пробрасываются (объект мог быть уже удалён). */
    public static function dropCloud(?string $key, ?string $code = null): void
    {
        StorageCheck::dropQuietly($key, $code);
    }
}
