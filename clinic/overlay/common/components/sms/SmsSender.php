<?php

declare(strict_types=1);

namespace common\components\sms;

use Yii;

/** Отправка одного SMS: письмо на адрес шлюза брокера (почтовый компонент ядра). */
final class SmsSender
{
    /** Название компонента почты для SMS: свой SMTP (шлюз брокера обычно на другом сервере и с другим доступом, чем почта для писем пациентам). */
    public const MAILER_COMPONENT = 'smsMailer';

    /** Почтовый компонент SMS: `smsMailer`, если он настроен (common/config/main-components.php → components), иначе общий `mailer`. */
    public static function mailer(): \yii\mail\MailerInterface
    {
        return Yii::$app->has(self::MAILER_COMPONENT) ? Yii::$app->get(self::MAILER_COMPONENT) : Yii::$app->mailer;
    }

    /** Свой ли у SMS почтовый компонент (для вывода в консоли и на странице воркеров). */
    public static function hasOwnMailer(): bool
    {
        return Yii::$app->has(self::MAILER_COMPONENT);
    }

    /**
     * @return array{ok:bool,error:?string,address:?string,fileTransport:bool}
     */
    public static function send(string $phone, string $text): array
    {
        $settings = Yii::$app->settings;
        $sender = trim((string) $settings->get('sms.sender'));
        $address = SmsAddress::build($phone, (string) $settings->get('sms.gateway_domain'), (string) $settings->get('sms.phone_format'));
        if ($sender === '' || filter_var($sender, FILTER_VALIDATE_EMAIL) === false) {
            return ['ok' => false, 'error' => \common\components\i18n\Tr::src('Не задан корректный адрес отправителя (sms.sender).'), 'address' => $address, 'fileTransport' => false];
        }
        if ($address === null) {
            return ['ok' => false, 'error' => \common\components\i18n\Tr::src('Не удалось собрать адрес шлюза: проверьте домен шлюза (sms.gateway_domain), формат (sms.phone_format) и номер.'), 'address' => null, 'fileTransport' => false];
        }
        $mailer = self::mailer();
        $file = (bool) ($mailer->useFileTransport ?? false);
        $mark = count(Yii::getLogger()->messages);
        try {
            $ok = $mailer->compose()->setFrom($sender)->setTo($address)->setSubject('')->setTextBody(SmsAddress::cleanText($text))->send();
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => \common\components\i18n\Tr::fmt('Почта: {error}', ['error' => mb_strimwidth($e->getMessage(), 0, 300, '…')]), 'address' => $address, 'fileTransport' => $file];
        }

        return ['ok' => (bool) $ok, 'error' => $ok ? null : (($why = \common\components\email\EmailSender::mailLog($mark)) !== '' ? \common\components\i18n\Tr::fmt('Почтовый компонент не принял письмо: {why}', ['why' => $why]) : \common\components\i18n\Tr::src('Почтовый компонент не принял письмо (причину см. в логе приложения: runtime/logs).')), 'address' => $address, 'fileTransport' => $file];
    }
}
