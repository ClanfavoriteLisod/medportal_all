<?php

declare(strict_types=1);

namespace common\components\mis;

use common\components\patient\PatientMergeWorkflow;
use common\models\Branch;
use common\models\Patient;
use Medportal\PatientMerge\PatientMergeOperationStatus;
use Medportal\PatientMerge\PatientMergeValidationException;
use Yii;
use yii\db\Query;
use Medportal\Mis\MisSourceInterface;
use Medportal\Mis\MisMergeSourceInterface;

/**
 * Объединения карточек в МИС (spec/PATIENT-MERGE.md, раздел 16). Doctor Eleks объединяет дубли удалением исходной карточки;
 * МИС — источник правды: объединили там — объединяем и мы, без проверки личности.
 *
 * 1. read() — новые объединения из МИС (MisMergeSourceInterface) в mis_card_merge;
 * 2. process() — по каждой: исходная карточка помечается «объединена в МИС» (на профиль больше не влияет), а если обе карточки
 *    у нас в разных персонах — объединение персон (PatientMergeWorkflow, основная — созданная раньше); итог операции — в строке.
 */
final class MisCardMergeSync
{
    public const NEW = 'new';          // прочитано, не обработано
    public const WAITING = 'waiting';  // оставшейся карточки у нас ещё нет — ждём импорта
    public const MERGING = 'merging';  // идёт объединение персон
    public const DONE = 'done';
    public const NOTHING = 'nothing';  // исходной карточки у нас нет — нечего объединять
    public const FAILED = 'failed';    // объединение персон отклонено — причина в error
    public const UNKNOWN = 'unknown';  // в МИС не найдено, куда объединена исходная карточка

    private const TABLE = '{{%mis_card_merge}}';
    /** Временные причины отказа — повтор на следующем проходе. */
    private const TRANSIENT = ['outbox_pending'];
    /** Объединений за проход (два запроса к МИС на пачку). */
    private const PAGE = 50;

    /**
     * Прочитать новые объединения подразделения из МИС (после последней прочитанной записи).
     *
     * @return int сколько новых
     */
    public static function read(Branch $branch, MisSourceInterface $source): int
    {
        if (!$source instanceof MisMergeSourceInterface || !self::ready()) {
            return 0;
        }
        $after = (int) (new Query())->from(self::TABLE)->where(['branch_id' => (int) $branch->id])->max('merge_mark');
        $n = 0;
        // одна пачка за проход: два запроса к МИС; остальное — на следующих проходах (не грузим базу МИС, spec/PATIENT-MERGE.md 16)
        foreach ($source->fetchMerges($after, self::PAGE) as $r) {
            if ($r['source'] === $r['target']
                || (new Query())->from(self::TABLE)->where(['branch_id' => (int) $branch->id, 'source_pt_id' => (string) $r['source']])->exists()) {
                continue; // уже прочитана (строки одного объединения могли прийти на границе пачек)
            }
            $now = time();
            Yii::$app->db->createCommand()->insert(self::TABLE, [
                'branch_id' => (int) $branch->id, 'merge_mark' => (int) $r['id'], 'source_pt_id' => (string) $r['source'],
                'target_pt_id' => $r['target'], 'merged_mis_at' => $r['at'] !== null ? substr((string) $r['at'], 0, 32) : null,
                'status' => $r['target'] === null ? self::UNKNOWN : self::NEW, 'created_at' => $now, 'updated_at' => $now,
            ])->execute();
            $n++;
        }

        return $n;
    }

    /**
     * Обработать незавершённые объединения (все подразделения).
     *
     * @return array<string,int> состояние => сколько строк перешло в него
     */
    public static function process(int $limit = 200): array
    {
        $out = [];
        if (!self::ready()) {
            return $out;
        }
        $rows = (new Query())->from(self::TABLE)->where(['status' => [self::NEW, self::WAITING, self::MERGING]])->orderBy(['merge_mark' => SORT_ASC, 'id' => SORT_ASC])->limit($limit)->all();
        foreach ($rows as $row) {
            try {
                $status = self::one($row);
            } catch (\Throwable $e) {
                Yii::warning('Объединение в МИС #' . $row['id'] . ': ' . $e->getMessage(), 'mis');
                self::set((int) $row['id'], (string) $row['status'], ['error' => mb_substr($e->getMessage(), 0, 2000)]); // повтор на следующем проходе
                continue;
            }
            $out[$status] = ($out[$status] ?? 0) + 1;
        }

        return $out;
    }

