<?php

declare(strict_types=1);

namespace common\components\cabinet;

use common\components\mail\MailAccounts;
use common\components\handout\Handout;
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
 * отправляется сразу, причина отказа видна администратору) и письмо пациенту «исследование готово» (отправляет воркер уведомлений). Ко всем трём письмам прикладываются документы с attachable() (инструкция для пациента, PDF): отмеченные в окне, а без выбора (воркер, API) — включённые для автоматических писем (HandoutDoc::attachDefault). В истории уведомлений пароль — точками.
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
        $extra = self::attachments('study-booklet', $patient, $lang, $opt['attach'] ?? null);
        [$to, $saved] = $toMe ? [[CabinetMailTo::staffAddress()], ''] : CabinetMailTo::recipients($patient, $opt);
        $subject = CabinetMailTo::subject($tpl->title($lang));
        if ($toMe) {
            return self::copyToStaff($patient, $to[0], $subject, $tpl, $lang, $file, $extra);
        }
        foreach ($to as $address) {
            self::deliver($patient, $studyUid, $address, $subject, $tpl, $lang, 'booklet', $file, $extra);
        }
        PatientEvent::study((int) $patient->id, $studyUid, 'booklet_mail', Tr::src('буклет исследования отправлен на почту пациента'));

        return self::sentText($to, $file) . self::attachedText($extra) . $saved;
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
        $extra = self::attachments('cabinet-login', $patient, $lang, $opt['attach'] ?? null);
        [$to, $saved] = $toMe ? [[CabinetMailTo::staffAddress()], ''] : CabinetMailTo::recipients($patient, $opt);
        $subject = CabinetMailTo::subject($tpl->title($lang));
        if ($toMe) {
            return self::copyToStaff($patient, $to[0], $subject, $tpl, $lang, $file, $extra);
        }
        foreach ($to as $address) {
            self::deliver($patient, 'cabinet', $address, $subject, $tpl, $lang, 'booklet', $file, $extra);
        }
        PatientEvent::cabinet((int) $patient->id, 'booklet_mail', Tr::src('буклет входа отправлен на почту пациента'));

        return self::sentText($to, $file) . self::attachedText($extra) . $saved;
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
        Handout::reset(); // воркер живёт долго: модули могли включить или выключить после прошлого прохода
        $extra = self::attachments('study-booklet', $patient, $lang, null); // приложения, включённые для автоматических писем (инструкция: guide.attach_auto)
        $r = self::send((string) $n->address, $subject, $tpl, $lang, null, $extra);
        if ($r['ok']) { // в истории уведомлений — то, что ушло (пароль точками — у буклета исследования его нет)
            $n->updateAttributes(['subject' => mb_substr($subject, 0, 255), 'text' => trim($tpl->renderer($lang, ['mask' => true])->text() . "\n" . implode("\n", array_column($extra, 'name')))]);
        }

        return $r;
    }

    /**
     * Приложения к письму буклета — документы окна «Печать и отправка» с attachable() (инструкция для пациента) PDF-файлами, на языке письма.
     * $chosen — отмеченные в окне (сотрудник мог снять галочку; нужно право на документ) или null — выбора не было (воркер, API, автоотправка):
     * приложения, включённые для автоматических писем (HandoutDoc::attachDefault(ATTACH_AUTO)). Приложение не собралось (модуль выключен,
     * PDF не вышел) — письмо с буклетом уходит без него (причина — в журнал приложения, категория handout): буклет важнее вложения.
     *
     * @param string[]|null $chosen
     * @return list<array{data:string,name:string,mime:string}>
     */
    private static function attachments(string $type, Patient $patient, string $lang, ?array $chosen): array
    {
        $files = [];
        foreach (Handout::docs() as $t => $a) {
            if ($t === $type || !$a->attachable()) {
                continue;
            }
            if ($chosen === null ? !$a->attachDefault(HandoutDoc::ATTACH_AUTO) : (!in_array($t, $chosen, true) || !Handout::can($a))) {
                continue;
            }
            try {
                $files[] = HandoutPdf::file($a, $patient, $a->context($patient, []), $lang, 'pdf');
            } catch (\Throwable $e) {
                Yii::warning('Приложение «' . $t . '» не добавлено к письму (пациент ' . (int) $patient->id . '): ' . $e->getMessage(), 'handout');
            }
        }

        return $files;
    }

    /** Добавка к сообщению сотруднику: какие приложения ушли ('' — никаких). @param list<array{data:string,name:string,mime:string}> $extra */
    private static function attachedText(array $extra): string
    {
        return $extra === [] ? '' : ' ' . Yii::t('medadmin', 'Во вложении: {files}.', ['files' => implode(', ', array_column($extra, 'name'))]);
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
    private static function copyToStaff(Patient $patient, string $to, string $subject, TplDoc $tpl, string $lang, ?array $file = null, array $extra = []): string
    {
        $r = self::send($to, $subject, $tpl, $lang, $file, $extra);
        if (!$r['ok']) {
            throw new CabinetActionException((string) Tr::out((string) $r['error']));
        }

        $text = $file === null ? Yii::t('medadmin', 'Письмо с буклетом отправлено вам: {email}.', ['email' => $to])
            : Yii::t('medadmin', 'Письмо с буклетом ({format}) отправлено вам: {email}.', ['email' => $to, 'format' => strtoupper(pathinfo($file['name'], PATHINFO_EXTENSION))]);

        return $text . self::attachedText($extra);
    }

    /**
     * Отправить письмо-документ: HTML целиком от конструктора (картинки — вложениями), текст письма — от него же.
     * $file — сам документ файлом (pdf/jpg), $extra — другие приложения (инструкция пациенту).
     *
     * @param list<array{data:string,name:string,mime:string}> $extra
     * @return array{ok:bool,error:?string,fileTransport:bool}
     */
    private static function send(string $to, string $subject, TplDoc $tpl, string $lang, ?array $file = null, array $extra = []): array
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
            foreach ($extra as $f) {
                $msg->attachContent($f['data'], ['fileName' => $f['name'], 'contentType' => $f['mime']]);
            }
            $ok = $msg->send();
            $why = $ok ? '' : MailAccounts::logSince($mark);
        } catch (\Throwable $e) {
            $ok = false;
            $why = mb_strimwidth($e->getMessage(), 0, 300, '…');
        }

        return ['ok' => (bool) $ok, 'error' => $ok ? null : Tr::fmt('Почтовый компонент не принял письмо: {why}', ['why' => $why !== '' ? $why : Tr::src('причину см. в логе приложения (runtime/logs)')]), 'fileTransport' => $toFile];
    }

    /** Отправка из окна буклета: сразу, с записью в историю уведомлений (пароль — точками). */
    private static function deliver(Patient $patient, string $ref, string $to, string $subject, TplDoc $tpl, string $lang, string $kind, ?array $file = null, array $extra = []): void
    {
        $r = self::send($to, $subject, $tpl, $lang, $file, $extra);
        if (!$r['ok']) {
            throw new CabinetActionException((string) Tr::out((string) $r['error']));
        }
        (new Notification([
            'patient_id' => (int) $patient->id, 'channel' => Notification::EMAIL, 'ref_uid' => $ref, 'kind' => $kind . '-' . (int) (microtime(true) * 1000), 'address' => $to,
            'subject' => $subject, 'text' => trim($tpl->renderer($lang, ['mask' => true])->text() . "\n" . implode("\n", array_column($extra, 'name'))), 'status' => Notification::SENT, 'attempts' => 1, 'created_at' => time(), 'sent_at' => time(),
            // как у воркера рассылки: почта пишет в файл — письмо «отправлено», но с предупреждением
            'error' => $r['fileTransport'] ? 'ВНИМАНИЕ: почта пишет письма в файл (useFileTransport=true) — наружу не отправлено.' : null,
        ]))->save(false);
    }
}
