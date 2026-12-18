<?php
// namespace common\components\handout

declare(strict_types=1);

namespace common\components\handout;

use common\components\mail\MailAccounts;
use common\components\cabinet\BookletSheet;
use common\components\cabinet\CabinetActionException;
use common\components\cabinet\CabinetMailTo;
use common\components\email\EmailSender;
use common\components\i18n\PortalLang;
use common\components\i18n\Tr;
use common\models\Notification;
use common\models\Patient;
use Yii;
use Medportal\Templates\HandoutException;

/**
 * Отправка документа из окна «Печать и отправка»: письмо (шаблон и данные — от плагина) в общей оболочке писем клиники, по желанию — сам документ
 * файлом (PDF или JPG) и приложения (attachable, отмеченные на странице печати) — PDF. Кому — CabinetMailTo (адреса кабинета, новый адрес, «мне»).
 * Письмо пациенту — в историю уведомлений (без паролей) и журнал пациента (HandoutDoc::logged); копия сотруднику никуда не пишется.
 */
final class HandoutMail
{
    /**
     * @param array{format?:string,recipient?:string,email?:string,save?:bool,lang?:?string,attach?:string[]} $opt CabinetMailTo::options() + attach
     * @throws HandoutException нет адреса или отправителя, файл не собрать, почта не приняла письмо
     */
    public static function send(string $type, HandoutDoc $doc, Patient $patient, array $ctx, bool $toMe, array $opt): string
    {
        $lang = PortalLang::normalize($opt['lang'] ?? null) ?? PortalLang::of($patient->language);
        $format = (string) ($opt['format'] ?? 'letter');
        try {
            [$to, $saved] = $toMe ? [[CabinetMailTo::staffAddress()], ''] : CabinetMailTo::recipients($patient, $opt);
        } catch (CabinetActionException $e) {
            throw new HandoutException($e->getMessage());
        }
        $files = in_array($format, HandoutPdf::FORMATS, true) ? [HandoutPdf::file($doc, $patient, $ctx, $lang, $format)] : [];
        foreach (Handout::attachable($type) as $t => $a) {
            if (in_array($t, (array) ($opt['attach'] ?? []), true)) {
                try {
                    $files[] = HandoutPdf::file($a, $patient, $a->context($patient, []), $lang, 'pdf');
                } catch (HandoutException) {
                    // приложить нечего — письмо уходит без этого приложения
                }
            }
        }
        $mail = $doc->mail($ctx, $lang);
        $subject = CabinetMailTo::subject($mail['title']);
        foreach ($to as $address) {
            $r = self::deliver($patient, $address, $subject, $mail, $lang, $files);
            if (!$r['ok']) {
                throw new HandoutException((string) Tr::out((string) $r['error']));
            }
            if (!$toMe) {
                (new Notification([
                    'patient_id' => (int) $patient->id, 'channel' => Notification::EMAIL, 'ref_uid' => $mail['ref'], 'kind' => 'handout-' . (int) (microtime(true) * 1000), // ≤ 24 знаков; какой документ — в теме и ref_uid
                    'address' => $address, 'subject' => $subject, 'text' => trim($mail['log'] . "\n" . implode("\n", array_column($files, 'name'))),
                    'status' => Notification::SENT, 'attempts' => 1, 'created_at' => time(), 'sent_at' => time(),
                ]))->save(false);
            }
        }
        if (!$toMe) {
            $doc->logged($patient, $ctx, 'mail');
        }
        $names = $files === [] ? '' : ' ' . Yii::t('medadmin', 'Во вложении: {files}.', ['files' => implode(', ', array_column($files, 'name'))]);

        return ($toMe ? Yii::t('medadmin', 'Письмо отправлено вам: {email}.', ['email' => $to[0]])
            : Yii::t('medadmin', 'Письмо отправлено: {email}.', ['email' => implode(', ', $to)])) . $names . $saved;
    }

    /**
     * @param list<array{data:string,name:string,mime:string}> $files
     * @return array{ok:bool,error:?string}
     */
    private static function deliver(Patient $patient, string $to, string $subject, array $mail, string $lang, array $files): array
    {
        $sender = \common\components\mail\MailAccounts::sender('email.sender', 'notify.mail_account');
        if ($sender === '' || filter_var($sender, FILTER_VALIDATE_EMAIL) === false) {
            return ['ok' => false, 'error' => Tr::src('Не задан корректный адрес отправителя (email.sender).')];
        }
        if (filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
            return ['ok' => false, 'error' => Tr::src('Некорректный адрес получателя.')];
        }
        $mailer = \common\components\mail\MailAccounts::forEmail();
        $mark = count(Yii::getLogger()->messages);
        $prevLang = Yii::$app->language;
        Yii::$app->language = $lang;
        $view = $mailer->getView();
        try {
            EmailSender::useTemplates($mailer);
            $view->params['mailTitle'] = $mail['title'];
            $view->params['mailWarn'] = $mail['warn'];
            if (($mail['footer'] ?? null) !== null) {
                $view->params['mailFooter'] = $mail['footer'];
            }
            $view->params['mailContacts'] = BookletSheet::contactRows($patient, $lang);
            if (isset($mail['html']) && $mail['html'] instanceof \Closure) { // документ конструктора: письмо целиком (своя рамка), картинки — вложениями
                $msg = $mailer->compose();
                $msg->setHtmlBody(($mail['html'])(static fn (string $data, string $mime, string $name): string => $msg->embedContent($data, ['fileName' => $name, 'contentType' => $mime])));
            } else {
                $msg = $mailer->compose(['html' => $mail['view']], $mail['params']);
            }
            $msg->setFrom(\common\components\mail\MailAccounts::from($sender, 'notify.mail_account'))->setTo($to)->setSubject($subject)->setTextBody($mail['text']);
            foreach ($files as $f) {
                $msg->attachContent($f['data'], ['fileName' => $f['name'], 'contentType' => $f['mime']]);
            }
            $ok = $msg->send();
            $why = $ok ? '' : MailAccounts::logSince($mark);
        } catch (\Throwable $e) {
            $ok = false;
            $why = mb_strimwidth($e->getMessage(), 0, 300, '…');
        } finally {
            unset($view->params['mailTitle'], $view->params['mailWarn'], $view->params['mailContacts'], $view->params['mailFooter']);
            Yii::$app->language = $prevLang;
        }

        return ['ok' => (bool) $ok, 'error' => $ok ? null : Tr::fmt('Почтовый компонент не принял письмо: {why}', ['why' => $why !== '' ? $why : Tr::src('причину см. в логе приложения (runtime/logs)')])];
    }
}
