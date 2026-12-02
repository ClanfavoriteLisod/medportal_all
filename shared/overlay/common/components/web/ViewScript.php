<?php

namespace common\components\web;

use Yii;
use yii\helpers\Json;
use yii\web\View;

/**
 * Подключение JS и CSS страницы из отдельных файлов вместо кода внутри view.
 *
 * Файлы лежат рядом с модулем (`.../assets/js/<имя>.js`, `.../assets/css/<имя>.css`) и публикуются штатным
 * assetManager (адрес получает метку изменения файла, поэтому браузер не держит старую версию).
 * Если публикация невозможна (каталог web/assets недоступен для записи), содержимое выводится прямо в страницу —
 * страница работает так же, как и раньше.
 *
 * Данные из PHP (адреса, идентификаторы, настройки) в скрипт передаются не подстановкой в текст, а параметром
 * `$config`: он доступен в файле как `window.pageConfig['<имя файла без расширения>']`:
 *
 *     // view
 *     ViewScript::js($this, '@frontend/modules/medadmin/assets/js/patient-view.js', ['pid' => $id]);
 *     // patient-view.js
 *     var cfg = (window.pageConfig || {})['patient-view'] || {};
 *
 * Тексты для пациента в JS пишутся как `pt('Русский ключ')`: переводы ключей, найденных в файле, приходят в `cfg.i18n` (словарь `portal`);
 * в кабинете мед.администратора — `mt('Русский ключ')` (словарь `medadmin`).
 *
 * Перекрывает ViewScript основы (platform/common/components/web/ViewScript.php): то же самое + переводы для JS. Правки общей части — в оба файла.
 */
final class ViewScript
{
    /**
     * Подключает JS-файл.
     *
     * @param View   $view     страница (`$this` во view)
     * @param string $alias    путь с алиасом, например `@frontend/modules/medadmin/assets/js/patient-view.js`
     * @param array  $config   данные для скрипта (становятся `window.pageConfig[<имя>]`); пустой массив — не передаются
     * @param int    $position место вывода (по умолчанию — перед `</body>`)
     */
    public static function js(View $view, string $alias, array $config = [], int $position = View::POS_END): void
    {
        $path = self::path($alias);
        $name = pathinfo($path, PATHINFO_FILENAME);
        $source = (string) file_get_contents($path);
        $dict = \common\components\i18n\PortalLang::dictFor(\common\components\i18n\PortalLang::scriptKeys($source, 'pt'))
            + \common\components\i18n\PortalLang::dictFor(\common\components\i18n\PortalLang::scriptKeys($source, 'mt'), 'medadmin');
        if ($dict !== []) { // скрипт берёт тексты через pt('Ключ') (словарь портала) или mt('Ключ') (словарь кабинета): переводы на язык запроса идут в config.i18n
            $config['i18n'] = $dict;
        }
        if ($config !== []) {
            $view->registerJs(
                'window.pageConfig = window.pageConfig || {}; window.pageConfig[' . Json::htmlEncode($name) . '] = ' . Json::htmlEncode($config) . ';',
                View::POS_HEAD,
                'cfg-' . $name
            );
        }
        $url = self::publish($path);
        if ($url !== null) {
            $view->registerJsFile($url, ['position' => $position]);

            return;
        }
        $view->registerJs((string) file_get_contents($path), $position, 'js-' . $name);
    }

    /**
     * Подключает CSS-файл.
     *
     * @param View   $view  страница
     * @param string $alias путь с алиасом, например `@backend/assets/css/worker-status.css`
     */
    public static function css(View $view, string $alias): void
    {
        $path = self::path($alias);
        $url = self::publish($path);
        if ($url !== null) {
            $view->registerCssFile($url);

            return;
        }
        $view->registerCss((string) file_get_contents($path), [], 'css-' . pathinfo($path, PATHINFO_FILENAME));
    }

    /** Реальный путь файла; отсутствие файла — явная ошибка, а не молчаливо пустая страница. */
    private static function path(string $alias): string
    {
        $path = Yii::getAlias($alias);
        if (!is_file($path)) {
            throw new \yii\base\InvalidConfigException('Файл страницы не найден: ' . $alias);
        }

        return $path;
    }

    /** Публикует файл и возвращает адрес с меткой изменения; `null`, если публикация не удалась. */
    private static function publish(string $path): ?string
    {
        try {
            [, $url] = Yii::$app->assetManager->publish($path);

            return $url . '?v=' . filemtime($path);
        } catch (\Throwable $e) {
            Yii::warning('Не удалось опубликовать ' . $path . ': ' . $e->getMessage(), __METHOD__);

            return null;
        }
    }
}
