<?php

namespace console\controllers;

use common\components\patient\PatientMergeCandidateFinder as Finder;
use yii\console\Controller;
use yii\console\ExitCode;

/**
 * Объединение персон (spec/PATIENT-MERGE.md, раздел 13.2).
 * `php yii patient-merge/preflight [--csv=файл]` — проверочный отчёт: только чтение. То же — страница кабинета «Проверка объединения».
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
        ['rows' => $rows, 'summary' => $s] = Finder::run();
        $labels = Finder::labels();
        foreach ($rows as $r) {
            if (!in_array($r['result'], Finder::DATA_ALL, true) || $this->csv === '') { // дубли по данным — в CSV, если он задан
                $test = $r['target']['test'] || $r['source']['test'] ? '  [тестовый]' : '';
                $detail = $r['code'] !== null ? $r['code'] . ': ' . $r['detail'] : '';
                $this->stdout(sprintf("%-16s основная %d ← %d  %s  %s%s\n", $labels[$r['result']], $r['target']['id'], $r['source']['id'], $r['why'], $detail, $test));
            }
        }
        $this->stdout(sprintf(
            "\nПерсон: %d. Пары по связи МИС: %d — объединится %d, на проверку %d, остановится %d, отмечены «разные люди» %d. Возможных дублей без связи: в одной МИС %d, между МИС %d, с тестовой карточкой %d.\n",
            $s['patients'], $s['linked'], $s[Finder::MERGE], $s[Finder::REVIEW], $s[Finder::STOP], $s['distinct'], $s[Finder::DATA_SAME], $s[Finder::DATA], $s[Finder::DATA_TEST]
        ));
        foreach ($s['reasons'] as $code => $n) {
            $this->stdout("  остановит {$code}: {$n}\n");
        }
        if ($this->csv !== '') {
            file_put_contents($this->csv, Finder::csv($rows));
            $this->stdout("CSV: {$this->csv}\n");
        }
        $this->stdout("{$s['seconds']} с\n");

        return ExitCode::OK;
    }
}
