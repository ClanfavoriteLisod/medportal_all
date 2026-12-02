<?php
// namespace common\modules\ldap

declare(strict_types=1);

/**
 * Настройки модуля «AD / LDAP»: подключение к каталогу и вход сотрудников. Из них собирается компонент `ldap` Core
 * (common\components\ldap\LdapConfig), когда ldap.source = db. Пароль служебной учётки — не здесь, а зашифрованным
 * в system_secret (страница модуля). Группы каталога → роли — в «Группах доступа».
 * Схему всех настроек собирает ModuleRegistry::settingsSchema().
 */
return [
    'ldap.source' => ['group' => 'ldap', 'type' => 'enum', 'default' => 'file', 'label' => 'Откуда брать настройки входа через домен', 'projects' => ['clinic'], 'options' => ['file' => 'из файла конфигурации сервера (как раньше)', 'db' => 'с этой страницы'], 'help' => 'Переключайте на «с этой страницы», когда настройки ниже заполнены и «Проверить» прошла успешно. В режиме «из файла» группы доступа всё равно добавляются к groupRoleMap файла.'],
    'ldap.enabled' => ['group' => 'ldap', 'type' => 'bool', 'default' => false, 'label' => 'Вход через домен включён', 'projects' => ['clinic'], 'help' => 'Выключено — вход только локальный (admin и локальные учётки входят всегда).'],
    'ldap.host' => ['group' => 'ldap', 'type' => 'string', 'default' => '', 'label' => 'Сервер каталога', 'projects' => ['clinic'], 'help' => 'ldap://dc1.example.local, ldaps://dc1.example.local или просто имя (тогда ldap://).'],
    'ldap.port' => ['group' => 'ldap', 'type' => 'int', 'default' => 0, 'min' => 0, 'max' => 65535, 'label' => 'Порт (0 — по умолчанию)', 'projects' => ['clinic'], 'advanced' => true],
    'ldap.start_tls' => ['group' => 'ldap', 'type' => 'bool', 'default' => false, 'label' => 'StartTLS', 'projects' => ['clinic'], 'advanced' => true],
    'ldap.verify_certificate' => ['group' => 'ldap', 'type' => 'bool', 'default' => true, 'label' => 'Проверять сертификат сервера', 'projects' => ['clinic'], 'advanced' => true, 'help' => 'Выключать только для отладки.'],
    'ldap.ca_cert_file' => ['group' => 'ldap', 'type' => 'string', 'default' => '', 'label' => 'Файл корневого сертификата (внутренний CA)', 'projects' => ['clinic'], 'advanced' => true],
    'ldap.base_dn' => ['group' => 'ldap', 'type' => 'string', 'default' => '', 'label' => 'База поиска (baseDn)', 'projects' => ['clinic'], 'help' => 'Например DC=example,DC=local.'],
    'ldap.bind_dn' => ['group' => 'ldap', 'type' => 'string', 'default' => '', 'label' => 'Служебная учётка (bindDn)', 'projects' => ['clinic'], 'help' => 'Полный DN учётки, которой ищутся пользователи и группы. Пусто — анонимно. Пароль — в блоке «Пароль служебной учётки».'],
    'ldap.user_filter' => ['group' => 'ldap', 'type' => 'string', 'default' => '(&(objectClass=user)(sAMAccountName={username}))', 'label' => 'Фильтр поиска пользователя', 'projects' => ['clinic'], 'advanced' => true, 'help' => '{username} подставляется с экранированием. Для OpenLDAP: (&(objectClass=inetOrgPerson)(uid={username})).'],
    'ldap.username_attribute' => ['group' => 'ldap', 'type' => 'string', 'default' => 'sAMAccountName', 'label' => 'Атрибут с логином', 'projects' => ['clinic'], 'advanced' => true],
    'ldap.full_name_attribute' => ['group' => 'ldap', 'type' => 'string', 'default' => 'displayName', 'label' => 'Атрибут с ФИО', 'projects' => ['clinic'], 'advanced' => true, 'help' => 'Пусто — ФИО из каталога не заполняется.'],
    'ldap.group_attribute' => ['group' => 'ldap', 'type' => 'string', 'default' => 'memberOf', 'label' => 'Атрибут с группами', 'projects' => ['clinic'], 'advanced' => true],
    'ldap.mail_attribute' => ['group' => 'ldap', 'type' => 'string', 'default' => 'mail', 'label' => 'Атрибут LDAP с почтой сотрудника', 'projects' => ['clinic'], 'help' => 'Откуда берётся почта для уведомлений: при входе, в ldap-sync/import и раз в сутки воркером staff-notifier. В Active Directory это mail.'],
    'ldap.nested_groups' => ['group' => 'ldap', 'type' => 'bool', 'default' => false, 'label' => 'Учитывать вложенные группы (AD)', 'projects' => ['clinic'], 'help' => 'Только для групп доступа, заданных полным DN.'],
    'ldap.auto_create' => ['group' => 'ldap', 'type' => 'bool', 'default' => false, 'label' => 'Создавать учётку при первом входе', 'projects' => ['clinic']],
    'ldap.default_role' => ['group' => 'ldap', 'type' => 'string', 'default' => '', 'label' => 'Роль новому пользователю без подходящих групп', 'projects' => ['clinic'], 'advanced' => true, 'help' => 'Только при создании учётки. Пусто — без роли.'],
    'ldap.timeout' => ['group' => 'ldap', 'type' => 'int', 'default' => 5, 'min' => 1, 'max' => 60, 'label' => 'Таймаут подключения, секунд', 'projects' => ['clinic'], 'advanced' => true],
    'ldap.sso_enabled' => ['group' => 'sso', 'type' => 'bool', 'default' => false, 'label' => 'Вход без пароля (Kerberos SSO)', 'projects' => ['clinic'], 'help' => 'Имя пользователя передаёт веб-сервер (Apache mod_auth_gssapi на адресе site/sso). Настройка Apache и keytab — docs/KERBEROS-SSO.md.'],
    'ldap.sso_auto' => ['group' => 'sso', 'type' => 'bool', 'default' => false, 'label' => 'Пробовать вход без пароля сразу, без кнопки', 'projects' => ['clinic']],
    'ldap.sso_server_variable' => ['group' => 'sso', 'type' => 'string', 'default' => 'REMOTE_USER', 'label' => 'Переменная сервера с именем пользователя', 'projects' => ['clinic'], 'advanced' => true, 'help' => 'Не HTTP_*: заголовок подделывает клиент.'],
];
