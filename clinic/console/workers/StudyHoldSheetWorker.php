<?php

declare(strict_types=1);

namespace console\workers;

use common\components\hold\StudyHoldSheetCheck;
use Medportal\Core\Worker\BaseWorker;

/**
 * study-hold-sheet — таблица врачей Google Sheets → разрешения на выдачу (модуль study_hold, spec/STUDY-HOLD.md).
 * Таблицу читает раз в study_hold.poll_sec и только пока есть задачи на шаге «Ожидание разрешения»; иначе к Google не обращается.
 */
class StudyHoldSheetWorker extends BaseWorker
{
    public $defaultInterval = 90;

    public function tick(): void
    {
        $r = StudyHoldSheetCheck::run();
        if ($r['error'] !== null) {
            fwrite(STDERR, sprintf("[%s] таблица врачей: %s\n", date('c'), $r['error']));
        } elseif ($r['allowed'] + $r['mismatch'] + $r['unchecked'] > 0) {
            fwrite(STDOUT, sprintf("[%s] таблица врачей: строк %d, разрешено %d, ФИО не совпало %d, галочку сняли %d\n", date('c'), $r['rows'], $r['allowed'], $r['mismatch'], $r['unchecked']));
        }
    }
}
