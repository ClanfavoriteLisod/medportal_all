<?php

// Локальные (не для git) настройки окружения: init копирует этот шаблон в common/config/main-components.php.
// Вход через домен (LDAP, Kerberos SSO) и почта (SMTP) настраиваются в backend: Система → Модули → «AD / LDAP» и «Почта»
// (пароли — зашифрованы в БД); компоненты ldap и mailer собирают LdapConfig и MailConfig. Секретов здесь нет.
// Почта ниже — запасная: письма пишутся в runtime/mail, пока в backend не заведён ящик.
return [
    'bootstrap' => [
        \Medportal\Core\Mail\MailerBootstrap::class,
    ],
    'components' => [
        'formatter' => [
            'dateFormat' => 'php:d-m-Y',
            'locale' => 'uk-UA', //your language locale
            'timeZone' => 'Europe/Kyiv',
            'defaultTimeZone' => 'Europe/Kyiv',
        ],
        'mailer' => \yii\mail\MailerInterface::class,
    ],
    'container' => [
        'singletons' => [
            \yii\mail\MailerInterface::class => [
                'class' => \yii\symfonymailer\Mailer::class,
                'viewPath' => '@common/mail',
                // send all mails to a file by default.
                'useFileTransport' => true,
                // You have to set
                //
                // 'useFileTransport' => false,
                //
                // and configure a transport for the mailer to send real emails.
                //
                // SMTP server example:
                //    'transport' => [
                //        'scheme' => 'smtps',
                //        'host' => '',
                //        'username' => '',
                //        'password' => '',
                //        'port' => 465,
                //        'dsn' => 'native://default',
                //    ],
                //
                // DSN example:
                //    'transport' => [
                //        'dsn' => 'smtp://user:pass@smtp.example.com:25',
                //    ],
                //
                // See: https://symfony.com/doc/current/mailer.html#using-built-in-transports
                // Or if you use a 3rd party service, see:
                // https://symfony.com/doc/current/mailer.html#using-a-3rd-party-transport
            ],
        ],
    ],
];
