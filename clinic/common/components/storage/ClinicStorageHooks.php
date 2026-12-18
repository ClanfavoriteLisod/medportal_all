<?php

declare(strict_types=1);

namespace common\components\storage;

use common\components\sync\PortalPublisher;
use Medportal\Storage\Hooks;

/**
 * Клиника: изменения хранилищ, доступов и назначений сразу уходят порталу (какие хранилища он читает и куда принимает отправки пациентов).
 * Компонент `storageHooks` (common/config/project.php).
 */
final class ClinicStorageHooks extends Hooks
{
    public function changed(?string $deletedCode = null): void
    {
        PortalPublisher::storages($deletedCode);
    }
}
