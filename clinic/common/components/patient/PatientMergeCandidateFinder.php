<?php

declare(strict_types=1);

namespace common\components\patient;

use common\components\mis\PatientDistinct;
use common\components\mis\PatientIdentityMatcher;
use Medportal\PatientMerge\PatientMergeValidationException;
use Yii;
use yii\db\Query;

/**
 * Проверочный отчёт объединения персон (spec/PATIENT-MERGE.md, 13.2): только чтение. Консоль `patient-merge/preflight` и страница кабинета
 * «Проверка объединения» показывают одно и то же.
 *
 * Пары по связи МИС (карточка ссылается branch_moid на MOID другой персоны или её карточки): объединится / на проверку / остановится (код причины);
 * возможные дубли — без связи, но с совпавшими фамилией, первой буквой имени и датой рождения (импорт их не объединит): в одной МИС (у персон есть карточки
 * одного подразделения — в МИС пациента завели дважды и не объединили), между разными МИС, с тестовой карточкой (у одной из персон отметка «тестовый»).
 * Пары «разные люди» пропускаются.
 */
final class PatientMergeCandidateFinder
{
    public const MERGE = 'merge';
    public const REVIEW = 'review';
    public const STOP = 'stop';
    /** возможный дубль между разными МИС */
    public const DATA = 'data';
    /** возможный дубль в одной МИС */
    public const DATA_SAME = 'data_same';
    /** возможный дубль, у одной из персон тестовая карточка */
    public const DATA_TEST = 'data_test';
    /** все виды возможных дублей */
    /** связь только в архивной (старой) МИС: в рабочей МИС её нет (spec/MIS-ARCHIVE.md) — исправить в рабочей МИС, если это один человек */
    public const DATA_ARCHIVE = 'data_archive';
    public const DATA_ALL = [self::DATA_SAME, self::DATA, self::DATA_TEST, self::DATA_ARCHIVE];

