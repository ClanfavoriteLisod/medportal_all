<?php

declare(strict_types=1);

namespace common\modules;

/** Модуль включён или выключен в backend или консолью (ModuleRegistry::EVENT_CHANGED). */
final class ModuleChangedEvent extends \yii\base\Event
{
    public string $module = '';

    public bool $enabled = false;
}
