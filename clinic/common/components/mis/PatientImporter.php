<?php

declare(strict_types=1);

namespace common\components\mis;

/**
 * Превращает карточки МИС в персоны портала (А-19, А-20, А-21).
 *
 * Правила:
 *  - Персона одна на человека. Её ИД (moid) — ИД первичной записи: той, где указан только свой ИД (связи нет).
 *    Запись со связью (есть и ИД, и branch_moid — ИД в другой клинике) в своей клинике не первичная. Не важно, главная это
 *    клиника или филиал; связь может быть записана только с одной стороны, порядок прихода карточек не важен.
 *  - Карточка МИС (patient_mis_card) ищется по (подразделение, внутренний ключ МИС) и обновляется на месте.
 *  - Появилась связь у карточки, которая жила отдельной персоной: персона получает ИД, на который ссылается запись,
 *    либо сливается с уже существующей персоной (карточки переезжают, исходная помечается слитой).
 *  - Все данные из МИС (ФИО, дата рождения, пол, адрес, e-mail, врач, администратор, создатель, признаки умершего/тестового)
 *    хранятся в карточке: в каждом подразделении свои. Персона (patient) — только объект-связка с первичным ИД (moid).
 *  - Первичность определяется по карточкам и пересчитывается после каждой записи (refreshPerson): первичная — карточка без
 *    branch_moid; если оператор в МИС переставил связь, персона «переезжает» на новый первичный ИД.
 *  - Ответственный администратор хранится в карточке (admin_staff_id — его идентификатор в МИС этого подразделения);
 *    учётная запись определяется на лету через staff_branch_id, у пациента с карточками в нескольких подразделениях их несколько.
 *  - Умерший/тестовый — если так помечена любая карточка персоны.
 *  - Ошибка в одной записи не останавливает импорт: она попадает в отчёт, остальные обрабатываются.
 */
final class PatientImporter
{
    /** @var PatientRepositoryInterface */
    private $repo;
    /** @var int[] подразделения, являющиеся главной клиникой */
    private $mainBranchIds;
    /** @var bool не трогать карточку, если дата изменения в МИС та же (окно перекрытия перечитывает записи повторно) */
    private $skipUnchanged;

    public function __construct(PatientRepositoryInterface $repo, array $mainBranchIds, bool $skipUnchanged = true)
    {
        $this->skipUnchanged = $skipUnchanged;
        $this->repo = $repo;
        $this->mainBranchIds = array_map('intval', $mainBranchIds);
    }

    /**
     * @param PatientRecord[] $records
     * @return array{created:int,updated:int,merged:int,skipped:int,errors:array<int,string>,processed:int}
     */
    public function import(array $records): array
    {
        $stats = ['created' => 0, 'updated' => 0, 'merged' => 0, 'skipped' => 0, 'errors' => [], 'processed' => 0];
        foreach ($records as $record) {
            try {
                $this->repo->transaction(function () use ($record, &$stats) {
                    $this->importOne($record, $stats);
                });
                $stats['processed']++;
            } catch (\Throwable $e) {
                $stats['errors'][] = "{$record->branchId}/{$record->misPtId} ({$record->misMoid}): " . $e->getMessage();
            }
        }

        return $stats;
    }

