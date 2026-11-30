<?php

namespace frontend\modules\patientapi;

use yii\base\Module as BaseModule;

/**
 * Внешний API пациентов для сторонних программ: поиск (GET /patients/search) и полный список (GET /patients.json).
 * Только чтение карточек из patient_mis_card, без сессий и форм. Доступ — ключ patient_api.token (пусто — открыто),
 * CORS для браузерных клиентов — настройка patient_api.cors_origin. Описание: docs/PATIENT-API.md.
 */
class Module extends BaseModule
{
    public $controllerNamespace = 'frontend\modules\patientapi\controllers';

    public $defaultRoute = 'search';
}
