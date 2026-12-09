<?php

declare(strict_types=1);

namespace common\components\sync;

/**
 * Включён ли модуль в клинике — один вызов для кода, который работает и в клинике, и на портале (у портала свой класс с тем же именем:
 * состояние приходит из клиники). В клинике — просто ModuleRegistry.
 */
final class ClinicModules
{
    public static function enabled(string $id): bool
    {
        return \common\modules\ModuleRegistry::isEnabled($id);
    }
}