    private function importOne(PatientRecord $r, array &$stats): void
    {
        $mergedBefore = (int) ($stats['merged'] ?? 0); // объединение персон в этой записи — контакт администратора мог смениться
        $isMain = in_array($r->branchId, $this->mainBranchIds, true);
        $cardMoid = trim($r->misMoid);
        if ($cardMoid === '') {
            throw new \RuntimeException('пустой ИД пациента в МИС');
        }
        $linked = $r->branchMoid === null || trim($r->branchMoid) === '' ? null : trim($r->branchMoid);
        // Первичная запись — та, у которой указан только её ИД (связи нет). Запись со связью в своей клинике не первичная:
        // ИД персоны — ИД, на который она ссылается. Это не зависит от того, главная это клиника или филиал.
        // Взаимная связь (обе записи ссылаются друг на друга) — исключение: тогда ИД персоны — ИД главной клиники.
        $personMoid = $linked ?? $cardMoid;
        if ($linked !== null) {
            $other = $this->repo->findCardByMisMoid($linked);
            if ($other !== null && trim((string) ($other['branch_moid'] ?? '')) === $cardMoid) {
                $personMoid = $isMain ? $cardMoid : $linked;
            }
        }

        $card = $this->repo->findCard($r->branchId, $r->misPtId);
        if ($this->skipUnchanged && $card !== null && (string) $card['dlc'] === $r->dlc && ($card['synced_at'] ?? null) !== null) { // synced_at пуст — карточка после переноса структуры, ещё не перечитана из МИС
            $stats['skipped']++;

            return;
        }
        $cardPatient = $card === null ? null : $this->repo->findPatient((int) $card['patient_id']);
        $target = $this->repo->findPatientByMoid($personMoid);
        // связь может быть записана только на другой стороне: тогда её персона — та, чья карточка ссылается на мой ИД
        $ref = $this->repo->findPatientByBranchMoid($cardMoid);

        $authoritative = $linked !== null || $ref !== null;
        if (!$authoritative) {
            $patient = $cardPatient ?? $target;
        } else {
            $patient = $target ?? $ref ?? $cardPatient;
            foreach ([$cardPatient, $ref] as $extra) {
                if ($patient !== null && $extra !== null && (int) $extra['id'] !== (int) $patient['id']) {
                    $this->repo->mergePatients((int) $extra['id'], (int) $patient['id']);
                    $stats['merged']++;
                }
            }
            if ($patient !== null) {
                $patient = $this->repo->findPatient((int) $patient['id']);
            }
        }

        $now = time();
        if ($patient === null) {
            $patientId = $this->repo->createPatient(['moid' => $personMoid, 'created_at' => $now, 'updated_at' => $now]);
            $stats['created']++;
        } else {
            $patientId = (int) $patient['id'];
            $stats['updated']++;
        }

        $this->repo->saveCard($patientId, [
            'branch_id' => $r->branchId,
            'mis_pt_id' => $r->misPtId,
            'moid' => $cardMoid,
            'branch_moid' => $linked,
            'fullname' => $r->fullname !== '' ? $r->fullname : null,
            'dob' => $r->dob,
            'sex' => $r->sex,
            'country' => $r->country,
            'city' => $r->city,
            'county' => $r->county,
            'email' => $r->email,
            'provider_ref' => $r->providerRef,
            'alive' => $r->alive ? 1 : 0,
            'is_test' => $r->isTest ? 1 : 0,
            'profit' => $r->profit === null ? null : ($r->profit ? 1 : 0),
            'operator_id' => $r->operatorId,
            'admin_staff_id' => $r->adminMisId,
            'created_mis_at' => $r->createdAt,
            'dlc' => $r->dlc,
            'synced_at' => $now,
            'updated_at' => $now,
        ]);

        $this->refreshPerson($patientId, $stats);
        if ($card === null || (string) ($card['email'] ?? '') !== (string) $r->email) {
            $this->emailChanged($patientId);
        }
        // ответственный администратор карточки сменился (или персоны объединились) — контакт в кабинете пациента на портале
        if ((string) ($card['admin_staff_id'] ?? '') !== (string) ($r->adminMisId ?? '') || (int) ($stats['merged'] ?? 0) > $mergedBefore) {
            $this->adminChanged($patientId);
        }
    }

    /** Контакт администратора в кабинете пациента на портале (AdminContactSync: только если кабинет есть и контакт действительно другой). */
    private function adminChanged(int $patientId): void
    {
        if (!class_exists(\common\components\sync\AdminContactSync::class)) {
            return;
        }
        try {
            $p = \common\models\Patient::findOne($patientId);
            \common\components\sync\AdminContactSync::patients([(int) ($p?->merged_into_id ?: $patientId)]);
        } catch (\Throwable $e) {
            \Yii::warning('Контакт администратора пациента ' . $patientId . ' → портал: ' . $e->getMessage(), 'mis');
        }
    }

    /** Адрес почты в карточке МИС изменился — адреса для писем в кабинете пациента следуют за МИС (модуль «Кабинет пациента»). */
    private function emailChanged(int $patientId): void
    {
        if (!class_exists(\common\components\cabinet\CabinetActions::class) || !\common\modules\ModuleRegistry::isEnabled('cabinet')) {
            return;
        }
        try {
            $p = \common\models\Patient::findOne($patientId);
            $merged = $p?->merged_into_id ?? null;
            \common\components\cabinet\CabinetEmails::syncMisEmails($merged ? (int) $merged : $patientId);
        } catch (\Throwable $e) {
            \Yii::warning('Адреса из МИС для кабинета пациента ' . $patientId . ': ' . $e->getMessage(), 'mis');
        }
    }

