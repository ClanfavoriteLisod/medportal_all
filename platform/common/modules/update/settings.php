<?php
// namespace common\modules\update

declare(strict_types=1);

/** Настройки модуля «Обновление» (spec/BACKUP-UPDATE.md, 3.1). Откуда брать версии — в коде (params update.*), ключ на чтение — секрет update.token. */
return [
    'update.allowed' => ['local' => true, 'group' => 'update', 'type' => 'string', 'default' => 'v*, main', 'label' => 'Какие версии можно ставить на этой установке', 'projects' => ['clinic', 'portal'], 'help' => 'Шаблоны через запятую: v* — релизы по тегам, main — последняя сборка ветки main, dev, max/* … На prod — теги и main; на dev можно *. Остальные версии в списке видны, но «Установить» недоступно.'],
];
