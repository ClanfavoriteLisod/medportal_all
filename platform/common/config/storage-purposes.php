<?php
// namespace common\config

declare(strict_types=1);

/**
 * Назначения хранилищ (backend → Хранилища → «Назначения»): для чего какое хранилище. Приложение перекрывает этот файл своим (тот же путь);
 * формат — common/components/storage/StoragePurposes.php. Код получает хранилище так: StorageRegistry::for('main').
 */
return [
    'main' => ['label' => 'Основное хранилище', 'hint' => 'Сюда приложение выгружает новые файлы.', 'mode' => 'write'],
];
