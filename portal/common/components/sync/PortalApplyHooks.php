<?php
// namespace common\components\sync

declare(strict_types=1);

namespace common\components\sync;

use Medportal\PortalLink\Sync\Hooks;

/**
 * Связь с клиникой — что знает только портал (компонент `portalLinkHooks`, common/config/project.php; пакет medportal/portal-link):
 * принятая команда клиники применяется к данным портала (CommandApplier).
 */
final class PortalApplyHooks extends Hooks
{
    public function apply(array $envelope): string
    {
        return (new CommandApplier())->apply($envelope);
    }
}
