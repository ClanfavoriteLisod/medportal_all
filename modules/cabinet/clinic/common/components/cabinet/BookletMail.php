<?php

declare(strict_types=1);

namespace common\components\cabinet;

use common\components\email\EmailSender;
use common\components\i18n\PortalLang;
use common\components\i18n\Tr;
use common\components\qr\QrCode;
use common\models\Notification;
use common\models\Patient;
use common\models\PatientEvent;
use Yii;

/**
 * Письма в виде буклета: тот же лист (BookletSheet), что и печатная страница, — контакты клиники, приветствие, блоки с QR-кодом и ссылкой, для кабинета — адрес портала, логин и пароль.
 * Используется для трёх писем: буклет входа и буклет исследования (кнопка «Отправить на почту» в окне буклета — отправляется сразу, причина отказа видна администратору)
 * и письмо пациенту «исследование готово» (его отправляет воркер уведомлений). Язык — язык пациента. В истории уведомлений пароль заменён точками.
 */
final class BookletMail
{
    /** @throws CabinetActionException нет адреса, подтверждения, срока хранения или ссылки; почта не приняла письмо */
    public static function study(Patient $patient, string $studyUid, bool $toMe = false): string
    {
        $to = $toMe ? [self::staffAddress()] : self::addresses($patient);
        $d = StudyBooklet::context($patient, $studyUid);
        $lang = PortalLang::of($patient->language);
        $m = BookletSheet::study($d, $lang);
        $subject = self::subject(PortalLang::t('Исследование', [], $lang));
        if ($toMe) {
            return self::copyToStaff($patient, $to[0], $subject, $m, $lang);
        }
        foreach ($to as $address) {
            self::deliver($patient, $studyUid, $address, $subject, $m, $lang, 'booklet');
        }
        PatientEvent::study((int) $patient->id, $studyUid, 'booklet_mail', Tr::src('буклет исследования отправлен на почту пациента'));

        return Yii::t('medadmin', 'Письмо с буклетом отправлено: {email}.', ['email' => implode(', ', $to)]);
    }

    /** @throws CabinetActionException нет адреса, ссылки и пароля; почта не приняла письмо */
    public static function cabinet(Patient $patient, bool $toMe = false): string
    {
        $to = $toMe ? [self::staffAddress()] : self::addresses($patient);
        $d = Booklet::context($patient);
        $lang = PortalLang::of($patient->language);
        $m = BookletSheet::cabinet($d, $lang);
        if ($toMe) {
            return self::copyToStaff($patient, $to[0], self::subject($m['title']), $m, $lang);
        }
        foreach ($to as $address) {
            self::deliver($patient, 'cabinet', $address, self::subject($m['title']), $m, $lang, 'booklet');
        }
        PatientEvent::cabinet((int) $patient->id, 'booklet_mail', Tr::src('буклет входа отправлен на почту пациента'));

        return Yii::t('medadmin', 'Письмо с буклетом отправлено: {email}.', ['email' => implode(', ', $to)]);
    }

    /**
     * Письмо пациенту «исследование готово» в виде буклета исследования (отправляет воркер уведомлений; тема — из очереди).
     *
     * @return array{ok:bool,error:?string,fileTransport:bool}|null null — буклет собрать нельзя (ссылки на исследование ещё нет, срок вышел): тогда уходит обычное письмо
     */
    public static function studyNotice(Notification $n): ?array
    {
        $patient = Patient::findOne((int) $n->patient_id);
        if ($patient === null) {
            return null;
        }
        try {
            $d = StudyBooklet::context($patient, (string) $n->ref_uid);
        } catch (CabinetActionException) {
            return null;
        }
        $lang = PortalLang::of($patient->language);

        return self::send($patient, (string) $n->address, (string) $n->subject, BookletSheet::study($d, $lang), $lang);
    }

    private static function subject(string $title): string
    {
        $app = trim((string) Yii::$app->settings->get('app.name'));

        return EmailSender::cleanLine(($app !== '' ? '[' . $app . '] ' : '') . $title);
    }

    /** Адрес вошедшего сотрудника (для «отправить мне»). @throws CabinetActionException адреса нет или не задан отправитель */
    private static function staffAddress(): string
    {
        $uid = (int) Yii::$app->user->id;
        $to = $uid > 0 ? (string) \common\components\notify\StaffContacts::email($uid) : '';
        if ($to === '') {
            throw new CabinetActionException(Yii::t('medadmin', 'У вас не указан адрес электронной почты: он берётся из каталога пользователей.'));
        }
        if (!filter_var(\common\components\mail\MailAccounts::sender('email.sender', 'notify.mail_account'), FILTER_VALIDATE_EMAIL)) {
            throw new CabinetActionException(Yii::t('medadmin', 'Не задан адрес отправителя писем (настройка email.sender).'));
        }

        return $to;
    }

    /** Копия буклета сотруднику: письмо уходит сразу, в историю уведомлений и события пациента не пишется (пациенту ничего не отправлено). */
    private static function copyToStaff(Patient $patient, string $to, string $subject, array $m, string $lang): string
    {
        $r = self::send($patient, $to, $subject, $m, $lang);
        if (!$r['ok']) {
            throw new CabinetActionException((string) Tr::out((string) $r['error']));
        }

        return Yii::t('medadmin', 'Письмо с буклетом отправлено вам: {email}.', ['email' => $to]);
    }

