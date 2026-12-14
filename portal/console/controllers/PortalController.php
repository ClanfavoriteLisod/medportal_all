<?php

namespace console\controllers;

use common\models\Patient;
use common\models\Study;
use Yii;
use yii\console\Controller;
use yii\console\ExitCode;

/**
 * Связь клиника → портал (сторона портала).
 *
 *   php yii portal/clinic-key     # номер ключа и секрет для настройки клиники (backend клиники → Система → Портал)
 *   php yii portal/status         # сколько пациентов и исследований передано, команд принято
 */
class PortalController extends Controller
{
    public function actionClinicKey(): int
    {
        $keys = Yii::$app->params['clinicApi']['keys'] ?? [];
        if (!is_array($keys) || $keys === []) {
            $this->stderr("Ошибка: ключ клиники не создан: в common/config/params-local.php нет clinicApi.keys (его создаёт установщик; повторите ./install-patient-portal.sh --skip-core).\n");

            return ExitCode::CONFIG;
        }
        $this->stdout("Для клиники (backend → Система → Портал пациента):\n");
        foreach ($keys as $id => $secret) {
            $this->stdout(sprintf("  номер ключа: %s\n  секрет:      %s\n", $id, $secret));
        }
        $this->stdout("Секрет не пересылайте почтой и мессенджерами. Смена: добавьте второй ключ в clinicApi.keys, внесите его в клинике, затем уберите старый.\n");
        $ips = Yii::$app->params['clinicApi']['allowedIps'] ?? [];
        $this->stdout('Разрешённые адреса клиники: ' . ($ips ? implode(', ', $ips) : 'не ограничены (задайте clinicApi.allowedIps = [IP клиники])') . "\n");

        return ExitCode::OK;
    }

    public function actionStatus(): int
    {
        $this->stdout(sprintf("Пациентов: %d, исследований: %d (готово: %d, готовится: %d), принято команд: %d.\n",
            Patient::find()->count(), Study::find()->count(), Study::find()->where(['status' => 'ready'])->count(), Study::find()->where(['status' => 'preparing'])->count(),
            (int) Yii::$app->db->createCommand('SELECT COUNT(*) FROM {{%api_command}}')->queryScalar()));

        return ExitCode::OK;
    }
}
