<?php

declare(strict_types=1);

namespace common\components\document;

use common\components\i18n\Tr;
use common\components\storage\StorageRegistry;
use common\components\sync\PortalCommand;
use common\components\sync\PortalPublisher;
use common\models\Patient;
use common\models\PatientDocument;
use common\models\PatientDocumentStudy;
use common\models\PatientDocumentVersion;
use Yii;

/**
 * Документы пациента (ТЗ А-4, А-7…А-9, А-16, Син-4). Оригинал каждой версии хранится на сервере клиники (runtime/storage_disk/documents), облачная копия
 * ТЕКУЩЕЙ версии — в хранилище «данные» (для портала, на срок хранения). Цепочка при загрузке: проверка файла → оригинал на диск → запись в базе →
 * облачная копия (если документ показывается пациенту и портал настроен) → команда порталу в очередь. Сбой облака документ не теряет:
 * он остаётся «не опубликован» и публикуется повторно кнопкой.
 */
class DocumentService
{
    private ?DocumentCloud $cloud = null;

    /** Облачная часть документов (выгрузка копии текущей версии и команда порталу). */
    public function cloud(): DocumentCloud
    {
        return $this->cloud ??= new DocumentCloud();
    }

    /**
     * @param array{doc_type:string,doc_date:string,comment?:?string} $meta
     * @throws DocumentException
     */
    public function create(Patient $patient, array $meta, string $tmpPath, string $originalName, int $userId, ?bool $publish = null, array $extra = []): PatientDocument
    {
        [$path, $name, $temp] = $this->toPdf($tmpPath, $originalName);
        try {
            return $this->createStored($patient, $meta, $path, $name, $userId, $publish, $extra);
        } finally {
            if ($temp) {
                @unlink($path);
            }
        }
    }

    /**
     * Несколько фото (JPG, PNG) одним документом: общий PDF, по странице на фото в порядке списка (ТЗ А-4: «объединить фото в один PDF»).
     * Работает независимо от настройки convert_to_pdf — это явный выбор сотрудника. Имя — по первому файлу.
     *
     * @param array<int,array{0:string,1:string}> $files пары [путь, исходное имя]
     * @throws DocumentException
     */
    public function createMerged(Patient $patient, array $meta, array $files, int $userId, ?bool $publish = null, array $extra = []): PatientDocument
    {
        $paths = [];
        foreach ($files as [$path, $name]) {
            $mime = is_file($path) ? DocumentFile::detect((string) file_get_contents($path, false, null, 0, 1024)) : null;
            if ($mime !== 'image/jpeg' && $mime !== 'image/png') {
                throw new DocumentException(Yii::t('medadmin', '«{name}»: объединять можно только JPG и PNG.', ['name' => $name]));
            }
            $paths[] = $path;
        }
        $first = (string) pathinfo(str_replace('\\', '/', (string) $files[0][1]), PATHINFO_FILENAME);
        $tmp = tempnam(\common\components\storage\WorkDir::tmp(), 'dpdf');
        try {
            file_put_contents($tmp, ImageToPdf::convertMany($paths));

            return $this->createStored($patient, $meta, $tmp, $first . ' (' . count($paths) . ' ' . Yii::t('medadmin', 'стр.') . ').pdf', $userId, $publish, $extra);
        } finally {
            @unlink($tmp);
        }
    }

    /**
     * Фото и сканы (JPG, PNG) при загрузке приводятся к PDF (настройка document.convert_to_pdf): пациент и администратор всегда получают один формат.
     * PDF остаётся как есть. Возвращает [путь, имя, временный ли файл].
     *
     * @return array{0:string,1:string,2:bool}
     * @throws DocumentException
     */
    private function toPdf(string $path, string $name): array
    {
        if (!(bool) Yii::$app->settings->get('document.convert_to_pdf') || !is_file($path)) {
            return [$path, $name, false];
        }
        $mime = DocumentFile::detect((string) file_get_contents($path, false, null, 0, 1024));
        if ($mime !== 'image/jpeg' && $mime !== 'image/png') {
            return [$path, $name, false];
        }
        // расширение имени должно соответствовать содержимому (как и без конвертации): иначе файл всё равно будет отклонён
        $ext = strtolower((string) pathinfo($name, PATHINFO_EXTENSION));
        if (($ext === 'jpeg' ? 'jpg' : $ext) !== PortalCommand::DOC_MIME[$mime]) {
            return [$path, $name, false];
        }
        $pdf = ImageToPdf::convert($path);
        $tmp = tempnam(\common\components\storage\WorkDir::tmp(), 'dpdf');
        file_put_contents($tmp, $pdf);

        return [$tmp, (string) pathinfo(str_replace('\\', '/', $name), PATHINFO_FILENAME) . '.pdf', true];
    }

