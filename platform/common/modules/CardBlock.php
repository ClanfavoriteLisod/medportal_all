<?php
// namespace common\modules

declare(strict_types=1);

namespace common\modules;

use yii\web\View;

/**
 * Блок экрана, который приносит модуль (вкладка карточки, раздел страницы): объявляется в AppModule::blocks(),
 * экран собирает блоки включённых модулей по порядку (ModuleRegistry::blocks) и показывает те, что видны и разрешены.
 * $ctx — данные экрана (например, карточка пациента), общие для всех его блоков.
 */
interface CardBlock
{
    /** Подпись вкладки. */
    public function label(): string;

    /** Действие интерфейса, право которого нужно блоку (`document/file` → `document.view`); null — без своего права. */
    public function route(): ?string;

    /** Показывать ли блок этому экрану (настройки, данные): права уже проверены по route(). */
    public function visible(object $ctx): bool;

    /** Счётчик на вкладке: [текст, тон bootstrap] или null. */
    public function badge(object $ctx): ?array;

    /** Разметка блока. */
    public function render(View $view, object $ctx): string;
}