    /**
     * @return array{rows: list<array{result:string,target:array,source:array,why:string,code:?string,detail:string}>,
     *               summary: array{patients:int,linked:int,merge:int,review:int,stop:int,distinct:int,data_same:int,data:int,data_test:int,reasons:array<string,int>,seconds:float}}
     *         target/source — id, name, dob, sex, cards («подразделение: MOID» через запятую), test
     */
    public static function run(): array
    {
        $t = microtime(true);
        $patients = [];
        foreach ((new Query())->select(['id', 'moid', 'created_at', 'any_test'])->from('{{%patient}}')->where(['merged_into_id' => null])->each(5000) as $p) {
            $patients[(int) $p['id']] = ['moid' => (string) $p['moid'], 'created_at' => (int) $p['created_at'], 'test' => (bool) $p['any_test']];
        }
        $branches = (new Query())->select(['name', 'id'])->from('{{%branch}}')->indexBy('id')->column();
        $byMoid = [];
        foreach ($patients as $id => $p) {
            $byMoid[$p['moid']] = $id;
        }
        $cards = [];
        $cardOwnerByMoid = [];
        foreach ((new Query())->select(['patient_id', 'branch_id', 'moid', 'branch_moid', 'fullname', 'dob', 'sex', 'is_test'])->from('{{%patient_mis_card}}')->where(\common\models\PatientMisCard::current())->each(5000) as $c) {
            $pid = (int) $c['patient_id'];
            if (!isset($patients[$pid])) {
                continue;
            }
            $cards[$pid][] = $c;
            if ((string) $c['moid'] !== '') {
                $cardOwnerByMoid[(string) $c['moid']][$pid] = true;
            }
        }

        $linked = [];
        foreach ($cards as $pid => $list) {
            foreach ($list as $c) {
                $l = trim((string) $c['branch_moid']);
                if ($l === '') {
                    continue;
                }
                $others = array_keys($cardOwnerByMoid[$l] ?? []);
                if (isset($byMoid[$l])) {
                    $others[] = $byMoid[$l];
                }
                foreach (array_unique($others) as $q) {
                    if ($q !== $pid) {
                        $linked[self::pairKey($pid, $q)] = 'branch_moid ' . $l;
                    }
                }
            }
        }

        // связь только в старой МИС: архивная карточка была связана с карточкой другой нашей персоны, в рабочей МИС связи нет
        $archiveOnly = [];
        if (Yii::$app->db->getTableSchema('{{%patient_mis_card}}')?->getColumn('archive_link') !== null) {
            foreach ((new Query())->select(['patient_id', 'moid', 'archive_link'])->from('{{%patient_mis_card}}')
                ->where(['in', 'branch_id', \common\models\Branch::archiveIdsQuery()])->andWhere(['not', ['archive_link' => null]])->andWhere(['<>', 'archive_link', ''])->each(5000) as $c) {
                $pid = (int) $c['patient_id'];
                $l = (string) $c['archive_link'];
                $others = array_keys($cardOwnerByMoid[$l] ?? []);
                if (isset($byMoid[$l])) {
                    $others[] = $byMoid[$l];
                }
                foreach (array_unique($others) as $q) {
                    $pk = self::pairKey($pid, $q);
                    if ($q !== $pid && isset($patients[$pid]) && !isset($linked[$pk])) {
                        $archiveOnly[$pk] = 'archive ' . $c['moid'] . ' → ' . $l;
                    }
                }
            }
        }

        $byKey = [];
        foreach ($cards as $pid => $list) {
            foreach ($list as $c) {
                $k = PatientIdentityMatcher::identityKey($c);
                if ($k !== null) {
                    $byKey[$k][$pid] = true;
                }
            }
        }
        $dataOnly = [];
        foreach ($byKey as $ids) {
            $ids = array_keys($ids);
            for ($i = 0, $n = count($ids); $i < $n; $i++) {
                for ($j = $i + 1; $j < $n; $j++) {
                    $pk = self::pairKey($ids[$i], $ids[$j]);
                    if (!isset($linked[$pk]) && !isset($archiveOnly[$pk]) && PatientIdentityMatcher::canMergeCards($cards[$ids[$i]], $cards[$ids[$j]], true)) { // дубли — мягко (Іван = Иван)
                        $dataOnly[$pk] = '';
                    }
                }
            }
        }

        $info = static function (int $id) use ($cards, $patients, $branches): array {
            $list = $cards[$id] ?? [];
            $c = $list[0] ?? [];
            $test = $patients[$id]['test'] ?? false;
            $names = [];
            foreach ($list as $card) {
                $names[] = ($branches[$card['branch_id']] ?? ('#' . $card['branch_id'])) . ': ' . $card['moid'];
                $test = $test || (bool) $card['is_test'];
            }

            return ['id' => $id, 'name' => (string) ($c['fullname'] ?? ''), 'dob' => (string) ($c['dob'] ?? ''), 'sex' => (string) ($c['sex'] ?? ''), 'cards' => implode(', ', $names), 'test' => $test];
        };
        $sum = ['patients' => count($patients), 'linked' => count($linked), self::MERGE => 0, self::REVIEW => 0, self::STOP => 0, 'distinct' => 0, self::DATA_SAME => 0, self::DATA => 0, self::DATA_TEST => 0, self::DATA_ARCHIVE => 0, 'reasons' => []];
        $rows = [];
        foreach ($linked + $archiveOnly + $dataOnly as $pk => $why) {
            [$target, $source] = self::order($pk, $patients);
            if (PatientDistinct::is($target, $source)) { // сотрудник отметил «разные люди» — импорт их не сводит
                $sum['distinct'] += isset($linked[$pk]) ? 1 : 0;
                continue;
            }
            $code = null;
            $detail = '';
            if (isset($archiveOnly[$pk])) {
                $result = self::DATA_ARCHIVE;
            } elseif (!isset($linked[$pk])) {
                $branchesOf = static fn (int $id): array => array_unique(array_map(static fn (array $c): int => (int) $c['branch_id'], $cards[$id] ?? []));
                $result = ($patients[$target]['test'] || $patients[$source]['test'] || self::anyTest($cards[$target] ?? []) || self::anyTest($cards[$source] ?? [])) ? self::DATA_TEST
                    : (array_intersect($branchesOf($target), $branchesOf($source)) !== [] ? self::DATA_SAME : self::DATA);
            } elseif (!PatientIdentityMatcher::canMergeCards($cards[$source] ?? [], $cards[$target] ?? [])) {
                $result = self::REVIEW;
            } else {
                try {
                    PatientMergeWorkflow::preflight($source, $target, $patients[$target]['moid']);
                    $result = self::MERGE;
                } catch (PatientMergeValidationException $e) {
                    $result = self::STOP;
                    $code = $e->errorCode;
                    $detail = $e->getMessage();
                    $sum['reasons'][$code] = ($sum['reasons'][$code] ?? 0) + 1;
                }
            }
            $sum[$result]++;
            $rows[] = ['result' => $result, 'target' => $info($target), 'source' => $info($source), 'why' => $why, 'code' => $code, 'detail' => $detail];
        }
        $sum['seconds'] = round(microtime(true) - $t, 1);

        return ['rows' => $rows, 'summary' => $sum];
    }

