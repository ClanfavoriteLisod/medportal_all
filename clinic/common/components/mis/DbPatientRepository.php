<?php

declare(strict_types=1);

namespace common\components\mis;

use Yii;
use yii\db\Connection;
use yii\db\Query;

/** Хранилище импорта в БД приложения: таблицы patient и patient_mis_card. */
final class DbPatientRepository implements PatientRepositoryInterface
{
    /** Отслеживаемые поля карточки для истории изменений (spec/PATIENT-CARD-HISTORY.md, решение 4). */
    public const TRACKED = ['fullname', 'dob', 'sex', 'email', 'country', 'county', 'city', 'alive', 'is_test', 'admin_staff_id', 'moid', 'branch_moid', 'provider_ref'];

    /** @var Connection */
    private $db;

    /** Источник записей истории карточки: import, archive, decision (решение по проблемной карточке). */
    public string $source = 'import';

    public function __construct(?Connection $db = null)
    {
        $this->db = $db ?? Yii::$app->db;
    }

    public function findCard(int $branchId, string $misPtId): ?array
    {
        $row = (new Query())->from('{{%patient_mis_card}}')->where(['branch_id' => $branchId, 'mis_pt_id' => $misPtId])->one($this->db);

        return $row === false ? null : $row;
    }

    public function findPatientByMoid(string $moid): ?array
    {
        $row = (new Query())->from('{{%patient}}')->where(['moid' => $moid, 'merged_into_id' => null])->one($this->db);

        return $row === false ? null : $row;
    }

    public function findCardByMisMoid(string $cardMoid): ?array
    {
        $row = (new Query())->from('{{%patient_mis_card}}')->where(['moid' => $cardMoid])->andWhere(\common\models\PatientMisCard::current())->orderBy('id')->one($this->db);

        return $row === false ? null : $row;
    }

    public function findPatientByBranchMoid(string $moid): ?array
    {
        $row = (new Query())->select('p.*')->from(['p' => '{{%patient}}'])
            ->innerJoin(['c' => '{{%patient_mis_card}}'], 'c.patient_id = p.id')
            ->where(['c.branch_moid' => $moid, 'p.merged_into_id' => null])->andWhere(\common\models\PatientMisCard::current('c.branch_id'))
            ->orderBy('p.id')->one($this->db);

        return $row === false ? null : $row;
    }

    public function findPatient(int $id): ?array
    {
        for ($i = 0; $i < 10; $i++) { // цепочка слияний короткая; предел — защита от цикла
            $row = (new Query())->from('{{%patient}}')->where(['id' => $id])->one($this->db);
            if ($row === false) {
                return null;
            }
            if ($row['merged_into_id'] === null) {
                return $row;
            }
            $id = (int) $row['merged_into_id'];
        }

        return null;
    }

    public function createPatient(array $fields): int
    {
        $this->db->createCommand()->insert('{{%patient}}', $fields)->execute();

        return (int) $this->db->getLastInsertID();
    }

    public function updatePatient(int $id, array $fields): void
    {
        if ($fields !== []) {
            $this->db->createCommand()->update('{{%patient}}', $fields, ['id' => $id])->execute();
        }
    }

    public function saveCard(int $patientId, array $fields): void
    {
        $existing = $this->findCard((int) $fields['branch_id'], (string) $fields['mis_pt_id']);
        if ($existing === null) {
            $this->db->createCommand()->insert('{{%patient_mis_card}}', $fields + ['patient_id' => $patientId])->execute();
            $initial = [];
            foreach (self::TRACKED as $f) {
                if (array_key_exists($f, $fields) && $fields[$f] !== null && (string) $fields[$f] !== '') {
                    $initial[$f] = [null, (string) $fields[$f]];
                }
            }
            $this->logChange($patientId, (int) $this->db->getLastInsertID(), $fields, 'added', $initial);
        } else {
            $this->db->createCommand()->update('{{%patient_mis_card}}', $fields + ['patient_id' => $patientId], ['id' => $existing['id']])->execute();
            $diff = [];
            foreach (self::TRACKED as $f) {
                if (!array_key_exists($f, $fields)) {
                    continue;
                }
                $old = $existing[$f] === null ? null : (string) $existing[$f];
                $new = $fields[$f] === null ? null : (string) $fields[$f];
                if (($old ?? '') !== ($new ?? '')) {
                    $diff[$f] = [$old, $new];
                }
            }
            if ((int) $existing['patient_id'] !== $patientId) {
                $this->logChange((int) $existing['patient_id'], (int) $existing['id'], $fields, 'moved', ['patient' => [(string) $existing['patient_id'], (string) $patientId]]);
            }
            if ($diff !== []) {
                $this->logChange($patientId, (int) $existing['id'], $fields, 'changed', $diff);
            }
        }
    }

    /** Запись истории изменений карточки (spec/PATIENT-CARD-HISTORY.md); нет таблицы (до миграции) — пропуск. */
    private function logChange(int $patientId, int $cardId, array $fields, string $kind, array $changes): void
    {
        static $has = null;
        $has ??= $this->db->getTableSchema('{{%patient_mis_card_change}}') !== null;
        if (!$has) {
            return;
        }
        $this->db->createCommand()->insert('{{%patient_mis_card_change}}', [
            'patient_id' => $patientId,
            'card_id' => $cardId,
            'branch_id' => (int) $fields['branch_id'],
            'mis_pt_id' => (string) $fields['mis_pt_id'],
            'kind' => $kind,
            'changes' => json_encode($changes, JSON_UNESCAPED_UNICODE),
            'source' => $this->source,
            'dlc' => isset($fields['dlc']) ? mb_substr((string) $fields['dlc'], 0, 40) : null,
            'created_at' => time(),
        ])->execute();
    }

    public function cardsOf(int $patientId): array
    {
        // архивные карточки (старая МИС, spec/MIS-ARCHIVE.md) на профиль и проверку личности не влияют
        return (new Query())->from('{{%patient_mis_card}}')->where(['patient_id' => $patientId])->andWhere(\common\models\PatientMisCard::current())->all($this->db);
    }

    public function archiveLinksOf(int $patientId): array
    {
        // связь карточки в старой МИС (spec/MIS-ARCHIVE.md): ключ — подразделение-владелец архива и MOID карточки
        $rows = (new Query())->select(['b.archive_of', 'c.moid', 'c.branch_moid'])->from(['c' => '{{%patient_mis_card}}'])
            ->innerJoin(['b' => '{{%branch}}'], 'b.id = c.branch_id')
            ->where(['c.patient_id' => $patientId, 'c.merged_into' => null])->andWhere(['not', ['b.archive_of' => null]])
            ->andWhere(['not', ['c.branch_moid' => null]])->andWhere(['<>', 'c.branch_moid', ''])->all($this->db);
        $links = [];
        foreach ($rows as $r) {
            $links[(int) $r['archive_of'] . ':' . $r['moid']] = trim((string) $r['branch_moid']);
        }

        return $links;
    }

    public function transaction(callable $fn)
    {
        return $this->db->transaction($fn);
    }
}
