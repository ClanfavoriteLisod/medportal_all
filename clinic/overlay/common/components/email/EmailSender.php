<?php

declare(strict_types=1);

namespace common\components\email;

use common\components\i18n\PortalLang;
use Yii;

/** Отправка одного письма пациенту почтовым компонентом ядра (SMTP клиники). */
final class EmailSender
{
    /**
     * @return array{ok:bool,error:?string,fileTransport:bool}
     */
    public static function send(string $to, string $subject, string $text, ?string $lang = null): array
    {
        $sender = \common\components\mail\MailAccounts::sender('email.sender', 'notify.mail_account');
        if ($sender === '' || filter_var($sender, FILTER_VALIDATE_EMAIL) === false) {
            return ['ok' => false, 'error' => \common\components\i18n\Tr::src('Не задан корректный адрес отправителя (email.sender).'), 'fileTransport' => false];
        }
        if (filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
            return ['ok' => false, 'error' => \common\components\i18n\Tr::src('Некорректный адрес получателя.'), 'fileTransport' => false];
        }
        $mailer = \common\components\mail\MailAccounts::forEmail();
        $file = (bool) ($mailer->useFileTransport ?? false);
        $mark = count(Yii::getLogger()->messages);
        $prevLang = Yii::$app->language;
        Yii::$app->language = PortalLang::of($lang); // оболочка и кнопка письма берут язык из приложения
        try {
            [$paragraphs, $url] = self::parts($text);
            self::useTemplates($mailer);
            // шаблоны писем — в @common/mail (patient-notice-html / patient-notice-text, оболочка layouts/html и layouts/text)
            $ok = $mailer->compose(['html' => 'patient-notice-html', 'text' => 'patient-notice-text'], ['paragraphs' => $paragraphs, 'url' => $url])
                ->setFrom(\common\components\mail\MailAccounts::from($sender, 'notify.mail_account'))->setTo($to)->setSubject(self::cleanLine($subject))->send();
        } catch (\Throwable $e) {
            Yii::$app->language = $prevLang;

            return ['ok' => false, 'error' => \common\components\i18n\Tr::fmt('Почта: {error}', ['error' => mb_strimwidth($e->getMessage(), 0, 300, '…')]), 'fileTransport' => $file];
        }

        Yii::$app->language = $prevLang;

        return ['ok' => (bool) $ok, 'error' => $ok ? null : (($why = self::mailLog($mark)) !== '' ? \common\components\i18n\Tr::fmt('Почтовый компонент не принял письмо: {why}', ['why' => $why]) : \common\components\i18n\Tr::src('Почтовый компонент не принял письмо (причину см. в логе приложения: runtime/logs).')), 'fileTransport' => $file];
    }

    /**
     * Текст письма → абзацы (разделены пустой строкой) и адрес портала: абзац-ссылка (http/https) в шаблоне становится кнопкой.
     *
     * @return array{0:string[],1:?string}
     */
    public static function parts(string $text): array
    {
        $url = null;
        $paras = [];
        foreach (preg_split('/\R{2,}/u', trim($text)) ?: [] as $p) {
            $p = trim($p);
            if ($p === '') {
                continue;
            }
            if ($url === null && preg_match('~^https?://\S+$~i', $p) === 1) {
                $url = $p;
                continue;
            }
            $paras[] = $p;
        }

        return [$paras, $url];
    }

    /** Шаблоны писем лежат в @common/mail: если в настройках почты другой путь к шаблонам или не задана оболочка, подставляются эти. */
    public static function useTemplates(\yii\mail\BaseMailer $mailer): void
    {
        if (!is_file(Yii::getAlias($mailer->getViewPath()) . '/patient-notice-html.php')) {
            $mailer->setViewPath('@common/mail');
        }
        if (empty($mailer->htmlLayout)) {
            $mailer->htmlLayout = 'layouts/html';
        }
        if (empty($mailer->textLayout)) {
            $mailer->textLayout = 'layouts/text';
        }
    }

    /** Причина отказа, которую почтовый компонент записал в лог (отказ SMTP-сервера, ошибка входа, TLS): последнее предупреждение или ошибка почты после метки. */
    public static function mailLog(int $from): string
    {
        $found = '';
        foreach (array_slice(Yii::getLogger()->messages, $from) as $m) {
            if (in_array($m[1], [\yii\log\Logger::LEVEL_WARNING, \yii\log\Logger::LEVEL_ERROR], true) && stripos((string) $m[2], 'mailer') !== false) {
                $found = is_string($m[0]) ? $m[0] : (($m[0] instanceof \Throwable) ? $m[0]->getMessage() : '');
            }
        }

        return mb_strimwidth(trim(preg_replace('/\s+/u', ' ', $found) ?? ''), 0, 400, '…');
    }

    /** Строка без управляющих символов и переводов строк (тема письма). */
    public static function cleanLine(string $s, int $max = 150): string
    {
        $t = trim(preg_replace('/\s+/u', ' ', preg_replace('/[\x00-\x1F\x7F]/u', ' ', $s) ?? '') ?? '');

        return mb_strlen($t) > $max ? mb_substr($t, 0, $max - 1) . '…' : $t;
    }
}
