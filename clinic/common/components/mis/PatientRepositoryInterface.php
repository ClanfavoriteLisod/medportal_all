<?php

declare(strict_types=1);

namespace common\components\mis;

/**
 * Хранилище, с которым работает PatientImporter. В приложении — DbPatientRepository (таблицы patient, patient_mis_card),
 * в тестах — реализация в памяти. Массивы — строки таблиц с теми же именами столбцов.
 */
interface PatientRepositoryInterface
{
    public function findCard(int $branchId, string $misPtId): ?array;

    /** Персона по ИД (moid); слитые (merged_into_id) не возвращаются — вместо них конечная персона. */
    public function findPatientByMoid(string $moid): ?array;

    /** Персона, у которой есть карточка со связью (branch_moid) на этот ИД — «чья связанная карточка эта». */
    public function findPatientByBranchMoid(string $moid): ?array;

    /** Любая карточка МИС с таким собственным ИД (moid) — для проверки взаимной связи. */
    public function findCardByMisMoid(string $cardMoid): ?array;

    public function findPatient(int $id): ?array;

    /** @return int id новой персоны */
    public function createPatient(array $fields): int;

    public function updatePatient(int $id, array $fields): void;

    /** Создать или обновить карточку МИС по (branch_id, mis_pt_id). */
    public function saveCard(int $patientId, array $fields): void;

    /** @return array[] карточки персоны */
    public function cardsOf(int $patientId): array;

    /**
     * Связи карточек персоны в старой МИС: «подразделение-владелец:MOID» => branch_moid (spec/MIS-ARCHIVE.md).
     *
     * @return array<string,string>
     */
    public function archiveLinksOf(int $patientId): array;

    /** Выполнить $fn в транзакции; исключение откатывает изменения. */
    public function transaction(callable $fn);
}