    /**
     * Пересчёт первичного ИД персоны по её карточкам.
     *
     * Первичная — карточка без branch_moid. Если таких несколько (связь потеряна с одной стороны, вторая ещё не перечитана)
     * или нет вовсе (взаимная ссылка), выбирает по порядку: на неё ссылаются другие карточки; она уже первичная у персоны;
     * она в главной клинике; меньший номер подразделения. Единственная карточка со ссылкой на неизвестный пока ИД даёт персоне
     * этот ИД (карточка первичной придёт позже и присоединится по нему).
     */
    private function refreshPerson(int $patientId, array &$stats): void
    {
        $patient = $this->repo->findPatient($patientId);
        $cards = $this->repo->cardsOf($patientId);
        if ($patient === null || $cards === []) {
            return;
        }
        $pointed = [];
        foreach ($cards as $c) {
            $b = trim((string) ($c['branch_moid'] ?? ''));
            if ($b !== '') {
                $pointed[$b] = true;
            }
        }
        $rank = function (array $c) use ($pointed, $patient): array {
            return [
                trim((string) ($c['branch_moid'] ?? '')) === '' ? 0 : 1,
                isset($pointed[(string) $c['moid']]) ? 0 : 1,
                (string) $c['moid'] === (string) $patient['moid'] ? 0 : 1,
                in_array((int) $c['branch_id'], $this->mainBranchIds, true) ? 0 : 1,
                (int) $c['branch_id'],
            ];
        };
        usort($cards, static function (array $a, array $b) use ($rank) {
            return $rank($a) <=> $rank($b);
        });
        $primary = $cards[0];
        $own = (string) $primary['moid'];
        $target = trim((string) ($primary['branch_moid'] ?? ''));
        $known = false;
        foreach ($cards as $c) {
            $known = $known || (string) $c['moid'] === $target;
        }
        $moid = ($target === '' || $known) ? $own : $target;

        $fields = [];
        if ($moid !== (string) $patient['moid']) {
            $other = $this->repo->findPatientByMoid($moid);
            if ($other !== null && (int) $other['id'] !== $patientId) {
                $this->repo->mergePatients((int) $other['id'], $patientId); // тот же ИД уже занят другой персоной — это один человек
                $stats['merged']++;
                $cards = $this->repo->cardsOf($patientId); // к персоне перешли карточки слитой
            }
            $fields = ['moid' => $moid, 'updated_at' => time()];
        }
        // служебные поля списка (ФИО для сортировки, «умерший», «тестовый»); пока миграция не применена, столбцов в записи нет
        if (array_key_exists('sort_name', $patient)) {
            foreach (self::listFields($cards, $moid, $this->mainBranchIds) as $k => $v) {
                if ((string) ($patient[$k] ?? '') !== (string) ($v ?? '')) {
                    $fields[$k] = $v;
                }
            }
        }
        $this->repo->updatePatient($patientId, $fields);
    }

    /**
     * Служебные поля персоны для списка по её карточкам: sort_name — ФИО первой непустой карточки в порядке «лица» (карточка с ИД персоны,
     * затем главная клиника, затем меньший номер подразделения; так же, как Patient::displayCards), any_deceased / any_test — отметка в любой карточке.
     *
     * @param array[] $cards строки patient_mis_card
     * @param int[] $mainBranchIds
     * @return array{sort_name:?string,any_deceased:int,any_test:int}
     */
    public static function listFields(array $cards, string $moid, array $mainBranchIds): array
    {
        usort($cards, static function (array $a, array $b) use ($moid, $mainBranchIds): int {
            $key = static fn (array $c): array => [
                (string) $c['moid'] === $moid ? 0 : 1,
                in_array((int) $c['branch_id'], $mainBranchIds, true) ? 0 : 1,
                (int) $c['branch_id'],
            ];

            return $key($a) <=> $key($b);
        });
        $name = null;
        $deceased = $test = 0;
        foreach ($cards as $c) {
            $n = trim((string) ($c['fullname'] ?? ''));
            if ($name === null && $n !== '') {
                $name = mb_substr($n, 0, 255);
            }
            if (isset($c['alive']) && (int) $c['alive'] === 0) {
                $deceased = 1;
            }
            if ((int) ($c['is_test'] ?? 0) === 1) {
                $test = 1;
            }
        }

        return ['sort_name' => $name, 'any_deceased' => $deceased, 'any_test' => $test];
    }
}
