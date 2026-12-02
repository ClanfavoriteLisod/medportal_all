<?php

namespace console\controllers;

use InvalidArgumentException;
use Yii;
use yii\console\Controller;
use yii\console\ExitCode;

/**
 * Системные настройки из консоли (раздел 12 ТЗ).
 *
 *   php yii settings/list
 *   php yii settings/get pacs.download_timeout_min
 *   php yii settings/set pacs.download_timeout_min 45
 *   php yii settings/reset pacs.download_timeout_min
 */
class SettingsController extends Controller
{
    public function actionList(): int
    {
        $settings = Yii::$app->settings;
        foreach ($settings->definitions() as $name => $def) {
            $value = $settings->get($name);
            $shown = is_bool($value) ? ($value ? 'да' : 'нет') : (string) $value;
            $mark = $settings->isCustomized($name) ? '*' : ' ';
            $this->stdout(sprintf("%s %-36s %-12s %s\n", $mark, $name, $shown, $def['label']));
        }
        $this->stdout("\n* — значение изменено относительно умолчания\n");

        return ExitCode::OK;
    }

    public function actionGet(string $name): int
    {
        try {
            $value = Yii::$app->settings->get($name);
        } catch (InvalidArgumentException $e) {
            $this->stderr($e->getMessage() . "\n");

            return ExitCode::DATAERR;
        }
        $this->stdout((is_bool($value) ? ($value ? '1' : '0') : (string) $value) . "\n");

        return ExitCode::OK;
    }

    public function actionSet(string $name, string $value): int
    {
        try {
            Yii::$app->settings->set($name, $value);
        } catch (InvalidArgumentException $e) {
            $this->stderr($e->getMessage() . "\n");

            return ExitCode::DATAERR;
        }
        $this->stdout("Сохранено: {$name} = {$value}\n");

        return ExitCode::OK;
    }

    public function actionReset(string $name): int
    {
        try {
            Yii::$app->settings->reset($name);
        } catch (InvalidArgumentException $e) {
            $this->stderr($e->getMessage() . "\n");

            return ExitCode::DATAERR;
        }
        $this->stdout("Возвращено значение по умолчанию: {$name}\n");

        return ExitCode::OK;
    }
}
