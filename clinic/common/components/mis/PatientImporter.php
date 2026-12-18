<?php

declare(strict_types=1);

namespace common\components\mis;

use Medportal\Mis\PatientRecord;

/**
 * Превращает карточки МИС в персоны портала.
 *
 * При конфликте нескольких patient.id импортёр не объединяет их самостоятельно:
 * он проверяет идентичность, создаёт операцию PatientMergeWorkflow и сохраняет
 * снимок входящей карточки в patient_import_issue. После COMPLETED карточка
 * повторно обрабатывается воркером. Неоднозначные случаи остаются на ручной проверке.
 *
 * Данные МИС (ФИО, дата рождения, пол, адрес, e-mail, врач, администратор и признаки)
 * хранятся в patient_mis_card; patient — только стабильная внутренняя персона.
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
     * Карточка главной клиники с числовым MOID меньше настройки mis.import_min_moid (служебные, тестовые: 111, 7000) — не импортируется
     * и удаляется командой mis/low-moid. Филиалы (MOID с приставкой) не затрагиваются.
     */
    public function excluded(PatientRecord $r): bool
    {
        return in_array((int) $r->branchId, $this->mainBranchIds, true) && self::lowMoid((string) $r->misMoid);
    }

    /** Числовой MOID меньше порога mis.import_min_moid (0 — порога нет). */
    public static function lowMoid(string $moid): bool
    {
        $min = class_exists('Yii', false) && \Yii::$app !== null && \Yii::$app->has('settings') ? (int) \Yii::$app->settings->get('mis.import_min_moid') : 0;
        $moid = trim($moid);

        return $min > 0 && $moid !== '' && ctype_digit($moid) && (int) $moid < $min;
    }

    /**
     * @param array{link?:int,separate?:int[]} $decision решение сотрудника по проблемной карточке (spec/PATIENT-MERGE.md, 13.1):
     *        link — привязать карточку к персоне; separate — создать отдельную персону и отметить «разные люди» с перечисленными
     */
    public function import(array $records, bool $replayIssue = false, array $decision = []): array
    {
        $stats = ['created' => 0, 'updated' => 0, 'merged' => 0, 'issues' => 0, 'skipped' => 0, 'errors' => [], 'processed' => 0];
        foreach ($records as $record) {
            if ($this->excluded($record)) { // служебная карточка главной клиники (MOID меньше порога) — не импортируется
                $stats['skipped']++;
                $stats['processed']++;
                continue;
            }
            try {
                $this->repo->transaction(function () use ($record, &$stats, $replayIssue, $decision) {
                    $this->importOne($record, $stats, $replayIssue, $decision);
                });
                $stats['processed']++;
            } catch (PatientImportConflictException $e) {
                try {
                    (new PatientImportIssueStore())->record(
                        $record,
                        $e->issueType,
                        PatientImportIssueStore::STATUS_MANUAL_REVIEW,
                        $e->patientId,
                        $e->conflictingPatientId,
                        null,
                        $e->getMessage()
                    );
                    $stats['issues']++;
                    $stats['processed']++;
                } catch (\Throwable $storeError) {
                    $stats['errors'][] = "{$record->branchId}/{$record->misPtId} ({$record->misMoid}): "
                        . $e->getMessage() . '; не удалось сохранить проблему: ' . $storeError->getMessage();
                }
            } catch (\Throwable $e) {
                $stats['errors'][] = "{$record->branchId}/{$record->misPtId} ({$record->misMoid}): " . $e->getMessage();
            }
        }

        return $stats;
    }

    private function importOne(PatientRecord $r, array &$stats, bool $replayIssue = false, array $decision = []): void
    {
        $isMain = in_array($r->branchId, $this->mainBranchIds, true);
        $cardMoid = trim($r->misMoid);
        if ($cardMoid === '') {
            (new PatientImportIssueStore())->record(
                $r,
                PatientImportIssueStore::TYPE_INVALID_PATIENT_DATA,
                PatientImportIssueStore::STATUS_MANUAL_REVIEW,
                null,
                null,
                null,
                'В исходной карточке МИС отсутствует собственный MOID.'
            );
            $stats['issues']++;
            return;
        }
        if (!$replayIssue) {
            $existingIssue = (new PatientImportIssueStore())->findBySource((int) $r->branchId, (string) $r->misPtId);
            if ($existingIssue !== null && (string) $existingIssue['status'] === PatientImportIssueStore::STATUS_SKIPPED) {
                // пропущена сотрудником: та же версия — не трогаем; изменилась в МИС — обычный импорт (ниже закроет пропуск)
                if ((string) ($existingIssue['source_dlc'] ?? '') === (string) $r->dlc) {
                    $stats['skipped']++;

                    return;
                }
            } elseif ($existingIssue !== null && (string) $existingIssue['status'] !== PatientImportIssueStore::STATUS_RESOLVED) {
                // Не создаём вторую операцию, но сохраняем последнюю версию карты для replay после завершения merge.
                $refreshed = true;
                if ((string) ($existingIssue['source_dlc'] ?? '') !== (string) $r->dlc) {
                    $refreshed = (new PatientImportIssueStore())->refreshPayload($r);
                }
                if ($refreshed) {
                    $stats['issues']++;
                    return;
                }
                // Статус мог стать resolved между чтением и обновлением снимка — продолжаем обычный импорт.
            }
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
        if ($decision !== []) {
            $this->importDecided($r, $decision, $card, $cardMoid, $linked, $stats);

            return;
        }
        if ($this->skipUnchanged && $card !== null && (string) $card['dlc'] === $r->dlc && ($card['synced_at'] ?? null) !== null) { // synced_at пуст — карточка после переноса структуры, ещё не перечитана из МИС
            $stats['skipped']++;

            return;
        }
        $cardPatient = $card === null ? null : $this->repo->findPatient((int) $card['patient_id']);
        $target = $this->repo->findPatientByMoid($personMoid);
        // связь может быть записана только на другой стороне: тогда её персона — та, чья карточка ссылается на мой ИД
        $ref = $this->repo->findPatientByBranchMoid($cardMoid);

        $allCandidates = [];
        foreach ([$cardPatient, $target, $ref] as $candidate) {
            if ($candidate === null) {
                continue;
            }
            $id = (int) $candidate['id'];
            $allCandidates[$id] = $this->repo->findPatient($id) ?? $candidate;
        }
        // персоны, которые сотрудник отметил «разные люди» с персоной карточки, — не кандидаты (spec/PATIENT-MERGE.md, 13.1)
        if ($cardPatient !== null) {
            foreach (array_keys($allCandidates) as $id) {
                if ($id !== (int) $cardPatient['id'] && PatientDistinct::is((int) $cardPatient['id'], $id)) {
                    unset($allCandidates[$id]);
                }
            }
        }

        // Не меняем карточки персон, заблокированных незавершённым межсистемным merge.
        // Привязываем проблему к существующей операции: её COMPLETED/REJECTED переведёт карту дальше.
        if ($allCandidates !== [] && \Yii::$app->db->getTableSchema('{{%patient_merge_lock}}', true) !== null) {
            $locks = (new \yii\db\Query())
                ->select(['patient_id', 'operation_id'])
                ->from('{{%patient_merge_lock}}')
                ->where(['patient_id' => array_keys($allCandidates)])
                ->all(\Yii::$app->db);
            if ($locks !== []) {
                $operationIds = array_values(array_unique(array_map('strval', array_column($locks, 'operation_id'))));
                $lockedPatientIds = array_values(array_unique(array_map('intval', array_column($locks, 'patient_id'))));
                if (count($operationIds) === 1) {
                    (new PatientImportIssueStore())->record(
                        $r,
                        PatientImportIssueStore::TYPE_PATIENT_MERGE,
                        PatientImportIssueStore::STATUS_MERGE_PENDING,
                        $lockedPatientIds[0],
                        null,
                        $operationIds[0],
                        'Ожидание завершения уже выполняющегося объединения персон.'
                    );
                } else {
                    (new PatientImportIssueStore())->record(
                        $r,
                        PatientImportIssueStore::TYPE_BRANCH_MOID_CONFLICT,
                        PatientImportIssueStore::STATUS_MANUAL_REVIEW,
                        $lockedPatientIds[0],
                        $lockedPatientIds[1] ?? null,
                        null,
                        'Найдено несколько незавершённых операций объединения для связанных персон.'
                    );
                }
                $stats['issues']++;
                return;
            }
        }

        $authoritative = $linked !== null || $ref !== null;
        if (!$authoritative) {
            // Новая первичная карточка с уже занятым MOID — это тоже привязка к персоне,
            // поэтому без совпадения фамилии/даты рождения её нельзя присоединять автоматически.
            if ($cardPatient === null && $target !== null
                && !(new PatientIdentityMatcher())->canMerge($r, [], $this->repo->cardsOf((int) $target['id']))) {
                (new PatientImportIssueStore())->record(
                    $r,
                    PatientImportIssueStore::TYPE_IDENTITY_CONFLICT,
                    PatientImportIssueStore::STATUS_MANUAL_REVIEW,
                    (int) $target['id'],
                    null,
                    null,
                    'Не подтверждена идентичность новой первичной карточки и существующей персоны.'
                );
                $stats['issues']++;
                return;
            }
            $patient = $cardPatient ?? $target;
        } else {
            $candidates = $allCandidates;

            if ($candidates !== []) {
                $candidates = array_values($candidates);
                usort($candidates, static function (array $a, array $b): int {
                    return [(int) ($a['created_at'] ?? PHP_INT_MAX), (int) $a['id']]
                        <=> [(int) ($b['created_at'] ?? PHP_INT_MAX), (int) $b['id']];
                });
                $matcher = new PatientIdentityMatcher();
                $loose = PatientIdentityMatcher::looseLinked(); // связь есть — ФИО мягко (настройка)
                $cardsByPatient = [];

                // Даже привязка к одной найденной персоне требует подтверждения личности:
                // branch_moid не является доказательством, что это тот же человек.
                // Карточка уже в этой персоне и другой персоны связь не даёт — привязывать нечего, карточка просто обновляется
                // (spec/PATIENT-MERGE.md, 4.2: персона прежнего импорта с карточками на русском и украинском не стопорит обновление).
                $alreadyHere = $cardPatient !== null && count($candidates) === 1 && (int) $candidates[0]['id'] === (int) $cardPatient['id'];
                foreach ($alreadyHere ? [] : $candidates as $candidate) {
                    $candidateId = (int) $candidate['id'];
                    $cardsByPatient[$candidateId] = $this->repo->cardsOf($candidateId);
                    if (!$matcher->canMerge($r, [], $cardsByPatient[$candidateId], $loose)) {
                        (new PatientImportIssueStore())->record(
                            $r,
                            $linked !== null
                                ? PatientImportIssueStore::TYPE_BRANCH_MOID_CONFLICT
                                : PatientImportIssueStore::TYPE_IDENTITY_CONFLICT,
                            PatientImportIssueStore::STATUS_MANUAL_REVIEW,
                            $candidateId,
                            null,
                            null,
                            'Не подтверждена идентичность карточки и найденной персоны: фамилия и дата рождения должны совпадать, пол не должен противоречить.'
                        );
                        $stats['issues']++;
                        return;
                    }
                }
            }

            if (count($candidates) > 1) {
                $primary = $candidates[0];
                $primaryCards = $cardsByPatient[(int) $primary['id']];

                foreach (array_slice($candidates, 1) as $conflict) {
                    if (!PatientIdentityMatcher::canMergeCards(
                        $primaryCards,
                        $cardsByPatient[(int) $conflict['id']],
                        $loose
                    )) {
                        (new PatientImportIssueStore())->record(
                            $r,
                            $linked !== null
                                ? PatientImportIssueStore::TYPE_BRANCH_MOID_CONFLICT
                                : PatientImportIssueStore::TYPE_IDENTITY_CONFLICT,
                            PatientImportIssueStore::STATUS_MANUAL_REVIEW,
                            (int) $primary['id'],
                            (int) $conflict['id'],
                            null,
                            'Данные существующих персон противоречат друг другу; автоматическое объединение запрещено.'
                        );
                        $stats['issues']++;
                        return;
                    }
                }

                $source = $candidates[1];
                try {
                    $operation = \common\components\patient\PatientMergeWorkflow::request(
                        (int) $source['id'], (int) $primary['id'], $personMoid
                    );
                    (new PatientImportIssueStore())->record(
                        $r, PatientImportIssueStore::TYPE_PATIENT_MERGE,
                        PatientImportIssueStore::STATUS_MERGE_PENDING,
                        (int) $primary['id'], (int) $source['id'], $operation->operationId
                    );
                } catch (\Throwable $e) {
                    (new PatientImportIssueStore())->record(
                        $r, PatientImportIssueStore::TYPE_MERGE_REJECTED,
                        PatientImportIssueStore::STATUS_MANUAL_REVIEW,
                        (int) $primary['id'], (int) $source['id'], null, $e->getMessage()
                    );
                }
                $stats['issues']++;
                return;
            }

            $patient = $candidates[0] ?? null;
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

        $this->storeCard($patientId, $r, $card, $cardMoid, $linked, $stats);
        if (!$replayIssue) {
            (new PatientImportIssueStore())->closeSkipped((int) $r->branchId, (string) $r->misPtId);
        }
    }

    /**
     * Решение сотрудника по проблемной карточке (spec/PATIENT-MERGE.md, 13.1). Карточка ещё не привязана ни к кому.
     * link — к выбранной персоне, только если проверка личности пройдена; separate — новая персона со своим MOID и пары «разные люди».
     */
    private function importDecided(PatientRecord $r, array $decision, ?array $card, string $cardMoid, ?string $linked, array &$stats): void
    {
        if ($card !== null) {
            throw new \RuntimeException(\Yii::t('medadmin', 'Карточка МИС уже привязана к персоне #{id}.', ['id' => (int) $card['patient_id']]));
        }
        if (isset($decision['link'])) {
            $patient = $this->repo->findPatient((int) $decision['link']);
            if ($patient === null || $patient['merged_into_id'] !== null) {
                throw new \RuntimeException(\Yii::t('medadmin', 'Персона не найдена или уже объединена с другой.'));
            }
            if (!(new PatientIdentityMatcher())->canMerge($r, [], $this->repo->cardsOf((int) $patient['id']), $linked !== null && PatientIdentityMatcher::looseLinked())) {
                throw new \RuntimeException(\Yii::t('medadmin', 'Проверка личности не пройдена: фамилия, имя, дата рождения и отчество (если есть в обеих карточках) должны совпадать, пол не должен противоречить.'));
            }
            $stats['updated']++;
            $this->storeCard((int) $patient['id'], $r, null, $cardMoid, $linked, $stats);

            return;
        }
        if ($this->repo->findPatientByMoid($cardMoid) !== null) {
            throw new \RuntimeException(\Yii::t('medadmin', 'MOID карточки уже у другой персоны; отдельную персону создать нельзя.'));
        }
        $now = time();
        $patientId = $this->repo->createPatient(['moid' => $cardMoid, 'created_at' => $now, 'updated_at' => $now]);
        $stats['created']++;
        foreach ((array) ($decision['separate'] ?? []) as $other) {
            PatientDistinct::mark($patientId, (int) $other);
        }
        $this->storeCard($patientId, $r, null, $cardMoid, $linked, $stats);
    }

    /** Сохранить карточку персоне и пересчитать персону (первичный MOID, поля списка, почта и администратор для кабинета). */
    private function storeCard(int $patientId, PatientRecord $r, ?array $card, string $cardMoid, ?string $linked, array &$stats): void
    {
        $now = time();
        $before = $this->portalView($patientId);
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
        if ($before !== null && $before !== $this->portalView($patientId)) {
            $this->portalChanged($patientId);
        }
        if ($card === null || (string) ($card['email'] ?? '') !== (string) $r->email) {
            $this->emailChanged($patientId);
        }
        // ответственный администратор карточки сменился (или персоны объединились) — контакт в кабинете пациента на портале
        if ((string) ($card['admin_staff_id'] ?? '') !== (string) ($r->adminMisId ?? '')) {
            $this->adminChanged($patientId);
        }
        // в МИС исправили ФИО, дату рождения или пол — проблемные карточки этой персоны проверяются заново сами
        if ($card !== null && [(string) $card['fullname'], (string) $card['dob'], (string) $card['sex']] !== [(string) $r->fullname, (string) $r->dob, (string) $r->sex]
            && class_exists(\Yii::class, false) && isset(\Yii::$app)) {
            try {
                (new PatientImportIssueStore())->requeueForPatient($patientId);
            } catch (\Throwable $e) {
                \Yii::warning('Проблемные карточки персоны ' . $patientId . ' на повтор: ' . $e->getMessage(), 'mis');
            }
        }
    }

    /**
     * Пересчитать первичную карточку и поля персоны (после объединения персон, команда mis/refresh-persons). Портал получает новые
     * MOID и ФИО, если они изменились. Возвращает [было, стало] MOID.
     *
     * @return array{0:string,1:string}
     * @throws PatientImportConflictException новый MOID уже у другой персоны
     */
    public function refresh(int $patientId): array
    {
        $patient = $this->repo->findPatient($patientId);
        if ($patient === null) {
            return ['', ''];
        }
        $patientId = (int) $patient['id'];
        $before = $this->portalView($patientId);
        $stats = [];
        $this->refreshPerson($patientId, $stats);
        if ($before !== null && $before !== $this->portalView($patientId)) {
            $this->portalChanged($patientId);
        }
        $after = $this->repo->findPatient($patientId);

        return [(string) $patient['moid'], (string) ($after['moid'] ?? '')];
    }

    /** То, что о персоне видит портал из МИС (PortalPublisher::patientPayload): MOID, ФИО, дата рождения; null — нет модели (тесты без Yii). */
    private function portalView(int $patientId): ?array
    {
        if (!class_exists(\common\models\Patient::class) || !isset(\Yii::$app)) {
            return null;
        }
        $p = \common\models\Patient::findOne($patientId);

        return $p === null ? [] : [(string) $p->moid, (string) $p->fullname, (string) $p->dob];
    }

    /** MOID, ФИО или дата рождения персоны изменились в МИС — портал получает актуальные данные (если персона на портале; spec/AUDIT-FIXES.md, 4.8). */
    private function portalChanged(int $patientId): void
    {
        if (!class_exists(\common\components\sync\PortalPublisher::class)) {
            return;
        }
        try {
            $p = \common\models\Patient::findOne($patientId);
            if ($p !== null && $p->merged_into_id === null) {
                \common\components\sync\PortalPublisher::patientChanged($p);
            }
        } catch (\Throwable $e) {
            \Yii::warning('Данные пациента ' . $patientId . ' → портал: ' . $e->getMessage(), 'mis');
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
        if (!class_exists(\common\components\cabinet\CabinetActions::class) || !\Medportal\Core\Modules\ModuleRegistry::isEnabled('cabinet')) {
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
     * этот ИД (карточка первичной придёт позже и присоединится по нему). Карточка без связи в рабочей МИС, у которой связь есть
     * в старой МИС с другой карточкой этой персоны, считается связанной (spec/MIS-ARCHIVE.md).
     */
    private function refreshPerson(int $patientId, array &$stats): void
    {
        $patient = $this->repo->findPatient($patientId);
        $cards = $this->repo->cardsOf($patientId);
        if ($patient === null || $cards === []) {
            return;
        }
        $moids = [];
        foreach ($cards as $c) {
            $moids[(string) $c['moid']] = true;
        }
        // связь карточки: своя в рабочей МИС; если её нет — из старой МИС, но только к карточке этой же персоны (spec/MIS-ARCHIVE.md)
        $archive = $this->repo->archiveLinksOf($patientId);
        $link = static function (array $c) use ($archive, $moids): string {
            $own = trim((string) ($c['branch_moid'] ?? ''));
            if ($own !== '') {
                return $own;
            }
            $old = $archive[(int) $c['branch_id'] . ':' . $c['moid']] ?? '';

            return $old !== '' && $old !== (string) $c['moid'] && isset($moids[$old]) ? $old : '';
        };
        $pointed = [];
        foreach ($cards as $c) {
            $b = $link($c);
            if ($b !== '') {
                $pointed[$b] = true;
            }
        }
        $rank = function (array $c) use ($pointed, $patient, $link): array {
            return [
                $link($c) === '' ? 0 : 1,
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
            // ссылка МИС ведёт к персоне, отмеченной «разные люди», — персона остаётся со своим MOID
            if ($other !== null && (int) $other['id'] !== $patientId && PatientDistinct::is($patientId, (int) $other['id'])) {
                $moid = $own;
                $other = $moid === (string) $patient['moid'] ? null : $this->repo->findPatientByMoid($moid);
            }
            if ($other !== null && (int) $other['id'] !== $patientId) {
                throw new PatientImportConflictException(
                    PatientImportIssueStore::TYPE_BRANCH_MOID_CONFLICT,
                    'Новый основной MOID уже принадлежит другой персоне; автоматическое объединение запрещено без повторной проверки идентичности.',
                    $patientId,
                    (int) $other['id']
                );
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
