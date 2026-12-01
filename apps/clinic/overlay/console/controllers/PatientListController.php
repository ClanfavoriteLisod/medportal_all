<?php

namespace console\controllers;

use common\components\patient\PatientListBuilder;
use yii\console\Controller;
use yii\console\ExitCode;

/**
 * Список пациентов для /patients.json: `php yii patient-list/build` строит файл заранее (cron, например раз в 30 минут),
 * чтобы первый запрос после истечения часа не ждал построения. Без --force пересобирает, только если файл устарел.
 */
class PatientListController extends Controller
{
    /** @var bool пересобрать, даже если файл свежий */
    public $force = false;

    public function options($actionID)
    {
        return array_merge(parent::options($actionID), ['force']);
    }

    public function actionBuild(): int
    {
        $t = microtime(true);
        $ok = PatientListBuilder::ensure((bool) $this->force);
        $f = PatientListBuilder::path();
        $this->stdout(($ok ? 'Готово' : 'Не удалось') . sprintf(": %s, %.1f МБ, gzip %.1f МБ, %.1f с\n", $f, is_file($f) ? filesize($f) / 1048576 : 0, is_file($f . '.gz') ? filesize($f . '.gz') / 1048576 : 0, microtime(true) - $t));

        return $ok ? ExitCode::OK : ExitCode::UNSPECIFIED_ERROR;
    }
}