    private function createStored(Patient $patient, array $meta, string $tmpPath, string $originalName, int $userId, ?bool $publish = null, array $extra = []): PatientDocument
    {
        $type = (string) ($meta['doc_type'] ?? '');
        if (!isset(PatientDocument::typeLabels()[$type])) {
            throw new DocumentException(Yii::t('medadmin', 'Выберите тип документа.'));
        }
        $date = (string) ($meta['doc_date'] ?? '');
        if (!DocumentFile::validDate($date)) {
            throw new DocumentException(Yii::t('medadmin', 'Дата документа: формат ГГГГ-ММ-ДД, не позже завтрашнего дня.'));
        }
        $comment = trim((string) ($meta['comment'] ?? ''));
        if (mb_strlen($comment) > 500) {
            throw new DocumentException(Yii::t('medadmin', 'Комментарий: не более 500 символов.'));
        }
        $info = DocumentFile::inspect($tmpPath, $originalName, $this->maxBytes());
        $now = time();
        $doc = new PatientDocument([
            'uid' => bin2hex(random_bytes(16)), 'patient_id' => (int) $patient->id, 'doc_type' => $type, 'doc_date' => $date,
            'comment' => $comment !== '' ? $comment : null, 'filename' => $info['filename'], 'mime' => $info['mime'], 'size' => $info['size'],
            'sha256' => $info['sha256'], 'version' => 1, 'published' => ($publish ?? (bool) Yii::$app->settings->get('document.publish_on_upload')) ? 1 : 0,
            'uploaded_at' => $now, 'created_by' => $userId, 'created_at' => $now, 'updated_at' => $now,
        ] + $extra); // extra: source/upload_id документа, присланного пациентом
        DocumentFiles::store($doc, $tmpPath);
        try {
            $tx = Yii::$app->db->beginTransaction();
            $doc->save(false);
            $this->addVersion($doc, $userId);
            $tx->commit();
        } catch (\Throwable $e) {
            if (isset($tx) && $tx->getIsActive()) {
                $tx->rollBack();
            }
            @unlink(DocumentFiles::localPath($doc));
            throw $e;
        }
        $this->cloud()->sync($doc, true);

        \common\models\PatientEvent::document((int) $doc->patient_id, (int) $doc->id, 'create', Tr::fmt('{what}: {file}', ['what' => ($extra['source'] ?? null) === 'patient' ? Tr::src('документ принят от пациента') : Tr::src('документ загружен'), 'file' => $doc->filename]));

        return $doc;
    }

    /**
     * Документ из внешнего источника без файла (DocumentSourceHandler, напр. «Документы из МИС»): файл собирается при открытии и публикации.
     * Не опубликован. $extra — source (обязательно, модуль-источник включён), source_ref и т.п.
     *
     * @param array{doc_type:string,doc_date:string,comment?:?string} $meta
     * @throws DocumentException
     */
    public function createExternal(Patient $patient, array $meta, string $filename, int $userId, array $extra): PatientDocument
    {
        if (DocumentSources::active((string) ($extra['source'] ?? '')) === null) {
            throw new DocumentException('Нет обработчика источника документа «' . ($extra['source'] ?? '') . '» (модуль-источник выключен?).');
        }
        $type = (string) ($meta['doc_type'] ?? '');
        if (!isset(PatientDocument::typeLabels()[$type])) {
            throw new DocumentException(Yii::t('medadmin', 'Выберите тип документа.'));
        }
        $date = (string) ($meta['doc_date'] ?? '');
        if (!DocumentFile::validDate($date)) {
            throw new DocumentException(Yii::t('medadmin', 'Дата документа: формат ГГГГ-ММ-ДД, не позже завтрашнего дня.'));
        }
        $comment = mb_substr(trim((string) ($meta['comment'] ?? '')), 0, 500);
        $now = time();
        $doc = new PatientDocument([
            'uid' => bin2hex(random_bytes(16)), 'patient_id' => (int) $patient->id, 'doc_type' => $type, 'doc_date' => $date,
            'comment' => $comment !== '' ? $comment : null, 'filename' => DocumentFile::cleanName($filename, 'pdf'), 'mime' => 'application/pdf', 'size' => 0,
            'sha256' => null, 'version' => 1, 'published' => 0, 'uploaded_at' => $now, 'created_by' => $userId, 'created_at' => $now, 'updated_at' => $now,
        ] + $extra);
        $tx = Yii::$app->db->beginTransaction();
        try {
            $doc->save(false);
            $this->addVersion($doc, $userId);
            $tx->commit();
        } catch (\Throwable $e) {
            $tx->rollBack();
            throw $e;
        }
        \common\models\PatientEvent::document((int) $doc->patient_id, (int) $doc->id, 'create', Tr::fmt('{what}: {file}', ['what' => Tr::src('документ добавлен из внешнего источника'), 'file' => $doc->filename]));

        return $doc;
    }

