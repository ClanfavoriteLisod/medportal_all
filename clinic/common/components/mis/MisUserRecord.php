<?php

declare(strict_types=1);

namespace common\components\mis;

/** Пользователь МИС в едином виде (справочник сотрудников подразделения). */
final class MisUserRecord
{
    /** @var string ключ, под которым пользователь встречается в карточках пациентов */
    public $misId;
    /** @var string|null доменный логин */
    public $login;
    /** @var string полное имя */
    public $fullName;
    /** @var string|null короткое имя (Doctor Eleks — UserShortName) */
    public $shortName;
    /** @var string|null moid (Doctor Eleks) / stkh_id (ARIA) */
    public $ref;

    public function __construct(string $misId, ?string $login, string $fullName, ?string $ref = null, ?string $shortName = null)
    {
        $this->shortName = $shortName;
        $this->misId = $misId;
        $this->login = $login;
        $this->fullName = $fullName;
        $this->ref = $ref;
    }
}
