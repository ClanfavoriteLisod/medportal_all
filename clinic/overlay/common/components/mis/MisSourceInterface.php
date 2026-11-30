<?php

declare(strict_types=1);

namespace common\components\mis;

/**
 * Источник карточек пациентов одного подразделения (А-19). Читает МИС только на чтение и отдаёт страницы изменений.
 */
interface MisSourceInterface
{
    /** @return int подразделение (branch.id) */
    public function branchId(): int;

    /**
     * Следующая страница изменённых карточек, упорядоченная по (dlc, misPtId).
     *
     * @param array|null $cursor ['dlc' => string, 'id' => string] — после какой записи продолжить; null — с самого начала
     * @return MisPage rawCount == 0 — данные кончились; rawCount < $limit — это последняя страница
     */
    public function fetch(?array $cursor, int $limit): MisPage;

    /** Сколько карточек пациентов в МИС подразделения (один лёгкий запрос COUNT; только чтение). */
    public function countCards(): int;

    /**
     * Все пользователи МИС подразделения (справочник сотрудников; список небольшой, читается целиком).
     *
     * @return MisUserRecord[]
     */
    public function fetchUsers(): array;
}
