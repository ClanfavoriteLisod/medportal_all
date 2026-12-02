<?php
// namespace common\modules\access

declare(strict_types=1);

namespace common\modules\access;

use common\modules\AppModule;

/** Группы доступа: Роли = группы AD, права по действиям, личные права сотрудникам. */
final class AccessModule extends AppModule
{
    public function id(): string
    {
        return 'access';
    }

    public function title(): string
    {
        return 'Группы доступа';
    }

    public function description(): string
    {
        return 'Роли = группы AD, права по действиям, личные права сотрудникам';
    }

    public function canDisable(): bool
    {
        return false;
    }

    public function tables(): array
    {
        return ['access_group', 'access_group_dn', 'access_grant'];
    }
}
