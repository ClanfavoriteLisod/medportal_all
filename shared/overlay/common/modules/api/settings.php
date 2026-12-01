<?php
// namespace common\modules\api

declare(strict_types=1);

/**
 * Настройки модуля «API» (формат и поля — как в settings-schema.php; ключи прежние, значения в БД не переносились).
 * Схему всех настроек собирает ModuleRegistry::settingsSchema().
 */
return [
    'api.cors_origins' => ['group' => 'security', 'type' => 'string', 'default' => '', 'label' => 'API кабинетов (/api/v1): адреса сайтов, которым разрешены запросы из браузера', 'projects' => ['clinic'], 'help' => 'Адреса SPA-приложений мед.администратора и врача через запятую, например https://medadmin.clinic.local, https://doctor.clinic.local (без «/» в конце). Пусто — запросы из браузера с другого адреса запрещены. Вызовы не из браузера (скрипты, Postman) этой настройкой не ограничиваются: их защищает токен.'],
    'api.access_ttl_min' => ['group' => 'security', 'advanced' => true, 'type' => 'int', 'default' => 15, 'min' => 1, 'max' => 1440, 'label' => 'API кабинетов: срок жизни токена доступа, минут', 'projects' => ['clinic'], 'help' => 'Короткий токен, который приложение передаёт в каждом запросе. По истечении оно меняет его по refresh-токену (/api/v1/auth/refresh), повторный ввод пароля не нужен.'],
    'api.refresh_ttl_days' => ['group' => 'security', 'advanced' => true, 'type' => 'int', 'default' => 14, 'min' => 1, 'max' => 365, 'label' => 'API кабинетов: срок жизни refresh-токена, дней', 'projects' => ['clinic'], 'help' => 'Сколько дней сотрудник может не входить заново, если пользуется приложением. Каждое обновление выдаёт новый refresh-токен и отзывает старый; без активности дольше срока нужен новый вход.'],
    'api.sso_enabled' => ['group' => 'security', 'type' => 'bool', 'default' => false, 'label' => 'API кабинетов: вход без пароля через домен (SSO) для SPA', 'projects' => ['clinic'], 'help' => 'Включает адреса /api/v1/auth/sso и /api/v1/auth/exchange. Нужны вход через домен на сайте (Kerberos, компонент ldap с ssoEnabled) и Apache-блок для /api/v1/auth/sso (docs/API-SSO.md). Адрес SPA должен быть в api.cors_origins.'],
    'api.sso_refresh_ttl_days' => ['group' => 'security', 'advanced' => true, 'type' => 'int', 'default' => 7, 'min' => 1, 'max' => 365, 'label' => 'API кабинетов: срок refresh-токена при входе через домен, дней', 'projects' => ['clinic'], 'help' => 'После этого срока без активности SPA заново проходит проверку Kerberos (сотрудник этого не замечает). Короче обычного срока, потому что пароль при таком входе не проверяется.'],
];
