<?php
// namespace common\components\handout\tpl

declare(strict_types=1);

namespace common\components\handout\tpl;

/**
 * Документ, готовый вид которого хранится ещё где-то (инструкция — на портале): publish() вызывается после каждого сохранения документа,
 * типа блока или оформления (Tpl), чтобы копия не отставала.
 */
interface TplPublisher
{
    public function publish(): void;
}
