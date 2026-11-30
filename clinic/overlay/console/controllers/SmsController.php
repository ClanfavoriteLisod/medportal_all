<?php

namespace console\controllers;

use common\components\i18n\PortalLang;
use common\components\sms\SmsAddress;
use common\components\sms\SmsSender;
use Yii;
use yii\console\Controller;
use yii\console\ExitCode;

/**
 * SMS через email-шлюз брокера (ТЗ А-10, А-18).
 *
 *   php yii sms/test +380501234567   # тестовое SMS на номер (игнорирует выключатели): показывает адрес шлюза и режим почты
 *   php yii sms/status               # очередь SMS и настройки
 * Постоянная отправка: systemctl enable --now medportal-worker@notification-sender (SMS отправляет только клиника: на портале фоновых процессов нет)
 */
class SmsController extends Controller
{
    public function actionTest(string $phone): int
    {
        $s = Yii::$app->settings;
        $this->stdout(sprintf("Шлюз: %s, отправитель: %s, вид номера: %s\n", $s->get('sms.gateway_domain') ?: '—', $s->get('sms.sender') ?: '—', $s->get('sms.phone_format')));
        $this->stdout('Почта SMS: ' . (SmsSender::hasOwnMailer() ? 'отдельный компонент smsMailer' : 'общий mailer (компонент smsMailer не настроен)') . "\n");
        $r = SmsSender::send($phone, PortalLang::t('Тест SMS из клиники.', [], PortalLang::DEFAULT));
        $this->stdout('Адрес письма: ' . ($r['address'] ?? '—') . "\n");
        if (!$r['ok']) {
            $this->stderr('Ошибка: ' . $r['error'] . "\n");

            return ExitCode::UNSPECIFIED_ERROR;
        }
        $this->stdout($r['fileTransport'] ? "ВНИМАНИЕ: почта настроена на запись в файл (useFileTransport=true): письмо лежит в runtime/mail и наружу НЕ отправлено. Настройте SMTP в main-components.php.\n" : "Письмо передано почтовому серверу.\n");

        return ExitCode::OK;
    }

    public function actionStatus(): int
    {
        $s = Yii::$app->settings;
        $this->stdout(sprintf("SMS: %s; шлюз %s; отправитель %s; почта: %s\n", $s->get('sms.enabled') ? 'ВКЛЮЧЕНЫ' : 'выключены (глобально)', $s->get('sms.gateway_domain') ?: '—', $s->get('sms.sender') ?: '—', SmsSender::hasOwnMailer() ? 'smsMailer' : 'общий mailer'));
        foreach (['queued' => 'в очереди', 'sent' => 'отправлено', 'failed' => 'не удалось'] as $st => $label) {
            $this->stdout(sprintf("  %-12s %d\n", $label, (int) Yii::$app->db->createCommand("SELECT COUNT(*) FROM {{%notification}} WHERE channel = 'sms' AND status = :s", [':s' => $st])->queryScalar()));
        }
        $this->stdout('  Пример адреса для +380501234567: ' . (SmsAddress::build('+380501234567', (string) $s->get('sms.gateway_domain'), (string) $s->get('sms.phone_format')) ?? '— (задайте sms.gateway_domain)') . "\n");

        return ExitCode::OK;
    }
}
