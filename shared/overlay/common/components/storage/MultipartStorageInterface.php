<?php

namespace common\components\storage;

/**
 * Загрузка по частям (докачка при обрыве): необязательная возможность хранилища. Браузер пациента кладёт части прямо в хранилище по
 * подписанным ссылкам, а портал только ведёт учёт: какие части уже есть, и в конце собирает объект. Реализует S3Storage; локальное
 * хранилище (разработка) этого не умеет — там загрузка идёт одной формой, без докачки.
 */
interface MultipartStorageInterface
{
    /** Начать загрузку по частям; вернуть её идентификатор (UploadId). */
    public function multipartCreate(string $key, string $contentType): string;

    /** Подписанная ссылка для PUT одной части (номера с 1). Размер части ссылкой не ограничивается — его проверяет портал по списку частей. */
    public function multipartPresignPart(string $key, string $uploadId, int $partNumber, int $ttlSeconds): string;

    /**
     * Какие части уже лежат в хранилище.
     *
     * @return array<int,array{size:int,etag:string}> номер части => размер и ETag
     */
    public function multipartParts(string $key, string $uploadId): array;

    /** Собрать объект из частей 1..N; @param array<int,string> $etags номер части => ETag */
    public function multipartComplete(string $key, string $uploadId, array $etags): void;

    /** Отменить загрузку и освободить уже загруженные части (иначе за них продолжают брать плату). */
    public function multipartAbort(string $key, string $uploadId): void;
}
