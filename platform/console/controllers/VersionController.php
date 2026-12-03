<?php

namespace console\controllers;

use common\components\BuildInfo;
use yii\console\Controller;
use yii\console\ExitCode;

/**
 * Какая сборка установлена (ветка, коммит, время сборки):
 *
 *   php yii version
 */
class VersionController extends Controller
{
    public function actionIndex(): int
    {
        $this->stdout(BuildInfo::details() . "\n");

        return ExitCode::OK;
    }
}
