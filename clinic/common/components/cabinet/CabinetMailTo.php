<?php
// namespace common\components\cabinet

declare(strict_types=1);

namespace common\components\cabinet;

use common\components\mail\MailAccounts;
use common\models\Patient;
use Yii;

/**
 * Кому и от кого письма пациенту из окна печати и отправки (буклеты, инструкция): адреса кабинета (все отмеченные, один из списка, новый —
 * с сохранением в кабинете), адрес сотрудника для «отправить мне», проверка отправителя, тема с названием системы, параметры запроса окна.
 */
final class CabinetMailTo
{
    /** Параметры отправки из запроса окна печати и отправки / API: format, recipient, email, save, lang, attach (приложения: список; null — по умолчанию). */
    public static function options(\yii\web\Request $r): array
    {
        return [
            'format' => (string) $r->getBodyParam('format', 'letter'),
            'recipient' => (string) $r->getBodyParam('recipient', 'all'),
            'email' => (string) $r->getBodyParam('email', ''),
            'save' => in_array($r->getBodyParam('save'), [true, 1, '1', 'true'], true),
            'lang' => $r->getBodyParam('lang') !== null ? (string) $r->getBodyParam('lang') : null,
            // null — выбора не было (API, автоотправка): приложения для автоматических писем (HandoutDoc::attachDefault); из окна всегда приходит attach_set — выбор сотрудника
            'attach' => $r->getBodyParam('attach_set') === null && $r->getBodyParam('attach') === null ? null
                : array_values(array_filter(array_map('strval', (array) $r->getBodyParam('attach', [])))),
        ];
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
                    CabinetEmails::saveEmails($patient, $on, $email);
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

    public static function assertSender(): void
    {
        if (!filter_var(\common\components\mail\MailAccounts::sender('email.sender', 'notify.mail_account'), FILTER_VALIDATE_EMAIL)) {
            throw new CabinetActionException(Yii::t('medadmin', 'Не задан адрес отправителя писем (настройка email.sender).'));
        }
    }

    public static function subject(string $title): string
    {
        $app = trim((string) Yii::$app->settings->get('app.name'));

        return MailAccounts::cleanLine(($app !== '' ? '[' . $app . '] ' : '') . $title);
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

    /** @return string[] получатели «на все адреса» (EmailRecipientRule); письмо уходит на каждый */
    public static function addresses(Patient $patient): array
    {
        $to = $patient->cabinet !== null ? \common\components\email\EmailRecipientRule::for($patient)['to'] : []; // личные → сотрудника → личный администратор (spec/PATIENT-EMAIL.md)
        if ($to === []) {
            throw new CabinetActionException(Yii::t('medadmin', 'У пациента не указан адрес электронной почты: внесите его в кабинете пациента.'));
        }
        if (!filter_var(\common\components\mail\MailAccounts::sender('email.sender', 'notify.mail_account'), FILTER_VALIDATE_EMAIL)) {
            throw new CabinetActionException(Yii::t('medadmin', 'Не задан адрес отправителя писем (настройка email.sender).'));
        }

        return $to;
    }
}
