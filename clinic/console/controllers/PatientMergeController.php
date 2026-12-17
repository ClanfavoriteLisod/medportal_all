<?php

namespace console\controllers;

use common\components\mis\PatientDistinct;
use common\components\mis\PatientIdentityMatcher;
use common\components\patient\PatientMergeWorkflow;
use Medportal\PatientMerge\PatientMergeValidationException;
use yii\console\Controller;
use yii\console\ExitCode;
use yii\db\Query;

/**
 * Объединение персон (spec/PATIENT-MERGE.md, раздел 13.2).
 * `php yii patient-merge/preflight [--csv=файл]` — проверочный отчёт: только чтение, запускать на копии рабочей базы клиники.
 * CSV: итог, основание, подробно и о каждой персоне — id, ФИО, дата, пол, карточки «подразделение: MOID», тестовый.
 */
class PatientMergeController extends Controller
{
    /** @var string путь к CSV с парами (необязательно) */
    public $csv = '';

    public function options($actionID)
    {
        return array_merge(parent::options($actionID), ['csv']);
    }

    public function actionPreflight(): int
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
        foreach ((new Query())->select(['patient_id', 'branch_id', 'moid', 'branch_moid', 'fullname', 'dob', 'sex', 'is_test'])->from('{{%patient_mis_card}}')->each(5000) as $c) {
            $pid = (int) $c['patient_id'];
            if (!isset($patients[$pid])) {
                continue;
            }
            $cards[$pid][] = $c;
            if ((string) $c['moid'] !== '') {
                $cardOwnerByMoid[(string) $c['moid']][$pid] = true;
            }
        }

        // 1. Пары по связи МИС: карточка ссылается (branch_moid) на MOID другой персоны или её карточки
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

        // 2. Возможные дубли только по данным (фамилия, первая буква имени, дата рождения): импорт сам их не объединяет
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
        foreach ($byKey as $k => $ids) {
            $ids = array_keys($ids);
            for ($i = 0, $n = count($ids); $i < $n; $i++) {
                for ($j = $i + 1; $j < $n; $j++) {
                    $pk = self::pairKey($ids[$i], $ids[$j]);
                    if (!isset($linked[$pk]) && PatientIdentityMatcher::canMergeCards($cards[$ids[$i]], $cards[$ids[$j]])) {
                        $dataOnly[$pk] = 'данные ' . $k;
                    }
                }
            }
        }

        $rows = [];
        $sum = ['merge' => 0, 'review' => 0, 'stop' => 0, 'data' => count($dataOnly)];
        $reasons = [];
        $distinct = 0;
        foreach ($linked as $pk => $why) {
            [$target, $source] = $this->order($pk, $patients);
            if (PatientDistinct::is($target, $source)) { // сотрудник отметил «разные люди» — импорт их не сводит
                $distinct++;
                continue;
            }
            if (!PatientIdentityMatcher::canMergeCards($cards[$source] ?? [], $cards[$target] ?? [])) {
                $rows[] = ['на проверку', $target, $source, $why, 'личность не подтверждена: ' . self::brief($cards[$target] ?? []) . ' / ' . self::brief($cards[$source] ?? [])];
                $sum['review']++;
                continue;
            }
            try {
                PatientMergeWorkflow::preflight($source, $target, $patients[$target]['moid']);
                $rows[] = ['объединится', $target, $source, $why, ''];
                $sum['merge']++;
            } catch (PatientMergeValidationException $e) {
                $rows[] = ['остановится', $target, $source, $why, $e->errorCode . ': ' . $e->getMessage()];
                $reasons[$e->errorCode] = ($reasons[$e->errorCode] ?? 0) + 1;
                $sum['stop']++;
            }
        }
        foreach ($dataOnly as $pk => $why) {
            [$target, $source] = $this->order($pk, $patients);
            if (PatientDistinct::is($target, $source)) {
                $sum['data']--;
                continue;
            }
            $rows[] = ['возможный дубль', $target, $source, $why, 'импорт не объединит: нет связи в МИС'];
        }

        foreach ($rows as $r) {
            if ($r[0] !== 'возможный дубль' || $this->csv === '') { // дубли по данным — в CSV, если он задан
                $test = $patients[$r[1]]['test'] || $patients[$r[2]]['test'] ? '  [тестовый]' : '';
                $this->stdout(sprintf("%-16s основная %d ← %d  %s  %s%s\n", $r[0], $r[1], $r[2], $r[3], $r[4], $test));
            }
        }
        $this->stdout(sprintf(
            "\nПерсон: %d. Пары по связи МИС: %d — объединится %d, на проверку %d, остановится %d, отмечены «разные люди» %d. Возможных дублей только по данным: %d.\n",
            count($patients), count($linked), $sum['merge'], $sum['review'], $sum['stop'], $distinct, $sum['data']
        ));
        foreach ($reasons as $code => $n) {
            $this->stdout("  остановит {$code}: {$n}\n");
        }
        if ($this->csv !== '') {
            $f = fopen($this->csv, 'wb');
            fwrite($f, "\xEF\xBB\xBF");
            $person = ['ФИО', 'дата рождения', 'пол', 'карточки (подразделение: MOID)', 'тестовый'];
            fputcsv($f, array_merge(['итог', 'основание', 'подробно', 'основная'], $person, ['исходная'], $person), ';');
            foreach ($rows as $r) {
                fputcsv($f, array_merge(
                    [$r[0], $r[3], $r[4], $r[1]],
                    self::personColumns($cards[$r[1]] ?? [], $patients[$r[1]]['test'], $branches),
                    [$r[2]],
                    self::personColumns($cards[$r[2]] ?? [], $patients[$r[2]]['test'], $branches)
                ), ';');
            }
            fclose($f);
            $this->stdout("CSV: {$this->csv}\n");
        }
        $this->stdout(sprintf("%.1f с\n", microtime(true) - $t));

        return ExitCode::OK;
    }

    /** @return array{0:int,1:int} [основная (создана раньше), исходная] */
    private function order(string $pk, array $patients): array
    {
        [$a, $b] = array_map('intval', explode('-', $pk));

        return [$patients[$a]['created_at'], $a] <= [$patients[$b]['created_at'], $b] ? [$a, $b] : [$b, $a];
    }

    private static function pairKey(int $a, int $b): string
    {
        return min($a, $b) . '-' . max($a, $b);
    }

    /** Колонки CSV о персоне: ФИО, дата, пол первой карточки; все карточки «подразделение: MOID»; тестовый (пациент или любая карточка). */
    private static function personColumns(array $cards, bool $test, array $branches): array
    {
        $c = $cards[0] ?? [];
        $list = [];
        foreach ($cards as $card) {
            $list[] = ($branches[$card['branch_id']] ?? ('#' . $card['branch_id'])) . ': ' . $card['moid'];
            $test = $test || (bool) $card['is_test'];
        }

        return [(string) ($c['fullname'] ?? ''), (string) ($c['dob'] ?? ''), (string) ($c['sex'] ?? ''), implode(', ', $list), $test ? 'да' : 'нет'];
    }

    private static function brief(array $cards): string
    {
        $c = $cards[0] ?? [];

        return trim(($c['fullname'] ?? '') . ' ' . ($c['dob'] ?? '') . ' ' . ($c['sex'] ?? ''));
    }
}
