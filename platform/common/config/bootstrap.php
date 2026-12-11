<?php

declare(strict_types=1);

Yii::setAlias('@common', dirname(__DIR__));
Yii::setAlias('@frontend', dirname(dirname(__DIR__)) . '/frontend');
Yii::setAlias('@backend', dirname(dirname(__DIR__)) . '/backend');
Yii::setAlias('@console', dirname(dirname(__DIR__)) . '/console');
// Основа — composer-пакет medportal/core (репозиторий medportal-core): её собственные файлы (конфиги по умолчанию, словарь app,
// меню основы, JS админки, миграции) читаются через @core-pkg, файлы приложения — через @common/@backend/@console.
// На сервере пакет приходит в наборе (packages/medportal-core) и подключается composer в vendor/medportal/core.
Yii::setAlias('@core-pkg', dirname(dirname(__DIR__)) . '/vendor/medportal/core');
// Общий runtime в корне проекта (не @runtime приложения): его видят и консоль (воркеры), и веб-часть. Каталог данных — DataRoot.
Yii::setAlias('@core-runtime', dirname(dirname(__DIR__)) . '/runtime');
