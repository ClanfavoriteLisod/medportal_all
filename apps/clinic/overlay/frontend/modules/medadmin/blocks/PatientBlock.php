<?php
// namespace frontend\modules\medadmin\blocks

declare(strict_types=1);

namespace frontend\modules\medadmin\blocks;

use common\modules\CardBlock;
use frontend\modules\medadmin\components\PatientCard;
use yii\web\View;

/**
 * Основа вкладок карточки пациента (экран `medadmin.patient`): данные — PatientCard, разметка — части views/patient/_*.php.
 * Какие вкладки есть, решают модули (AppModule::blocks()) и права (route() → право действия).
 */
abstract class PatientBlock implements CardBlock
{
    public function route(): ?string
    {
        return null;
    }

    public function visible(object $ctx): bool
    {
        return true;
    }

    public function badge(object $ctx): ?array
    {
        return null;
    }

    /** Число на вкладке (0 — без значка). */
    protected static function count(int $n): ?array
    {
        return $n !== 0 ? [(string) $n, 'light border'] : null;
    }

    /** Часть карточки views/patient/<имя>.php. */
    protected static function part(View $view, string $name, array $params): string
    {
        return $view->render('@frontend/modules/medadmin/views/patient/' . $name, $params);
    }

    /** @param PatientCard $ctx */
    abstract public function render(View $view, object $ctx): string;
}