    /** Документ из внешнего источника изменился: новая версия; опубликованный — новая облачная копия (собирается обработчиком). */
    public function newExternalVersion(PatientDocument $doc, string $filename, int $userId): ?string
    {
        self::assertActive($doc);
        $doc->version = (int) $doc->version + 1;
        $doc->filename = DocumentFile::cleanName($filename, 'pdf');
        $doc->uploaded_at = time();
        $doc->updated_at = time();
        $doc->save(false);
        $this->addVersion($doc, $userId);
        \common\models\PatientEvent::document((int) $doc->patient_id, (int) $doc->id, 'replace', Tr::fmt('изменён в источнике (версия {version})', ['version' => $doc->version]));

        return $doc->published ? $this->cloud()->sync($doc, true) : null;
    }

    /**
     * Принятый документ от пациента (П-12): создаётся документ в документах пациента с пометкой «от пациента» и, по настройке document.publish_on_upload,
     * сразу показывается ему на портале. Файл — проверенная (и, при необходимости, приведённая к PDF) копия на сервере клиники либо, если её уже нет, объект из буфера.
     *
     * @throws DocumentException файл не подходит (тип, размер, дата)
     */
    public function createFromUpload(\common\models\PatientUpload $u, int $userId): PatientDocument
    {
        $patient = $u->patient_id > 0 ? Patient::findOne((int) $u->patient_id) : null;
        if ($patient === null) {
            throw new DocumentException(Yii::t('medadmin', 'Пациент отправки не найден в базе клиники.'));
        }
        $tmp = \common\components\upload\UploadIntake::localPath($u);
        $own = false;
        if ($tmp === null) {
            $tmp = tempnam(\common\components\storage\WorkDir::tmp(), 'upl');
            $own = true;
            try {
                StorageRegistry::forCode($u->storage_code)->getToFile((string) $u->storage_key, $tmp);
            } catch (\Throwable $e) {
                @unlink($tmp);
                throw new DocumentException(Yii::t('medadmin', 'Файл отправки не найден ни на сервере клиники, ни в буфере: {error}', ['error' => mb_strimwidth($e->getMessage(), 0, 200, '…')]));
            }
        }
        try {
            // тип из формы пациента (портал — встроенные коды); нет в списке типов — «Другое» или первый тип списка
            $types = PatientDocument::typeLabels();
            $type = isset($types[(string) $u->doc_type]) ? (string) $u->doc_type : (isset($types['other']) ? 'other' : (string) array_key_first($types));
            $date = DocumentFile::validDate((string) $u->doc_date) ? (string) $u->doc_date : date('Y-m-d');

            return $this->create($patient, ['doc_type' => $type, 'doc_date' => $date, 'comment' => $u->comment], $tmp, $u->fileName(), $userId, null, ['source' => 'patient', 'upload_id' => (int) $u->id]);
        } finally {
            if ($own) {
                @unlink($tmp);
            }
        }
    }

    /** Замена файла (А-8): новая версия, прежние остаются в истории. Облачная копия заменяется на новую. */
    public function replace(PatientDocument $doc, string $tmpPath, string $originalName, int $userId): void
    {
        [$path, $name, $temp] = $this->toPdf($tmpPath, $originalName);
        try {
            $this->replaceStored($doc, $path, $name, $userId);
        } finally {
            if ($temp) {
                @unlink($path);
            }
        }
    }

