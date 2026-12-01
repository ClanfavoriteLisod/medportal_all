<?php

namespace backend\assets;

use yii\bootstrap5\BootstrapAsset;
use yii\bootstrap5\BootstrapPluginAsset;
use yii\web\AssetBundle;
use yii\web\YiiAsset;

/**
 * Главный пакет ресурсов backend. Bootstrap (CSS и JS) берётся из composer-пакета
 * (yii2-bootstrap5), а не с CDN — приложение работает и во внутренней сети
 * без выхода в интернет, а версии CSS и JS не расходятся.
 * Стили проекта — web/css/core-admin.css; подключаются после Bootstrap, поэтому
 * выигрывают каскад.
 */
class AppAsset extends AssetBundle
{
    public $basePath = '@webroot';
    public $baseUrl = '@web';
    public $css = [
        'css/core-admin.css',
    ];
    public $depends = [
        YiiAsset::class,
        BootstrapAsset::class,
        BootstrapPluginAsset::class,
    ];
}
