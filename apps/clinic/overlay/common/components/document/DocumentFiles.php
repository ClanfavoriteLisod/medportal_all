<?php

declare(strict_types=1);

namespace common\components\document;

use common\components\sync\PortalCommand;
use common\models\PatientDocument;
use common\models\PatientDocumentVersion;
use Yii;

/**
 * Оригиналы документов на диске сервера клиники (runtime/storage_disk/documents): каталог, путь к файлу версии и запись загруженного файла.
 * Файл версии называется `<uid>-<версия>.<расширение>`; файлы, загруженные до переноса каталога, ищутся и в прежнем месте.
 */
class DocumentFiles
{
    /** Каталог оригиналов: общий runtime проекта (его видят и веб-часть, и консоль: document/purge). */
    public static function dir(): string
    {
        return \common\components\storage\DataRoot::sub('documents');
    }

    /** Каталог прежней версии (runtime приложения frontend): файлы, загруженные до переноса, остаются доступными. */
    private static function legacyDir(): string
    {
        return rtrim((string) Yii::getAlias('@frontend/runtime/documents'), '/');
    }

    /** Путь оригинала версии (`PatientDocument` — текущая, `PatientDocumentVersion` — прежняя; для версии нужен `$doc`): `runtime/storage_disk/documents/<uid>-v<N>.<ext>`, а если файла нет — прежний каталог. */
    public static function localPath(PatientDocument|PatientDocumentVersion $v, ?PatientDocument $doc = null): string
    {
        $uid = $v instanceof PatientDocument ? $v->uid : (string) $doc?->uid;

        $name = DocumentFile::localName($uid, (int) $v->version, PortalCommand::DOC_MIME[$v->mime] ?? 'bin');
        $path = self::dir() . '/' . $name;

        return !is_file($path) && is_file(self::legacyDir() . '/' . $name) ? self::legacyDir() . '/' . $name : $path;
    }

    /**
     * Содержимое текущей версии из облачного хранилища (когда локального оригинала нет: он удалён настройкой document.delete_local_after_upload).
     *
     * @return string|null null — облачной копии нет или она недоступна
     */
    public static function cloudContent(PatientDocument $doc): ?string
    {
        if ($doc->storage_key === null || $doc->storage_key === '' || (int) $doc->cloud_version !== (int) $doc->version) {
            return null;
        }
        $tmp = tempnam(sys_get_temp_dir(), 'doc');
        try {
            \common\components\storage\StorageRegistry::forCode($doc->storage_code)->getToFile((string) $doc->storage_key, $tmp);
            $data = file_get_contents($tmp);

            return $data === false ? null : $data;
        } catch (\Throwable $e) {
            Yii::warning('Документ ' . $doc->uid . ': не удалось взять файл из хранилища: ' . $e->getMessage(), 'document');

            return null;
        } finally {
            @unlink($tmp);
        }
    }

    /** Копирует загруженный файл в каталог оригиналов под именем текущей версии документа (каталог создаётся, права 0640). @throws DocumentException */
    public static function store(PatientDocument $doc, string $tmpPath): void
    {
        if (!\common\components\storage\DataRoot::ready()) {
            throw new DocumentException(Yii::t('medadmin', 'Диск данных сейчас недоступен. Загрузка документов временно приостановлена, повторите позже.'));
        }
        $dir = self::dir();
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new DocumentException(Yii::t('medadmin', 'Не удалось создать каталог документов: {dir}', ['dir' => $dir]));
        }
        $dest = self::localPath($doc);
        if (!@copy($tmpPath, $dest)) {
            throw new DocumentException(Yii::t('medadmin', 'Не удалось сохранить файл на сервере клиники.'));
        }
        @chmod($dest, 0640);
    }
}
