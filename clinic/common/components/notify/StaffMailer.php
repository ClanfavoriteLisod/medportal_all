<?php

declare(strict_types=1);

namespace common\components\notify;

use common\components\mail\MailAccounts;
use common\components\email\EmailSender;
use common\models\StaffNotification;
use common\models\UserProfile;
use common\components\qr\QrCode;
use Yii;

/**
 * Письма сотрудникам о новых уведомлениях (почта клиники, как у писем пациентам: адрес отправителя — email.sender, SMTP — компонент mailer).
 * Письмо простое, текстовое, без ФИО пациента: только его номер в системе. Отправляет воркер staff-notifier.
 */
final class StaffMailer
{
    /** После скольких неудач письмо получает статус «не удалось». */
    private const MAX_ATTEMPTS = 3;

    /** Можно ли слать письмо этому сотруднику: письма включены в системе и адрес известен (куда присылать — решает StaffPrefs). */
    public static function wanted(int $userId): bool
    {
        return (bool) Yii::$app->settings->get('notify.staff_email') && StaffContacts::email($userId) !== null;
    }

    /** Отправить накопившиеся письма. @return int сколько отправлено */
    public static function sendQueued(int $limit = 30): int
    {
        $rows = StaffNotification::find()->where(['email_status' => 'queued'])->orderBy(['id' => SORT_ASC])->limit($limit)->all();
        $sent = 0;
        $sender = \common\components\mail\MailAccounts::sender('email.sender', 'notify.mail_account');
        $mailer = \common\components\mail\MailAccounts::forEmail();
        foreach ($rows as $n) {
            $to = StaffContacts::email((int) $n->user_id);
            if (!(bool) Yii::$app->settings->get('notify.staff_email') || $to === null) {
                $n->email_status = null; // письмо отключили или адрес пропал, пока оно ждало
                $n->save(false);
                continue;
            }
            if ($sender === '' || filter_var($sender, FILTER_VALIDATE_EMAIL) === false) {
                $n->email_status = 'failed';
                $n->email_error = \common\components\i18n\Tr::src('Не задан корректный адрес отправителя (email.sender).');
                $n->save(false);
                continue;
            }
            $prevLang = Yii::$app->language;
            $mark = count(Yii::getLogger()->messages);
            try {
                $lang = UserProfile::findOne(['user_id' => $n->user_id])->language ?? null;
                Yii::$app->language = is_string($lang) && $lang !== '' ? $lang : 'ru-RU';
                [$subject, $body, $view] = self::compose($n);
                EmailSender::useTemplates($mailer);
                $mv = $mailer->getView();
                $mv->params['mailTitle'] = $view['title'];
                $mv->params['mailFooter'] = $view['foot'];
                try {
                    $ok = $mailer->compose(['html' => 'booklet-mail-html'], ['m' => $view['m'], 'qr' => $view['qr'], 'button' => $view['button']])->setFrom(\common\components\mail\MailAccounts::from($sender, 'notify.mail_account'))->setTo($to)->setSubject($subject)->setTextBody($body)->send();
                } finally {
                    unset($mv->params['mailTitle'], $mv->params['mailFooter']);
                }
                $err = $ok ? null : 'Почтовый компонент не принял письмо' . (($why = MailAccounts::logSince($mark)) !== '' ? ': ' . $why : '');
            } catch (\Throwable $e) {
                $ok = false;
                $err = 'Почта: ' . mb_strimwidth($e->getMessage(), 0, 300, '…');
            } finally {
                Yii::$app->language = $prevLang;
            }
            $n->email_attempts = (int) $n->email_attempts + 1;
            if ($ok) {
                $n->email_status = 'sent';
                $n->email_sent_at = time();
                $n->email_error = null;
                $sent++;
            } else {
                $n->email_error = mb_substr((string) $err, 0, 500);
                $n->email_status = $n->email_attempts >= self::MAX_ATTEMPTS ? 'failed' : 'queued';
            }
            $n->save(false);
        }

        return $sent;
    }