    /** CSV (UTF-8 с BOM, «;») для Excel: итог, основание, подробно и о каждой персоне — id, ФИО, дата, пол, карточки, тестовый. */
    public static function csv(array $rows): string
    {
        $labels = self::labels();
        $f = fopen('php://temp', 'w+b');
        fwrite($f, "\xEF\xBB\xBF");
        $person = [Yii::t('medadmin', 'ФИО'), Yii::t('medadmin', 'дата рождения'), Yii::t('medadmin', 'пол'), Yii::t('medadmin', 'карточки (подразделение: MOID)'), Yii::t('medadmin', 'тестовый')];
        fputcsv($f, array_merge([Yii::t('medadmin', 'итог'), Yii::t('medadmin', 'основание'), Yii::t('medadmin', 'подробно'), Yii::t('medadmin', 'основная')], $person, [Yii::t('medadmin', 'исходная')], $person), ';');
        $yes = Yii::t('medadmin', 'да');
        $no = Yii::t('medadmin', 'нет');
        $p = static fn (array $x): array => [$x['name'], $x['dob'], $x['sex'], $x['cards'], $x['test'] ? $yes : $no];
        $review = Yii::t('medadmin', 'личность не подтверждена');
        $data = Yii::t('medadmin', 'нет связи в МИС: импорт не объединит');
        foreach ($rows as $r) {
            $detail = $r['code'] !== null ? $r['code'] . ': ' . $r['detail'] : ($r['result'] === self::REVIEW ? $review : (in_array($r['result'], self::DATA_ALL, true) ? $data : ''));
            fputcsv($f, array_merge([$labels[$r['result']], $r['why'], $detail, $r['target']['id']], $p($r['target']), [$r['source']['id']], $p($r['source'])), ';');
        }
        rewind($f);

        return (string) stream_get_contents($f);
    }

    /** @return array<string,string> подписи итога пары */
    public static function labels(): array
    {
        return [self::MERGE => Yii::t('medadmin', 'объединится'), self::REVIEW => Yii::t('medadmin', 'на проверку'), self::STOP => Yii::t('medadmin', 'остановится'), self::DATA_SAME => Yii::t('medadmin', 'дубль в одной МИС'), self::DATA => Yii::t('medadmin', 'дубль между МИС'), self::DATA_TEST => Yii::t('medadmin', 'дубль с тестовой'), self::DATA_ARCHIVE => Yii::t('medadmin', 'связь только в старой МИС')];
    }

    /** @return array{0:int,1:int} [основная (создана раньше), исходная] */
    private static function order(string $pk, array $patients): array
    {
        [$a, $b] = array_map('intval', explode('-', $pk));

        return [$patients[$a]['created_at'], $a] <= [$patients[$b]['created_at'], $b] ? [$a, $b] : [$b, $a];
    }

    private static function anyTest(array $cards): bool
    {
        foreach ($cards as $c) {
            if ((int) $c['is_test'] === 1) {
                return true;
            }
        }

        return false;
    }

    private static function pairKey(int $a, int $b): string
    {
        return min($a, $b) . '-' . max($a, $b);
    }
}
