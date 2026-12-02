<?php

declare(strict_types=1);

/**
 * Секреты приложения, которые backend может показать кнопкой «Показать» (SecretField → SecretController основы):
 * ключ => [модель, столбцы]. Основа сама знает свои (почтовые ящики).
 */
return [
    'pacs' => [\common\models\PacsServer::class, ['password', 'web_password', 'web_token']],
    'branch' => [\common\models\Branch::class, ['mis_password']],
    'storage' => [\common\models\StorageProfile::class, ['secret', 'portal_secret']],
    'portal' => [\common\models\PortalServer::class, ['secret']],
];
