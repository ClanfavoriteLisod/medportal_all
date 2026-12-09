<?php

declare(strict_types=1);

namespace common\components\cabinet;

use common\components\email\EmailSender;
use common\components\handout\HandoutDoc;
use common\components\handout\HandoutException;
use common\components\handout\HandoutPdf;
use common\components\handout\tpl\TplDoc;
use common\components\i18n\PortalLang;
use common\components\i18n\Tr;
use common\models\Notification;
use common\models\Patient;
use common\models\PatientEvent;
use Yii;

/**
 * Письма в виде буклета — документы конструктора («Буклет входа», «Буклет исследования»; вид и тексты правят в backend → Модули → Печать и отправка →
 * Шаблоны документов): то же, что печатная страница, письмом. Три письма: буклет входа и буклет исследования (кнопка «Отправить на почту» в окне буклета и API —
 * отправляется сразу, причина отказа видна администратору) и письмо пациенту «исследование готово» (отправляет воркер уведомлений). В истории уведомлений пароль — точками.
 */
final class BookletMail
{
    /**
     * Буклет исследования на почту (кнопки окна буклета).
     *
     * @param array{format?:string,recipient?:string,email?:string,save?:bool,lang?:string} $opt
     *   format — letter (только письмо), pdf, jpg (письмо + тот же буклет файлом); recipient — all (все отмеченные адреса кабинета), адрес из списка кабинета
     *   или new (адрес из `email`; save — запомнить его в кабинете); lang — язык буклета (как выбран в окне), иначе язык пациента
     * @throws CabinetActionException нет адреса, подтверждения, срока хранения или ссылки; почта не приняла письмо
     */
    public static function study(Patient $patient, string $studyUid, bool $toMe = false, array $opt = []): string
    {
        $d = StudyBooklet::context($patient, $studyUid);
        $lang = PortalLang::normalize($opt['lang'] ?? null) ?? PortalLang::of($patient->language);
        $tpl = BookletDocs::study($d);
        $file = self::file(new StudyBookletHandout(), $patient, ['d' => $d, 'uid' => $studyUid, 'tpl' => $tpl], $lang, (string) ($opt['format'] ?? 'letter'));
        [$to, $saved] = $toMe ? [[CabinetMailTo::staffAddress()], ''] : CabinetMailTo::recipients($patient, $opt);
        $subject = CabinetMailTo::subject($tpl->title($lang));
        if ($toMe) {
            return self::copyToStaff($patient, $to[0], $subject, $tpl, $lang, $file);
        }
        foreach ($to as $address) {
            self::deliver($patient, $studyUid, $address, $subject, $tpl, $lang, 'booklet', $file);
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
        $tpl = BookletDocs::login($d);
        $file = self::file(new CabinetLoginHandout(), $patient, ['d' => $d, 'tpl' => $tpl], $lang, (string) ($opt['format'] ?? 'letter'));
        [$to, $saved] = $toMe ? [[CabinetMailTo::staffAddress()], ''] : CabinetMailTo::recipients($patient, $opt);
        $subject = CabinetMailTo::subject($tpl->title($lang));
        if ($toMe) {
            return self::copyToStaff($patient, $to[0], $subject, $tpl, $lang, $file);
        }
        foreach ($to as $address) {
            self::deliver($patient, 'cabinet', $address, $subject, $tpl, $lang, 'booklet', $file);
        }
        PatientEvent::cabinet((int) $patient->id, 'booklet_mail', Tr::src('буклет входа отправлен на почту пациента'));

        return self::sentText($to, $file) . $saved;
    }

    /** Параметры отправки из запроса окна буклета / API: format, recipient, email, save, lang (CabinetMailTo::options). */
    public static function options(\yii\web\Request $r): array
    {
        return CabinetMailTo::options($r);
    }

    /**
     * Письмо пациенту, когда исследование готово: буклет исследования с гостевой ссылкой (отправляет воркер уведомлений; тема — из шаблона).
     *
     * @return array{ok:bool,error:?string,fileTransport:bool}|null null — буклет собрать нельзя (ссылки на исследование ещё нет, срок вышел): воркер повторит позже
     */
    public static function studyNotice(Notification $n): ?array
    {
        $patient = Patient::findOne((int) $n->patient_id);
        if ($patient === null) {
            return null;
        }
        try {
            GuestLinks::ensure($patient, (string) $n->ref_uid); // гостевая ссылка на исследование — та же, что у буклета
            $tpl = BookletDocs::study(StudyBooklet::context($patient, (string) $n->ref_uid));
        } catch (CabinetActionException) {
            return null;
        }
        $lang = PortalLang::of($patient->language);
        $subject = CabinetMailTo::subject($tpl->title($lang));
        $r = self::send((string) $n->address, $subject, $tpl, $lang);
        if ($r['ok']) { // в истории уведомлений — то, что ушло (пароль точками — у буклета исследования его нет)
            $n->updateAttributes(['subject' => mb_substr($subject, 0, 255), 'text' => $tpl->renderer($lang, ['mask' => true])->text()]);
        }

        return $r;
    }

    /** Буклет файлом для письма (pdf/jpg) или null — только письмо. @return array{data:string,name:string,mime:string}|null */
    private static function file(HandoutDoc $doc, Patient $patient, array $ctx, string $lang, string $format): ?array
    {
        if (!in_array($format, HandoutPdf::FORMATS, true)) {
            return null;
        }
        try {
            return HandoutPdf::file($doc, $patient, $ctx, $lang, $format);
        } catch (HandoutException $e) {
            throw new CabinetActionException($e->getMessage());
        }
    }

    private static function sentText(array $to, ?array $file): string
    {
        return $file === null
            ? Yii::t('medadmin', 'Письмо с буклетом отправлено: {email}.', ['email' => implode(', ', $to)])
            : Yii::t('medadmin', 'Письмо с буклетом ({format}) отправлено: {email}.', ['email' => implode(', ', $to), 'format' => strtoupper(pathinfo($file['name'], PATHINFO_EXTENSION))]);
    }

    /** Копия буклета сотруднику: письмо уходит сразу, в историю уведомлений и события пациента не пишется (пациенту ничего не отправлено). */
    private static function copyToStaff(Patient $patient, string $to, string $subject, TplDoc $tpl, string $lang, ?array $file = null): string
    {
        $r = self::send($to, $subject, $tpl, $lang, $file);
        if (!$r['ok']) {
            throw new CabinetActionException((string) Tr::out((string) $r['error']));
        }

        return $file === null ? Yii::t('medadmin', 'Письмо с буклетом отправлено вам: {email}.', ['email' => $to])
            : Yii::t('medadmin', 'Письмо с буклетом ({format}) отправлено вам: {email}.', ['email' => $to, 'format' => strtoupper(pathinfo($file['name'], PATHINFO_EXTENSION))]);
    }

    /**
     * Отправить письмо-документ: HTML целиком от конструктора (картинки — вложениями), текст письма — от него же.
     *
     * @return array{ok:bool,error:?string,fileTransport:bool}
     */
    private static function send(string $to, string $subject, TplDoc $tpl, string $lang, ?array $file = null): array
    {
        $sender = \common\components\mail\MailAccounts::sender('email.sender', 'notify.mail_account');
        if ($sender === '' || filter_var($sender, FILTER_VALIDATE_EMAIL) === false) {
            return ['ok' => false, 'error' => Tr::src('Не задан корректный адрес отправителя (email.sender).'), 'fileTransport' => false];
        }
        if (filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
            return ['ok' => false, 'error' => Tr::src('Некорректный адрес получателя.'), 'fileTransport' => false];
        }
        $mailer = \common\components\mail\MailAccounts::forEmail();
        $toFile = (bool) ($mailer->useFileTransport ?? false);
        $mark = count(Yii::getLogger()->messages);
        try {
            $msg = $mailer->compose();
            $msg->setHtmlBody($tpl->renderer($lang, ['embed' => static fn (string $data, string $mime, string $name): string => $msg->embedContent($data, ['fileName' => $name, 'contentType' => $mime])])->mail());
            $msg->setFrom(\common\components\mail\MailAccounts::from($sender, 'notify.mail_account'))->setTo($to)->setSubject($subject)->setTextBody($tpl->renderer($lang)->text());
            if ($file !== null) { // текст и ссылка — в самом письме, буклет — ещё и файлом
                $msg->attachContent($file['data'], ['fileName' => $file['name'], 'contentType' => $file['mime']]);
            }
            $ok = $msg->send();
            $why = $ok ? '' : EmailSender::mailLog($mark);
        } catch (\Throwable $e) {
            $ok = false;
            $why = mb_strimwidth($e->getMessage(), 0, 300, '…');
        }

        return ['ok' => (bool) $ok, 'error' => $ok ? null : Tr::fmt('Почтовый компонент не принял письмо: {why}', ['why' => $why !== '' ? $why : Tr::src('причину см. в логе приложения (runtime/logs)')]), 'fileTransport' => $toFile];
    }

    /** Отправка из окна буклета: сразу, с записью в историю уведомлений (пароль — точками). */
    private static function deliver(Patient $patient, string $ref, string $to, string $subject, TplDoc $tpl, string $lang, string $kind, ?array $file = null): void
    {
        $r = self::send($to, $subject, $tpl, $lang, $file);
        if (!$r['ok']) {
            throw new CabinetActionException((string) Tr::out((string) $r['error']));
        }
        (new Notification([
            'patient_id' => (int) $patient->id, 'channel' => Notification::EMAIL, 'ref_uid' => $ref, 'kind' => $kind . '-' . (int) (microtime(true) * 1000), 'address' => $to,
            'subject' => $subject, 'text' => $tpl->renderer($lang, ['mask' => true])->text(), 'status' => Notification::SENT, 'attempts' => 1, 'created_at' => time(), 'sent_at' => time(),
        ]))->save(false);
    }
}
