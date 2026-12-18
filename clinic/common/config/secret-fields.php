<?php

declare(strict_types=1);

/**
 * Секреты приложения, которые backend может показать кнопкой «Показать» (SecretField → SecretController основы):
 * ключ => [модель, столбцы]. Основа сама знает свои (почтовые ящики, доступы хранилищ).
 */
return [
    'pacs' => [\Medportal\Pacs\Models\PacsServer::class, ['password', 'web_password', 'web_token']],
    'branch' => [\common\models\Branch::class, ['mis_password']],
    'portal' => [\Medportal\PortalLink\Models\PortalServer::class, ['secret']],
];
