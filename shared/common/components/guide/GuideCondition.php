<?php
// namespace common\components\guide

declare(strict_types=1);

namespace common\components\guide;

/**
 * Условие для блока инструкции (точка `guide.condition`, ModuleRegistry::extensions; ключ — метка в тексте): `[[video]] … [[/video]]`
 * показывается, только если active(). Работает и в клинике, и на портале: о модулях клиники спрашивать ClinicModules.
 */
interface GuideCondition
{
    public const POINT = 'guide.condition';

    /** Что значит метка (подсказка в backend): «модуль «Видео процедур» включён». */
    public function label(): string;

    /** Показывать блок. */
    public function active(): bool;
}
