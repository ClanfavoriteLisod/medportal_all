<?php
// namespace common\components\web

declare(strict_types=1);

namespace common\components\web;

use common\components\i18n\PortalLang;

/**
 * Переводы для JS (компонент `viewScriptHooks`, common/config/project.php клиники и портала).
 * Тексты для пациента в JS пишутся как `pt('Русский ключ')`: переводы ключей, найденных в файле, приходят в `cfg.i18n` (словарь `portal`);
 * в кабинете мед.администратора — `mt('Русский ключ')` (словарь `medadmin`).
 */
class ScriptI18nHooks extends ViewScriptHooks
{
    public function scriptConfig(string $path, array $config): array
    {
        $source = (string) file_get_contents($path);
        $dict = PortalLang::dictFor(PortalLang::scriptKeys($source, 'pt'))
            + PortalLang::dictFor(PortalLang::scriptKeys($source, 'mt'), 'medadmin');
        if ($dict !== []) { // скрипт берёт тексты через pt('Ключ') (словарь портала) или mt('Ключ') (словарь кабинета): переводы на язык запроса идут в config.i18n
            $config['i18n'] = $dict;
        }

        return $config;
    }
}