    private function replaceStored(PatientDocument $doc, string $tmpPath, string $originalName, int $userId): void
    {
        self::assertActive($doc);
        if (($h = DocumentSources::for($doc)) !== null && ($why = $h->replaceDenied($doc)) !== null) {
            throw new DocumentException($why);
        }
        if ($doc->source === 'patient') {
            throw new DocumentException(Yii::t('medadmin', 'Документ прислал сам пациент: заменить его файл нельзя. Скройте или удалите документ и загрузите свой.'));
        }
        $info = DocumentFile::inspect($tmpPath, $originalName, $this->maxBytes());
        $old = [(int) $doc->version, (string) $doc->filename];
        $doc->version = (int) $doc->version + 1;
        $doc->filename = $info['filename'];
        $doc->mime = $info['mime'];
        $doc->size = $info['size'];
        $doc->sha256 = $info['sha256'];
        $doc->uploaded_at = time();
        $doc->updated_at = time();
        DocumentFiles::store($doc, $tmpPath);
        try {
            $tx = Yii::$app->db->beginTransaction();
            $doc->save(false);
            $this->addVersion($doc, $userId);
            $tx->commit();
        } catch (\Throwable $e) {
            if (isset($tx) && $tx->getIsActive()) {
                $tx->rollBack();
            }
            @unlink(DocumentFiles::localPath($doc));
            throw $e;
        }
        \common\models\PatientEvent::document((int) $doc->patient_id, (int) $doc->id, 'replace', Tr::fmt('файл заменён (версия {version}): {file}', ['version' => $doc->version, 'file' => $doc->filename]));
        $this->cloud()->sync($doc, true); // прежняя облачная копия остаётся, пока не выгружена новая (пациент не остаётся с битой ссылкой)
    }

    /** Показать пациенту / скрыть (А-8). Скрытому документу облачная копия остаётся, но портал его не показывает. */
    public function setPublished(PatientDocument $doc, bool $published): void
    {
        self::assertActive($doc);
        if ((bool) $doc->published === $published) {
            return;
        }
        $doc->published = $published ? 1 : 0;
        $doc->updated_at = time();
        $doc->save(false);
        \common\models\PatientEvent::document((int) $doc->patient_id, (int) $doc->id, $published ? 'publish' : 'hide', $published ? Tr::src('показан пациенту') : Tr::src('скрыт от пациента'));
        $this->cloud()->sync($doc, $published);
        if (!$published && $doc->storage_key !== null && DocumentSources::for($doc) !== null) {
            // файл внешнего источника хранится только для пациента: скрыт — облачная копия не нужна (опубликуют — соберётся заново)
            DocumentCloud::dropCloud((string) $doc->storage_key, $doc->storage_code);
            $doc->storage_key = null;
            $doc->storage_code = null;
            $doc->cloud_version = null;
            $doc->cloud_uploaded_at = null;
            $doc->expires_at = null;
            $doc->save(false);
        }
    }

    /** Мягкое удаление (А-9): документ пропадает у пациента и из облака сразу; файлы на сервере клиники убираются через document.keep_deleted_days. */
    public function delete(PatientDocument $doc, int $userId): void
    {
        if ($doc->deleted_at !== null) {
            return;
        }
        $hadCloud = $doc->storage_key !== null;
        $doc->deleted_at = time();
        $doc->deleted_by = $userId;
        $doc->updated_at = time();
        $doc->save(false);
        PatientDocumentStudy::deleteAll(['document_id' => $doc->id]);
        \common\models\PatientEvent::document((int) $doc->patient_id, (int) $doc->id, 'delete', Tr::src('документ удалён'));
        try {
            if ($hadCloud) {
                PortalPublisher::documentDeleted($doc);
            }
        } catch (\Throwable $e) {
            Yii::warning('Очередь портала: ' . $e->getMessage(), 'portal');
        }
        if ($hadCloud) {
            DocumentCloud::dropCloud((string) $doc->storage_key, $doc->storage_code);
            $doc->storage_key = null;
            $doc->storage_code = null;
            $doc->save(false);
        }
        DocumentSources::for($doc)?->afterDelete($doc, $userId);
    }

