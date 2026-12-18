<?php

declare(strict_types=1);

namespace common\components\document;

use Medportal\PortalLink\Sync\PortalCommand;
use Medportal\PortalLink\Models\PortalOutbox;
use Medportal\Documents\DocumentPublisherInterface;
use Medportal\Documents\Finder;
use Medportal\Documents\Models\Document;
use Medportal\Documents\View;

/**
 * Документы на портале в клинике (параметр `documents.publisher`, spec/AUDIT-FIXES.md раздел 5): команды протокола document.upsert /
 * document.delete в очередь портала. Что и когда публиковать решает пакет documents (Publication).
 */
final class ClinicDocumentPublisher implements DocumentPublisherInterface
{
    public function upsert(Document $doc, bool $visible): bool
    {
        return PortalOutbox::enqueue(PortalCommand::DOCUMENT_UPSERT, self::payload($doc, $visible), 'doc:' . $doc->uid) !== null;
    }

    public function delete(Document $doc): bool
    {
        return PortalOutbox::enqueue(PortalCommand::DOCUMENT_DELETE, ['document_uid' => (string) $doc->uid], 'docdel:' . $doc->uid) !== null;
    }

    /** @return array<string,mixed> полезная нагрузка document.upsert (portal-link PortalCommand) */
    public static function payload(Document $doc, bool $visible): array
    {
        $v = $doc->current;

        return [
            'document_uid' => (string) $doc->uid,
            'patient_id' => (int) $doc->patient_id,
            'doc_type' => (string) $doc->type,
            'doc_type_labels' => View::typeTexts((string) $doc->type), // подписи типа из списка на всех языках (встроенные портал переводит сам)
            'doc_date' => substr((string) $doc->doc_date, 0, 10),
            'comment' => $doc->comment !== null && trim((string) $doc->comment) !== '' ? mb_substr((string) $doc->comment, 0, 500) : null,
            'filename' => (string) ($v?->filename ?? 'document.pdf'),
            'mime' => (string) ($v?->mime ?? 'application/pdf'),
            'size' => (int) ($v?->size ?? 0),
            'storage_key' => (string) $doc->storage_key,
            'published' => $visible,
            'from_patient' => $doc->source === Document::PATIENT, // портал подпишет «надіслано вами»
            'expires_at' => $doc->expires_at !== null ? (int) $doc->expires_at : null,
            'study_uids' => array_slice(Finder::studyUids($doc), 0, PortalCommand::DOC_MAX_STUDIES),
            'storage' => $doc->storage_code !== null && $doc->storage_code !== '' ? (string) $doc->storage_code : null,
        ];
    }
}
