<?php

declare(strict_types=1);

Yii::setAlias('@common', dirname(__DIR__));
Yii::setAlias('@frontend', dirname(dirname(__DIR__)) . '/frontend');
Yii::setAlias('@backend', dirname(dirname(__DIR__)) . '/backend');
Yii::setAlias('@console', dirname(dirname(__DIR__)) . '/console');
// Общий runtime в корне проекта (не @runtime приложения): его видят и консоль (воркеры), и веб-часть. Каталог данных — DataRoot.
Yii::setAlias('@core-runtime', dirname(dirname(__DIR__)) . '/runtime');