    /** Прикрепить документ к исследованию (А-16). Study UID проверяет вызывающий: он должен принадлежать этому пациенту в PACS. */
    public function attach(PatientDocument $doc, string $studyUid, int $userId): bool
    {
        self::assertActive($doc);
        if (preg_match('/^[0-9]+(\.[0-9]+)*$/', $studyUid) !== 1 || strlen($studyUid) > 64) {
            throw new DocumentException(Yii::t('medadmin', 'Некорректный UID исследования.'));
        }
        if (PatientDocumentStudy::findOne(['document_id' => $doc->id, 'study_iuid' => $studyUid]) !== null) {
            return false;
        }
        if (PatientDocumentStudy::find()->where(['document_id' => $doc->id])->count() >= PortalCommand::DOC_MAX_STUDIES) {
            throw new DocumentException(Yii::t('medadmin', 'К одному документу можно прикрепить не более {max} исследований.', ['max' => PortalCommand::DOC_MAX_STUDIES]));
        }
        (new PatientDocumentStudy(['document_id' => $doc->id, 'study_iuid' => $studyUid, 'attached_by' => $userId, 'attached_at' => time()]))->save(false);
        \common\models\PatientEvent::document((int) $doc->patient_id, (int) $doc->id, 'attach', Tr::fmt('прикреплён к исследованию {uid}', ['uid' => $studyUid]));
        \common\models\PatientEvent::study((int) $doc->patient_id, $studyUid, 'doc_attach', Tr::fmt('прикреплён документ: {file}', ['file' => $doc->filename]));
        $this->cloud()->sync($doc, false);

        return true;
    }

    /** Открепить (А-16): документ не удаляется, остаётся в списке документов пациента. */
    public function detach(PatientDocument $doc, string $studyUid): bool
    {
        $n = PatientDocumentStudy::deleteAll(['document_id' => $doc->id, 'study_iuid' => $studyUid]);
        if ($n === 0) {
            return false;
        }
        \common\models\PatientEvent::document((int) $doc->patient_id, (int) $doc->id, 'detach', Tr::fmt('откреплён от исследования {uid}', ['uid' => $studyUid]));
        \common\models\PatientEvent::study((int) $doc->patient_id, $studyUid, 'doc_detach', Tr::fmt('откреплён документ: {file}', ['file' => $doc->filename]));
        $this->cloud()->sync($doc, false);

        return true;
    }

    /** Убирает файлы удалённых документов, которым вышел срок хранения на сервере клиники. @return int сколько документов обработано */
    public function purgeDeleted(?int $now = null): int
    {
        $now ??= time();
        $keep = max(0, (int) Yii::$app->settings->get('document.keep_deleted_days')) * 86400;
        $n = 0;
        foreach (PatientDocument::find()->where(['and', ['not', ['deleted_at' => null]], ['files_purged_at' => null], ['<=', 'deleted_at', $now - $keep]])->each(100) as $doc) {
            foreach (PatientDocumentVersion::find()->where(['document_id' => $doc->id])->all() as $v) {
                @unlink(DocumentFiles::localPath($v, $doc));
            }
            if ($doc->storage_key !== null) {
                DocumentCloud::dropCloud((string) $doc->storage_key, $doc->storage_code);
                $doc->storage_key = null;
            }
            $doc->files_purged_at = $now;
            $doc->save(false);
            \common\models\PatientEvent::document((int) $doc->patient_id, (int) $doc->id, 'purge', Tr::src('файлы удалённого документа убраны с сервера (система)'));
            $n++;
        }

        return $n;
    }

    private function maxBytes(): int
    {
        return max(1, (int) Yii::$app->settings->get('document.max_size_mb')) * 1048576;
    }

    /** Запрещает действия над удалённым документом. @throws DocumentException */
    public static function assertActive(PatientDocument $doc): void
    {
        if ($doc->deleted_at !== null) {
            throw new DocumentException(Yii::t('medadmin', 'Документ удалён.'));
        }
    }

    private function addVersion(PatientDocument $doc, int $userId): void
    {
        (new PatientDocumentVersion([
            'document_id' => $doc->id, 'version' => $doc->version, 'filename' => $doc->filename, 'mime' => $doc->mime, 'size' => $doc->size,
            'sha256' => $doc->sha256, 'uploaded_by' => $userId, 'uploaded_at' => $doc->uploaded_at,
        ]))->save(false);
    }
}
