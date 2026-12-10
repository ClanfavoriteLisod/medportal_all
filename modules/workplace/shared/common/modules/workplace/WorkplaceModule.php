<?php
// namespace common\modules\workplace

declare(strict_types=1);

namespace common\modules\workplace;

use common\modules\AppModule;

/**
 * Рабочие места (spec/MODULES.md, раздел 5): экземпляры кабинета сотрудников, которые создаёт IT в backend → «Рабочие места».
 * У экземпляра свой адрес (`/<код>/…`), право `workplace.<код>` (выдаётся группам доступа), разделы меню и вкладки карточки из модулей.
 * Контроллеры и вьюхи — общие с кабинетом мед.администратора (frontend\modules\medadmin), подключаются под адресом экземпляра.
 */
final class WorkplaceModule extends AppModule
{
    public function id(): string
    {
        return 'workplace';
    }

    public function title(): string
    {
        return 'Рабочие места';
    }

    public function description(): string
    {
        return 'Кабинеты отделений: свой адрес, группы с доступом, разделы меню и вкладки карточки пациента';
    }

    public function requires(): array
    {
        return ['patient'];
    }

    public function tables(): array
    {
        return self::bySide(['clinic' => ['workplace']]);
    }

    public function listScopeLabel(string $scope): ?string
    {
        if (!preg_match('/^workplace:(\d+)$/', $scope, $m) || !class_exists(\common\models\Workplace::class)) {
            return null;
        }
        $w = \common\models\Workplace::findOne((int) $m[1]);

        return 'рабочее место «' . ($w->title ?? '#' . $m[1]) . '»';
    }
}
