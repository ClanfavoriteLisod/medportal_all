<?php
// namespace common\components\guide

declare(strict_types=1);

namespace common\components\guide;

use common\components\cabinet\BookletMail;
use common\components\cabinet\BookletSheet;
use common\components\cabinet\CabinetActionException;
use common\components\email\EmailSender;
use common\components\i18n\PortalLang;
use common\components\i18n\Tr;
use common\models\Notification;
use common\models\Patient;
use common\models\PatientEvent;
use Yii;

/**
 * Инструкция на почту (кнопки окна «Инструкция» в карточке пациента): письмо с текстом инструкции в оболочке писем клиники, по желанию —
 * ещё и файлом (PDF или JPG). Кому — как у буклета (BookletMail::recipients): все отмеченные адреса кабинета, один из них или новый адрес;
 * «мне» — сотруднику. Письмо пациенту пишется в историю уведомлений и события пациента.
 */
final class GuideMail
{
    /**
     * @param array{format?:string,recipient?:string,email?:string,save?:bool,lang?:string} $opt как у BookletMail::options()
     * @throws CabinetActionException нет адреса или отправителя; почта не приняла письмо
     */
    public static function send(Patient $patient, bool $toMe = false, array $opt = []): string
    {
        $lang = PortalLang::normalize($opt['lang'] ?? null) ?? PortalLang::of($patient->language);
        $format = (string) ($opt['format'] ?? 'letter');
        $file = in_array($format, ['pdf', 'jpg'], true) ? GuidePdf::file($lang, $format) : null;
        [$to, $saved] = $toMe ? [[BookletMail::staffAddress()], ''] : BookletMail::recipients($patient, $opt);
        $title = Guide::title($lang);
        $subject = BookletMail::subject($title);
        foreach ($to as $address) {
            $r = self::mail($patient, $address, $subject, $lang, $file);
            if (!$r['ok']) {
                throw new CabinetActionException((string) Tr::out((string) $r['error']));
            }
            if (!$toMe) {
                (new Notification([
                    'patient_id' => (int) $patient->id, 'channel' => Notification::EMAIL, 'ref_uid' => 'guide', 'kind' => 'guide-' . (int) (microtime(true) * 1000), 'address' => $address,
                    'subject' => $subject, 'text' => $title . ($file !== null ? "\n" . $file['name'] : ''), 'status' => Notification::SENT, 'attempts' => 1, 'created_at' => time(), 'sent_at' => time(),
                ]))->save(false);
            }
        }
        if ($toMe) {
            return Yii::t('medadmin', 'Письмо с инструкцией отправлено вам: {email}.', ['email' => $to[0]]);
        }
        PatientEvent::cabinet((int) $patient->id, 'guide_mail', Tr::src('инструкция для пациента отправлена на почту'));

        return Yii::t('medadmin', 'Письмо с инструкцией отправлено: {email}.', ['email' => implode(', ', $to)]) . $saved;
    }

    /** @return array{ok:bool,error:?string} */
    private static function mail(Patient $patient, string $to, string $subject, string $lang, ?array $file): array
    {
        $sender = \common\components\mail\MailAccounts::sender('email.sender', 'notify.mail_account');
        if ($sender === '' || filter_var($sender, FILTER_VALIDATE_EMAIL) === false) {
            return ['ok' => false, 'error' => Tr::src('Не задан корректный адрес отправителя (email.sender).')];
        }
        $portal = GuideSheets::portalUrl();
        $pages = Guide::pages($lang, $portal);
        $help = Guide::help($lang, $portal);
        $plain = trim(preg_replace('/^[ \t]*={3,}[ \t]*$/m', '', Guide::markdown($lang, $portal)) ?? '');
        $mailer = \common\components\mail\MailAccounts::forEmail();
        $mark = count(Yii::getLogger()->messages);
        $prevLang = Yii::$app->language;
        Yii::$app->language = $lang;
        $view = $mailer->getView();
        try {
            EmailSender::useTemplates($mailer);
            $view->params['mailTitle'] = Guide::title($lang);
            $view->params['mailWarn'] = '';
            $view->params['mailContacts'] = BookletSheet::contactRows($patient, $lang);
            $msg = $mailer->compose(['html' => 'guide-mail-html'], ['pages' => $pages, 'help' => $help])
                ->setFrom(\common\components\mail\MailAccounts::from($sender, 'notify.mail_account'))->setTo($to)->setSubject($subject)
                ->setTextBody($plain . "\n\n" . trim(strip_tags($help)));
            if ($file !== null) {
                $msg->attachContent($file['data'], ['fileName' => $file['name'], 'contentType' => $file['mime']]);
            }
            $ok = $msg->send();
            $why = $ok ? '' : EmailSender::mailLog($mark);
        } catch (\Throwable $e) {
            $ok = false;
            $why = mb_strimwidth($e->getMessage(), 0, 300, '…');
        } finally {
            unset($view->params['mailTitle'], $view->params['mailWarn'], $view->params['mailContacts']);
            Yii::$app->language = $prevLang;
        }

        return ['ok' => (bool) $ok, 'error' => $ok ? null : Tr::fmt('Почтовый компонент не принял письмо: {why}', ['why' => $why !== '' ? $why : Tr::src('причину см. в логе приложения (runtime/logs)')])];
    }
}
