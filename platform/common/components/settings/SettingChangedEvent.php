<?php

declare(strict_types=1);

namespace common\components\settings;

use yii\base\Event;

/** Значение настройки изменилось (SettingsService::EVENT_CHANGED): set() или reset(). */
final class SettingChangedEvent extends Event
{
    /** @var string ключ настройки */
    public string $setting = '';
}