    /** @return string[] отмеченные адреса кабинета; письмо уходит на каждый */
    private static function addresses(Patient $patient): array
    {
        $to = $patient->cabinet?->activeEmails() ?? [];
        if ($to === []) {
            throw new CabinetActionException(Yii::t('medadmin', 'У пациента не указан адрес электронной почты: внесите его в кабинете пациента.'));
        }
        if (!filter_var(\common\components\mail\MailAccounts::sender('email.sender', 'notify.mail_account'), FILTER_VALIDATE_EMAIL)) {
            throw new CabinetActionException(Yii::t('medadmin', 'Не задан адрес отправителя писем (настройка email.sender).'));
        }

        return $to;
    }

    /**
     * Отправить письмо по листу буклета.
     *
     * @param array<string,mixed> $m модель листа
     * @return array{ok:bool,error:?string,fileTransport:bool}
     */
    private static function send(Patient $patient, string $to, string $subject, array $m, string $lang): array
    {
        $sender = \common\components\mail\MailAccounts::sender('email.sender', 'notify.mail_account');
        if ($sender === '' || filter_var($sender, FILTER_VALIDATE_EMAIL) === false) {
            return ['ok' => false, 'error' => Tr::src('Не задан корректный адрес отправителя (email.sender).'), 'fileTransport' => false];
        }
        if (filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
            return ['ok' => false, 'error' => Tr::src('Некорректный адрес получателя.'), 'fileTransport' => false];
        }
        $qr = [];
        foreach ($m['boxes'] as $b) {
            if ($b['qr'] !== null) {
                $qr[$b['qr']] = QrCode::png($b['qr'], 5, 3);
            }
        }
        $plain = [$m['hello'], '', $m['lead'], ''];
        foreach ($m['boxes'] as $b) {
            $plain[] = $b['title'];
            foreach ($b['notes'] as $note) {
                $plain[] = $note;
            }
            if ($b['url'] !== null) {
                $plain[] = $b['url'];
            }
            foreach ($b['rows'] as [$label, $value]) {
                $plain[] = $label . ': ' . $value;
            }
            if ($b['after'] !== null) {
                $plain[] = $b['after'];
            }
            $plain[] = '';
        }
        $plain[] = $m['warn'];

        $mailer = \common\components\mail\MailAccounts::forEmail();
        $file = (bool) ($mailer->useFileTransport ?? false);
        $mark = count(Yii::getLogger()->messages);
        $prevLang = Yii::$app->language;
        Yii::$app->language = PortalLang::of($lang);
        $view = $mailer->getView();
        try {
            EmailSender::useTemplates($mailer);
            $view->params['mailTitle'] = (string) ($m['title'] ?? '');
            $view->params['mailFooter'] = '';
            $view->params['mailWarn'] = $m['warn'];
            $view->params['mailContacts'] = $m['contacts'];
            $ok = $mailer->compose(['html' => 'booklet-mail-html'], ['m' => $m, 'qr' => $qr])
                ->setFrom(\common\components\mail\MailAccounts::from($sender, 'notify.mail_account'))->setTo($to)->setSubject($subject)->setTextBody(implode("\n", $plain))->send();
            $why = $ok ? '' : EmailSender::mailLog($mark);
        } catch (\Throwable $e) {
            $ok = false;
            $why = mb_strimwidth($e->getMessage(), 0, 300, '…');
        } finally {
            unset($view->params['mailTitle'], $view->params['mailFooter'], $view->params['mailWarn'], $view->params['mailContacts']);
            Yii::$app->language = $prevLang;
        }

        return ['ok' => (bool) $ok, 'error' => $ok ? null : Tr::fmt('Почтовый компонент не принял письмо: {why}', ['why' => $why !== '' ? $why : Tr::src('причину см. в логе приложения (runtime/logs)')]), 'fileTransport' => $file];
    }

    /** Отправка из окна буклета: сразу, с записью в историю уведомлений (без пароля). */
    private static function deliver(Patient $patient, string $ref, string $to, string $subject, array $m, string $lang, string $kind): void
    {
        $r = self::send($patient, $to, $subject, $m, $lang);
        if (!$r['ok']) {
            throw new CabinetActionException((string) Tr::out((string) $r['error']));
        }
        $lines = [$m['lead']];
        foreach ($m['boxes'] as $b) {
            $lines[] = $b['title'] . ($b['url'] !== null ? ': ' . $b['url'] : '');
            foreach ($b['rows'] as [$label, $value, $big]) {
                $lines[] = $label . ': ' . ($big ? '••••••••' : $value);
            }
        }
        (new Notification([
            'patient_id' => (int) $patient->id, 'channel' => Notification::EMAIL, 'ref_uid' => $ref, 'kind' => $kind . '-' . (int) (microtime(true) * 1000), 'address' => $to,
            'subject' => $subject, 'text' => implode("\n", $lines), 'status' => Notification::SENT, 'attempts' => 1, 'created_at' => time(), 'sent_at' => time(),
        ]))->save(false);
    }
}
