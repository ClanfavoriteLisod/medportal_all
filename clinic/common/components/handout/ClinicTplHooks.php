<?php

declare(strict_types=1);

namespace common\components\handout;

use common\components\handout\tpl\TplHooks;
use common\components\portal\Branding;

/** Конструктору документов (пакет medportal/templates) — логотип портала и лист клиники (шапка с контактами, низ листа) для предпросмотра. */
final class ClinicTplHooks extends TplHooks
{
    public function logo(): ?array
    {
        return Branding::logo();
    }

    public function draft(array $pages, string $foot, string $css, string $lang): string
    {
        return HandoutPage::draft($pages, $foot, $css, $lang, false);
    }
}
