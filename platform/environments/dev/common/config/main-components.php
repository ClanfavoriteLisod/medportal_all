<?php

// Локальные (не для git) настройки окружения. Секреты — только здесь.
return [
    'bootstrap' => [
        \common\bootstrap\MailerBootstrap::class,
    ],
    'components' => [
        'formatter' => [
            'dateFormat' => 'php:d-m-Y',
            'locale' => 'uk-UA', //your language locale
            'timeZone' => 'Europe/Kyiv',
            'defaultTimeZone' => 'Europe/Kyiv',
        ],
        'mailer' => \yii\mail\MailerInterface::class,
        'ldap' => [
            'class' => common\components\ldap\LdapAuthenticator::class,
            'enabled' => true,
            'host' => 'ldap://dc1.lissod.hospital',
            'baseDn' => 'DC=lissod,DC=hospital',
            'bindDn' => 'CN=krb internalweb,OU=SERVERS USERS,DC=lissod,DC=hospital',
            'bindPassword' => 'UserPass2026@',
            'groupRoleMap' => [
                'OU=Admins,DC=lissod,DC=hospital' => 'admin',
                'CN=G_IT,OU=IT,OU=Deputy Director general,OU=Managment,OU=Groups,DC=lissod,DC=hospital' => 'admin',
                'OU=IT,OU=Deputy director general,OU=Management,OU=LISSOD STRUCTURE,DC=lissod,DC=hospital' => 'admin'
            ],
            'autoCreate' => true,
            'ssoEnabled' => true,
            'ssoAuto' => true,   // необязательно: тогда без кнопки, сразу на SSO
        ],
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
