<?php

declare(strict_types=1);

Yii::setAlias('@common', dirname(__DIR__));
Yii::setAlias('@frontend', dirname(dirname(__DIR__)) . '/frontend');
Yii::setAlias('@backend', dirname(dirname(__DIR__)) . '/backend');
Yii::setAlias('@console', dirname(dirname(__DIR__)) . '/console');
// Общий runtime в корне проекта (не @runtime приложения): его видят и консоль (воркеры), и веб-часть. Каталог данных — DataRoot.
// Код основы (будущий пакет medportal/core): его собственные файлы (конфиги по умолчанию, словарь app, меню основы, JS/CSS)
// читаются через @core-pkg, файлы приложения — через @common/@backend/@console. Пока основа в том же дереве — это корень проекта;
// после переноса в пакет — каталог пакета в vendor.
Yii::setAlias('@core-pkg', dirname(dirname(__DIR__)));
Yii::setAlias('@core-runtime', dirname(dirname(__DIR__)) . '/runtime');
