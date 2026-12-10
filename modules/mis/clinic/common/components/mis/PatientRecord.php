<?php

declare(strict_types=1);

namespace common\components\mis;

/**
 * Карточка пациента из МИС в едином виде (А-19). Источники (Doctor Eleks, ARIA) приводят свои поля к этому формату,
 * дальше работает только PatientImporter — он про конкретные МИС ничего не знает.
 */
final class PatientRecord
{
    /** @var int подразделение (branch.id) */
    public $branchId;
    /** @var string внутренний ключ карточки в МИС (PatientID / pt_id): по нему ищется карточка при обновлении */
    public $misPtId;
    /** @var string ИД пациента в ЭТОЙ МИС (у главной клиники — 5–6 цифр, у филиала — с приставкой) */
    public $misMoid;
    /** @var string|null ИД той же персоны в другой клинике (связанная карточка); null — связи нет */
    public $branchMoid;
    /** @var string */
    public $fullname = '';
    /** @var string|null Y-m-d */
    public $dob;
    /** @var string|null M | F (первая буква кода пола МИС, в верхнем регистре) */
    public $sex;
    public $country;
    public $city;
    public $county;
    public $email;
    /** @var bool */
    public $alive = true;
    /** @var bool тестовый пациент (категории 101/102 в Doctor Eleks, test_pt_ind в ARIA) */
    public $isTest = false;
    /** @var bool|null были ли платежи (только Doctor Eleks) */
    public $profit;
    /** @var string|null логин/идентификатор ответственного администратора в МИС этого подразделения */
    public $adminMisId;
    /** @var string|null ответственный врач как есть */
    public $providerRef;
    /** @var string|null кто создал карточку в МИС */
    public $operatorId;
    /** @var int|null время создания в МИС, unix */
    public $createdAt;
    /** @var string дата последнего изменения в МИС, Y-m-d H:i:s[.fff] — по ней идёт водяной знак */
    public $dlc = '';

    public function __construct(array $values = [])
    {
        foreach ($values as $k => $v) {
            if (!property_exists($this, $k)) {
                throw new \InvalidArgumentException("PatientRecord: нет поля $k");
            }
            $this->$k = $v;
        }
    }
}
