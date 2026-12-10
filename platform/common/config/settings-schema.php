<?php
// namespace common\config

declare(strict_types=1);

/**
 * Описание системных настроек (раздел 12 ТЗ). Значение в БД (таблица setting) переопределяет 'default'.
 *
 * С 2026-12 настройки объявляют модули (spec/MODULES.md, раздел 2.4): common/modules/<id>/settings.php.
 * Этот файл только собирает их в одну схему — так его по-прежнему читают SettingsService и передача настроек порталу.
 * Менять и добавлять параметры — в settings.php своего модуля; ключ = «группа.имя», ключи прежние.
 *
 *   type     int | bool | string | text | enum
 *   default  значение по умолчанию (то, что записано в ТЗ; «предл.» — предложение, ещё не подтверждено)
 *   label    подпись в Backend
 *   projects где параметр используется: clinic и/или portal
 *   options  для enum: значение => подпись
 *   ref      требование ТЗ
 *   group    группа на странице настроек (список групп — settings-groups.php основы и app-settings-groups.php приложения); обязательна
 *   rows     для text: высота поля в строках (по умолчанию 10)
 *   advanced true — показывается свёрнутым в блоке «Дополнительно» своей группы
 *   module   модуль-владелец (добавляет ModuleRegistry)
 */
if (!class_exists(\common\modules\ModuleRegistry::class)) {
    // файл могут подключить до автозагрузчика Yii (require по пути): подключаем реестр и описания модулей напрямую
    spl_autoload_register(static function (string $class): void {
        if (str_starts_with($class, 'common\\modules\\')) {
            $file = dirname(__DIR__) . '/' . str_replace('\\', '/', substr($class, strlen('common\\'))) . '.php';
            if (is_file($file)) {
                require $file;
            }
        }
    });
}

return \common\modules\ModuleRegistry::settingsSchema();
