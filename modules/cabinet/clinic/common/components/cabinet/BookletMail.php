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
    /**
     * Буклет исследования на почту (кнопки окна буклета).
     *
     * @param array{format?:string,recipient?:string,email?:string,save?:bool,lang?:string} $opt
     *   format — letter (только письмо), pdf, jpg (письмо с текстом буклета и ссылкой + файл буклета);
     *   recipient — all (все отмеченные адреса кабинета), адрес из списка кабинета или new (адрес из `email`; save — запомнить его в кабинете);
     *   lang — язык буклета (как выбран в окне), иначе язык пациента
     * @throws CabinetActionException нет адреса, подтверждения, срока хранения или ссылки; почта не приняла письмо
     */
    public static function study(Patient $patient, string $studyUid, bool $toMe = false, array $opt = []): string
    {
        $d = StudyBooklet::context($patient, $studyUid);
        $lang = PortalLang::normalize($opt['lang'] ?? null) ?? PortalLang::of($patient->language);
        $m = BookletSheet::study($d, $lang);
        $file = self::file($m, $lang, (string) ($opt['format'] ?? 'letter'), PortalLang::t('Исследование', [], $lang) . ($d['date'] !== null ? ' ' . $d['date'] : ''));
        [$to, $saved] = $toMe ? [[self::staffAddress()], ''] : self::recipients($patient, $opt);
        $subject = self::subject(PortalLang::t('Исследование', [], $lang));
        if ($toMe) {
            return self::copyToStaff($patient, $to[0], $subject, $m, $lang, $file);
        }
        foreach ($to as $address) {
            self::deliver($patient, $studyUid, $address, $subject, $m, $lang, 'booklet', $file);
        }
        PatientEvent::study((int) $patient->id, $studyUid, 'booklet_mail', Tr::src('буклет исследования отправлен на почту пациента'));

        return self::sentText($to, $file) . $saved;
    }

    /**
     * Буклет входа на почту. @param array{format?:string,recipient?:string,email?:string,save?:bool,lang?:string} $opt — как у study()
     *
     * @throws CabinetActionException нет адреса, ссылки и пароля; почта не приняла письмо
     */
    public static function cabinet(Patient $patient, bool $toMe = false, array $opt = []): string
    {
        $d = Booklet::context($patient);
        $lang = PortalLang::normalize($opt['lang'] ?? null) ?? PortalLang::of($patient->language);
        $m = BookletSheet::cabinet($d, $lang);
        $file = self::file($m, $lang, (string) ($opt['format'] ?? 'letter'), (string) $m['title']);
        [$to, $saved] = $toMe ? [[self::staffAddress()], ''] : self::recipients($patient, $opt);
        $more = self::attachmentFiles($patient, $lang, (array) ($opt['attach'] ?? []));
        if ($toMe) {
            return self::copyToStaff($patient, $to[0], self::subject($m['title']), $m, $lang, $file, $more);
        }
        foreach ($to as $address) {
            self::deliver($patient, 'cabinet', $address, self::subject($m['title']), $m, $lang, 'booklet', $file, $more);
        }
        PatientEvent::cabinet((int) $patient->id, 'booklet_mail', Tr::src('буклет входа отправлен на почту пациента'));

        return self::sentText($to, $file) . self::moreText($more) . $saved;
    }

    /** Параметры отправки из запроса окна буклета / API: format, recipient, email, save, lang. */
    public static function options(\yii\web\Request $r): array
    {
        return [
            'format' => (string) $r->getBodyParam('format', 'letter'),
            'recipient' => (string) $r->getBodyParam('recipient', 'all'),
            'email' => (string) $r->getBodyParam('email', ''),
            'save' => in_array($r->getBodyParam('save'), [true, 1, '1', 'true'], true),
            'lang' => $r->getBodyParam('lang') !== null ? (string) $r->getBodyParam('lang') : null,
            'attach' => array_values(array_filter(array_map('strval', (array) $r->getBodyParam('attach', [])))),
        ];
    }

    /**
     * Файлы приложений к буклету входа (BookletAttachment), отмеченных на странице буклета.
     *
     * @param string[] $keys
     * @return list<array{data:string,name:string,mime:string}>
     */
    private static function attachmentFiles(Patient $patient, string $lang, array $keys): array
    {
        $out = [];
        foreach (Booklet::attachments() as $key => $a) {
            if (in_array($key, $keys, true)) {
                $out[] = $a->file($patient, $lang);
            }
        }

        return $out;
    }

    /** @param list<array{name:string}> $more */
    private static function moreText(array $more): string
    {
        return $more === [] ? '' : ' ' . Yii::t('medadmin', 'Приложено: {files}.', ['files' => implode(', ', array_column($more, 'name'))]);
    }

    /** Файл буклета для письма (pdf/jpg) или null — только письмо. @return array{data:string,name:string,mime:string}|null */
    private static function file(array $m, string $lang, string $format, string $title): ?array
    {
        if (!in_array($format, BookletFile::FORMATS, true)) {
            return null;
        }
        $base = trim(preg_replace('/[^\p{L}\p{N} ._-]+/u', ' ', $title)) ?: 'booklet';

        return BookletFile::render($m, $lang, $format, mb_substr($base, 0, 60));
    }

    private static function sentText(array $to, ?array $file): string
    {
        return $file === null
            ? Yii::t('medadmin', 'Письмо с буклетом отправлено: {email}.', ['email' => implode(', ', $to)])
            : Yii::t('medadmin', 'Письмо с буклетом ({format}) отправлено: {email}.', ['email' => implode(', ', $to), 'format' => strtoupper(pathinfo($file['name'], PATHINFO_EXTENSION))]);
    }

    /**
     * Кому отправить пациенту: все отмеченные адреса кабинета, один адрес из его списка или новый адрес (с сохранением в кабинете по желанию).
     *
     * @return array{0: string[], 1: string} адреса и добавка к сообщению (адрес сохранён)
     */
    public static function recipients(Patient $patient, array $opt): array
    {
        $recipient = trim((string) ($opt['recipient'] ?? 'all'));
        if ($recipient === '' || $recipient === 'all') {
            return [self::addresses($patient), ''];
        }
        self::assertSender();
        if ($recipient === 'new') {
            $email = \common\models\PatientCabinet::parseEmails((string) ($opt['email'] ?? ''))[0] ?? null;
            if ($email === null) {
                throw new CabinetActionException(Yii::t('medadmin', 'Email: введите корректный адрес, например name@example.com.'));
            }
            $note = '';
            if (!empty($opt['save'])) {
                if ($patient->cabinet !== null) {
                    $on = $patient->cabinet->activeEmails();
                    $on[] = $email;
                    CabinetActions::saveEmails($patient, $on, $email);
                    $note = ' ' . Yii::t('medadmin', 'Адрес {email} сохранён в карточке пациента.', ['email' => $email]);
                } else {
                    $note = ' ' . Yii::t('medadmin', 'Адрес не сохранён: у пациента нет кабинета.');
                }
            }

            return [[$email], $note];
        }
        $known = array_column($patient->cabinet?->emails() ?? [], 'email');
        $recipient = mb_strtolower($recipient);
        if (!in_array($recipient, $known, true)) {
            throw new CabinetActionException(Yii::t('medadmin', 'Адреса {email} нет в карточке пациента.', ['email' => $recipient]));
        }

        return [[$recipient], ''];
    }

    private static function assertSender(): void
    {
        if (!filter_var(\common\components\mail\MailAccounts::sender('email.sender', 'notify.mail_account'), FILTER_VALIDATE_EMAIL)) {
            throw new CabinetActionException(Yii::t('medadmin', 'Не задан адрес отправителя писем (настройка email.sender).'));
        }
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

    public static function subject(string $title): string
    {
        $app = trim((string) Yii::$app->settings->get('app.name'));

        return EmailSender::cleanLine(($app !== '' ? '[' . $app . '] ' : '') . $title);
    }

    /** Адрес вошедшего сотрудника (для «отправить мне»). @throws CabinetActionException адреса нет или не задан отправитель */
    public static function staffAddress(): string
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
    private static function copyToStaff(Patient $patient, string $to, string $subject, array $m, string $lang, ?array $file = null, array $more = []): string
    {
        $r = self::send($patient, $to, $subject, $m, $lang, $file, $more);
        if (!$r['ok']) {
            throw new CabinetActionException((string) Tr::out((string) $r['error']));
        }

        return ($file === null ? Yii::t('medadmin', 'Письмо с буклетом отправлено вам: {email}.', ['email' => $to])
            : Yii::t('medadmin', 'Письмо с буклетом ({format}) отправлено вам: {email}.', ['email' => $to, 'format' => strtoupper(pathinfo($file['name'], PATHINFO_EXTENSION))])) . self::moreText($more);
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
     * @param list<array{data:string,name:string,mime:string}> $more ещё файлы (приложения к буклету)
     * @return array{ok:bool,error:?string,fileTransport:bool}
     */
    private static function send(Patient $patient, string $to, string $subject, array $m, string $lang, ?array $file = null, array $more = []): array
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
        $toFile = (bool) ($mailer->useFileTransport ?? false);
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
            $msg = $mailer->compose(['html' => 'booklet-mail-html'], ['m' => $m, 'qr' => $qr])
                ->setFrom(\common\components\mail\MailAccounts::from($sender, 'notify.mail_account'))->setTo($to)->setSubject($subject)->setTextBody(implode("\n", $plain));
            foreach (array_merge($file !== null ? [$file] : [], $more) as $f) { // текст и ссылка — в самом письме, буклет — ещё и файлом; приложения — файлами
                $msg->attachContent($f['data'], ['fileName' => $f['name'], 'contentType' => $f['mime']]);
            }
            $ok = $msg->send();
            $why = $ok ? '' : EmailSender::mailLog($mark);
        } catch (\Throwable $e) {
            $ok = false;
            $why = mb_strimwidth($e->getMessage(), 0, 300, '…');
        } finally {
            unset($view->params['mailTitle'], $view->params['mailFooter'], $view->params['mailWarn'], $view->params['mailContacts']);
            Yii::$app->language = $prevLang;
        }

        return ['ok' => (bool) $ok, 'error' => $ok ? null : Tr::fmt('Почтовый компонент не принял письмо: {why}', ['why' => $why !== '' ? $why : Tr::src('причину см. в логе приложения (runtime/logs)')]), 'fileTransport' => $toFile];
    }

    /** Отправка из окна буклета: сразу, с записью в историю уведомлений (без пароля). */
    private static function deliver(Patient $patient, string $ref, string $to, string $subject, array $m, string $lang, string $kind, ?array $file = null, array $more = []): void
    {
        $r = self::send($patient, $to, $subject, $m, $lang, $file, $more);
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