    /** Подпись основания на странице «Объединённые персоны»: операция начата по объединению в МИС. */
    public static function forOperation(string $operationId): ?array
    {
        if (!self::ready()) {
            return null;
        }
        $r = (new Query())->from(self::TABLE)->where(['operation_id' => $operationId])->one();

        return $r === false ? null : $r;
    }

    private static function one(array $row): string
    {
        $id = (int) $row['id'];
        $branch = (int) $row['branch_id'];
        if ((string) $row['status'] === self::MERGING) {
            return self::checkOperation($row);
        }
        $repo = new DbPatientRepository();
        $source = $repo->findCard($branch, (string) $row['source_pt_id']);
        if ($source === null) {
            return self::set($id, self::NOTHING);
        }
        if ((string) ($source['merged_into'] ?? '') !== (string) $row['target_pt_id']) {
            Yii::$app->db->createCommand()->update('{{%patient_mis_card}}', ['merged_into' => (string) $row['target_pt_id'], 'merged_at' => time()], ['id' => (int) $source['id']])->execute();
        }
        $target = $repo->findCard($branch, (string) $row['target_pt_id']);
        if ($target === null) {
            return self::set($id, self::WAITING);
        }
        $a = self::person((int) $source['patient_id']);
        $b = self::person((int) $target['patient_id']);
        if ($a === null || $b === null) {
            return self::set($id, self::FAILED, ['error' => 'Персона карточки не найдена.']);
        }
        if ((int) $a->id === (int) $b->id) {
            return self::set($id, self::DONE);
        }
        // основная — созданная у нас раньше (spec/PATIENT-MERGE.md, 4.4), какую бы ни оставила МИС
        [$main, $other] = [(int) $a->created_at, (int) $a->id] <= [(int) $b->created_at, (int) $b->id] ? [$a, $b] : [$b, $a];
        try { // сначала проверка без операции: временное препятствие (неотправленные команды портала) — ждём, операцию не плодим
            PatientMergeWorkflow::preflight((int) $other->id, (int) $main->id, (string) $main->moid, true);
        } catch (PatientMergeValidationException $e) {
            if (in_array($e->errorCode, self::TRANSIENT, true)) {
                return self::set($id, (string) $row['status'], ['error' => $e->getMessage()]);
            }
        }
        try { // отказ по существу — операция фиксирует его (страница «Объединённые персоны» → «отклонены»)
            $op = PatientMergeWorkflow::request((int) $other->id, (int) $main->id, (string) $main->moid, true, 'mis_merge');
        } catch (PatientMergeValidationException $e) {
            return self::set($id, self::FAILED, ['error' => $e->getMessage()]);
        }

        return self::set($id, self::MERGING, ['operation_id' => $op->operationId, 'error' => null]);
    }

    private static function checkOperation(array $row): string
    {
        $op = (new Query())->select(['status', 'error_code'])->from('{{%patient_merge_operation}}')->where(['operation_id' => (string) $row['operation_id']])->one();
        if ($op === false) {
            return self::set((int) $row['id'], self::NEW, ['operation_id' => null]); // операции нет — начать заново
        }
        if ($op['status'] === PatientMergeOperationStatus::COMPLETED) {
            return self::set((int) $row['id'], self::DONE, ['error' => null]);
        }
        if ($op['status'] === PatientMergeOperationStatus::REJECTED) {
            return self::set((int) $row['id'], self::FAILED, ['error' => 'Объединение персон отклонено: ' . $op['error_code']]);
        }

        return self::MERGING;
    }

    /** Персона, а если она уже объединена — та, в которую (по цепочке). */
    private static function person(int $id): ?Patient
    {
        for ($i = 0; $i < 10; $i++) {
            $p = Patient::findOne($id);
            if ($p === null || $p->merged_into_id === null) {
                return $p;
            }
            $id = (int) $p->merged_into_id;
        }

        return null;
    }

    private static function set(int $id, string $status, array $extra = []): string
    {
        Yii::$app->db->createCommand()->update(self::TABLE, ['status' => $status, 'updated_at' => time()] + $extra, ['id' => $id])->execute();

        return $status;
    }

    private static function ready(): bool
    {
        return Yii::$app->db->getTableSchema(self::TABLE) !== null;
    }
}
