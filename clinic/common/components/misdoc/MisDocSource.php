<?php

declare(strict_types=1);

namespace common\components\misdoc;

/**
 * Источник документов МИС (spec/MIS-DOCS.md, модуль «Документы из МИС»): реализация под каждую МИС, выбирается по типу МИС подразделения
 * (MisDocSources). Только чтение МИС. Оформление и колонтитулы всегда берутся из МИС (кеш — MisDocCache), у нас не хранятся.
 *
 * Документ (массив meta): doc_id, title, template_id, version_id, kind, status (код статуса утверждения или ''), forbidden (bool),
 * date (Y-m-d H:i или null), created, changed (дата изменения в МИС), patient (ключ пациента в МИС), author, sent_at, sent (отправлен на почту кому угодно).
 */
interface MisDocSource
{
    /** @return list<array> документы пациента (ключ пациента в МИС), новые сверху; + sent (bool), emails (string[]) */
    public function documents(string $misPatient, int $limit): array;

    /** Документ с HTML (meta + html); null — нет в МИС (удалён). $misPatient — проверка принадлежности. */
    public function document(int $docId, ?string $misPatient = null): ?array;

    /**
     * @param int[] $docIds
     * @param bool $full false — без пациента и признака «отправлен» из других таблиц (patient = null, sent — только по дате отправки): легче для МИС
     * @return array<int,array> doc_id => meta (без HTML); удалённых в ответе нет
     */
    public function meta(array $docIds, bool $full = true): array;

    /** @param int[] $docIds @return int[] документы, по которым есть отправки пациенту (Communication) */
    public function sentDocs(array $docIds): array;

    /** @return list<array{id:int,doc_id:int,action:string,patient:?string}> изменения документов после водяного знака, по порядку */
    public function changes(int $afterId, int $limit): array;

    /** Последний ИД журнала изменений (водяной знак первого запуска: брать только новое). */
    public function lastChangeId(): int;

    /** Действие журнала — документ удалён. */
    public function isDeleteAction(string $action): bool;

    /** Действие журнала — документ отправлен на почту. */
    public function isSentAction(string $action): bool;

    /**
     * История документа в МИС (для карточки), по порядку.
     *
     * @return list<array{at: string, user: string, action: string}>
     */
    public function history(int $docId): array;

    /** @return array<int,array{name:string,kind:string,folder:string,version_id:int,can_create:bool}> шаблоны документов */
    public function templates(): array;

    /** @return array<string,string> виды (группы) шаблонов: код => название */
    public function kinds(): array;

    /** @return array<string,string> папки шаблонов: код => название */
    public function folders(): array;

    /** @return array<string,string> статусы утверждения: код => название ('' — без статуса) */
    public function statuses(): array;

    /** Настройки печати и почты версии шаблона. */
    public function layout(int $versionId): DocLayout;

    /** @return array{header: array<int,string>, footer: array<int,string>} колонтитулы МИС: ИД => название */
    public function parts(): array;

    /** HTML колонтитула (картинки внутри, data:); null — нет в МИС. $kind — header|footer. */
    public function part(string $kind, int $id): ?string;

    /** Картинка узла шаблона (в HTML документа — `DefaultImages\\Template<N>\\DefaultDTNodeImage<ИД узла>.jpg`) как data:; null — нет. */
    public function nodeImage(int $nodeId): ?string;

    /** Последний документ по шаблону (для просмотра в настройках шаблона); null — нет. @return array{doc_id:int,patient:?string}|null */
    public function lastOfTemplate(int $templateId): ?array;
}
