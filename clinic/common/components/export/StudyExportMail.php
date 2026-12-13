<?php

declare(strict_types=1);

namespace common\components\export;

use common\components\mail\MailAccounts;
use common\models\StudyExport;
use common\models\StudyExportItem;
use common\models\User;
use Yii;

/**
 * Письмо получателю выгрузки: ссылка и список исследований (тема и текст — настройки study_export.mail_*).
 * Итог пишется в выгрузку (mail_status, mail_error); исключений наружу не бросает.
 */
final class StudyExportMail
{
    public static function send(StudyExport $e): void
    {
        $s = Yii::$app->settings;
        $p = $e->patient;
        $items = $e->items;
        $vars = [
            '{patient}' => trim((string) $p->fullname), '{moid}' => (string) $p->moid, '{dob}' => (string) $p->dob, '{count}' => (string) count($items),
            '{studies}' => implode("\n", array_map(static fn (StudyExportItem $it): string => '— ' . $it->line(), $items)),
            '{link}' => (string) $e->link, '{until}' => $e->expires_at ? date('d.m.Y H:i', (int) $e->expires_at) : '', '{size}' => sprintf('%.1f МБ', (int) $e->size / 1048576),
            '{author}' => (string) (User::findOne($e->created_by)?->getDisplayName() ?? ''), '{comment}' => (string) $e->comment,
        ];
        $subject = strtr((string) $s->get('study_export.mail_subject'), $vars);
        $body = strtr((string) $s->get('study_export.mail_body'), $vars);
        $account = (string) $s->get('study_export.mail_account') !== '' ? 'study_export.mail_account' : 'notify.mail_account';
        $mark = count(Yii::getLogger()->messages);
        try {
            $sender = MailAccounts::sender('email.sender', $account);
            if ($sender === '' || filter_var($sender, FILTER_VALIDATE_EMAIL) === false) {
                throw new \RuntimeException('Не задан корректный адрес отправителя (email.sender).');
            }
            $ok = MailAccounts::mailer((string) $s->get($account))->compose()->setFrom(MailAccounts::from($sender, $account))
                ->setTo((string) $e->recipient_email)->setSubject($subject)->setTextBody($body)->send();
            if (!$ok) {
                throw new \RuntimeException('Почтовый компонент не принял письмо' . (($why = MailAccounts::logSince($mark)) !== '' ? ': ' . $why : ''));
            }
            $e->updateAttributes(['mail_status' => 'sent', 'mail_error' => null]);
        } catch (\Throwable $ex) {
            $e->updateAttributes(['mail_status' => 'failed', 'mail_error' => mb_strimwidth($ex->getMessage(), 0, 500, '…')]);
        }
    }
}
