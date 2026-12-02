<?php

namespace console\controllers;

use common\components\email\EmailSender;
use common\components\i18n\PortalLang;
use Yii;
use yii\console\Controller;
use yii\console\ExitCode;

/**
 * Email-уведомления пациентам.
 *
 *   php yii email/test user@example.com   # тестовое письмо (игнорирует выключатели): показывает отправителя и режим почты
 *   php yii email/status                  # очередь писем и настройки
 * Постоянная отправка: systemctl enable --now medportal-worker@notification-sender
 */
class EmailController extends Controller
{
    public function actionTest(string $to): int
    {
        $this->stdout('Отправитель: ' . (\common\components\mail\MailAccounts::sender('email.sender', 'notify.mail_account') ?: '—') . ', почта: ' . \common\components\mail\MailAccounts::source() . "\n");
        $r = EmailSender::send($to, PortalLang::t('Тест письма из клиники', [], PortalLang::DEFAULT), PortalLang::t('Это тестовое письмо из медицинского портала.', [], PortalLang::DEFAULT), PortalLang::DEFAULT);
        if (!$r['ok']) {
            $this->stderr('Ошибка: ' . $r['error'] . "\n");

            return ExitCode::UNSPECIFIED_ERROR;
        }
        $this->stdout($r['fileTransport'] ? "ВНИМАНИЕ: почта настроена на запись в файл (useFileTransport=true): письмо лежит в runtime/mail и наружу НЕ отправлено. Настройте ящик: backend → Модули → Почта.\n" : "Письмо передано почтовому серверу.\n");

        return ExitCode::OK;
    }

    public function actionStatus(): int
    {
        $s = Yii::$app->settings;
        $this->stdout(sprintf("Email: %s; отправитель %s\n", $s->get('email.enabled') ? 'ВКЛЮЧЕНЫ' : 'выключены (глобально)', \common\components\mail\MailAccounts::sender('email.sender', 'notify.mail_account') ?: '—'));
        foreach (['queued' => 'в очереди', 'sent' => 'отправлено', 'failed' => 'не удалось'] as $st => $label) {
            $this->stdout(sprintf("  %-12s %d\n", $label, (int) Yii::$app->db->createCommand("SELECT COUNT(*) FROM {{%notification}} WHERE channel = 'email' AND status = :s", [':s' => $st])->queryScalar()));
        }

        return ExitCode::OK;
    }
}