    /** @return array{0:string,1:string,2:array<string,mixed>} тема, текст и данные для шаблона mail/booklet-mail-html (тот же лист, что у буклета); язык приложения уже выставлен */
    public static function compose(StaffNotification $n): array
    {
        $r = StaffNotice::render($n->kind, $n->paramsArray());
        // в консольном воркере Yii::$app->name — значение по умолчанию («Yii2 Core»): название портала берём из настройки app.name
        $appName = trim((string) Yii::$app->settings->get('app.name')) ?: trim((string) Yii::$app->name);
        $subject = MailAccounts::cleanLine(($appName !== '' ? '[' . $appName . '] ' : '') . $r['title']);
        $it = $n->audience === StaffNotification::IT;
        $url = trim((string) Yii::$app->settings->get($it ? 'notify.backend_url' : 'notify.medadmin_url'));
        $url = preg_match('~^https?://~i', $url) === 1 ? $url : '';
        $btn = $it ? Yii::t('medadmin', 'Открыть уведомления') : Yii::t('medadmin', 'Открыть в портале');
        $foot = Yii::t('medadmin', 'Автоматическое уведомление. Выбрать, какие уведомления и куда присылать, можно на странице «Уведомления».');
        // строки «подпись — значение»: пациент первой строкой (ИД в МИС - ФИО, без внутреннего номера) и данные события; без разбивки — один абзац текста
        $facts = [];
        $mis = $n->patient_id ? StaffNotifier::patientLabel((int) $n->patient_id) : '';
        $name = '';
        if ($mis !== '') {
            $name = trim((string) (\common\models\Patient::findOne((int) $n->patient_id)?->fullname ?? ''));
            $facts[] = [Yii::t('medadmin', 'Пациент'), $mis . ($name !== '' ? ' - ' . $name : '')];
        }
        foreach ($r['facts'] as $f) {
            $facts[] = $f;
        }
        $note = $r['facts'] === [] ? $r['text'] : '';
        // тот же вид, что у письма пациенту (BookletSheet::study + mail/booklet-mail-html): для готового исследования — блок исследования с QR-кодом и ссылкой;
        // строка «Пациент» вместо приветствия. Остальные уведомления — один блок с данными события.
        $m = null;
        $qr = [];
        if ($n->kind === 'study.ready' && $n->patient_id && (string) $n->study_iuid !== '') {
            try {
                $patient = \common\models\Patient::findOne((int) $n->patient_id);
                \common\components\cabinet\GuestLinks::ensure($patient, (string) $n->study_iuid);
                $m = \common\components\cabinet\BookletSheet::study(\common\components\cabinet\StudyBooklet::context($patient, (string) $n->study_iuid), \common\components\i18n\PortalLang::of((string) Yii::$app->language));
                $who = $mis !== '' ? $mis . ($name !== '' ? ' - ' . $name : '') : $name;
                $m['title'] = $r['title'];
                $m['name'] = $who;
                $m['hello'] = Yii::t('medadmin', 'Пациент') . ': ' . $who;
                $m['lead'] = '';
                $m['warn'] = '';
                $m['contacts'] = [];
                $m['boxes'][0]['qr'] !== null && $qr[$m['boxes'][0]['qr']] = QrCode::png($m['boxes'][0]['qr'], 5, 3);
            } catch (\Throwable) {
                $m = null; // ссылки на исследование ещё нет — письмо без блока ссылки
            }
        }
        if ($m === null) {
            $boxes = $facts === [] ? [] : [['n' => null, 'title' => '', 'notes' => [], 'qr' => null, 'url' => null, 'after' => null, 'rows' => array_map(static fn (array $f): array => [(string) $f[0], (string) $f[1], false], $facts)]];
            $m = ['title' => $r['title'], 'contacts' => [], 'name' => '', 'hello' => '', 'lead' => $note, 'single' => true, 'wide' => true, 'boxes' => $boxes, 'warn' => ''];
        }

        $text = [$r['title']];
        if ($m['hello'] !== '') {
            $text[] = $m['hello'];
        }
        foreach ($m['boxes'] as $b) {
            $text[] = $b['title'];
            foreach (array_merge($b['notes'], $b['url'] !== null ? [$b['url']] : []) as $line) {
                $text[] = $line;
            }
            foreach ($b['rows'] as [$label, $value]) {
                $text[] = $label . ': ' . $value;
            }
            if ($b['after'] !== null) {
                $text[] = $b['after'];
            }
        }
        if ($m['lead'] !== '') {
            $text[] = $m['lead'];
        }
        if ($url !== '') {
            $text[] = $btn . ': ' . $url;
        }
        $text[] = '--';
        $text[] = $foot;

        return [$subject, implode("\n", $text), ['title' => $r['title'], 'foot' => $foot, 'm' => $m, 'qr' => $qr, 'button' => $url !== '' ? ['url' => $url, 'label' => $btn] : null]];
    }
}
