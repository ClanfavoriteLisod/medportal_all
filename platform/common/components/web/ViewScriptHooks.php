<?php
// namespace common\components\web

declare(strict_types=1);

namespace common\components\web;

use Yii;
use yii\base\Component;

/**
 * Точки расширения ViewScript основы. Приложение наследует класс и подключает компонент `viewScriptHooks`
 * (common/config/project.php); без компонента данные скрипта не меняются.
 */
class ViewScriptHooks extends Component
{
    /** Компонент приложения или пустые точки расширения. */
    public static function current(): self
    {
        static $default;
        if (Yii::$app !== null && Yii::$app->has('viewScriptHooks')) {
            return Yii::$app->get('viewScriptHooks');
        }

        return $default ??= new self();
    }

    /**
     * Данные для скрипта (`window.pageConfig[<имя>]`) перед выводом: приложение может их дополнить, например переводами.
     *
     * @param string $path   файл скрипта
     * @param array  $config данные, переданные во ViewScript::js()
     */
    public function scriptConfig(string $path, array $config): array
    {
        return $config;
    }
}
