<?php

declare(strict_types=1);

namespace common\components\mail;

use common\models\MailAccount;
use Yii;
use yii\mail\MailerInterface;

/**
 * Почтовые ящики модуля «Почта» (mail_account) → почтовые компоненты \yii\symfonymailer\Mailer.
 *
 *   mail.source = db    — компонент `mailer` приложения = ящик по умолчанию (MailConfig); письма пациентам и сотрудникам —
 *                         ящик notify.mail_account (пусто — по умолчанию); SMS — ящик sms.mail_account (пусто — по умолчанию).
 *   mail.source = file  — как раньше: `mailer` и `smsMailer` из файла конфигурации сервера.
 */
final class MailAccounts
{
    /** @var array<string,MailerInterface> код ящика => компонент (на время запроса / прохода воркера) */
    private static array $mailers = [];

    public static function source(): string
    {
        return Yii::$app->settings->get('mail.source') === 'db' ? 'db' : 'file';
    }

    /** @return array<string,string> код => подпись, для выбора ящика в настройках ('' — ящик по умолчанию) */
    public static function options(): array
    {
        $out = ['' => '— ящик по умолчанию —'];
        try {
            foreach (MailAccount::find()->orderBy(['is_default' => SORT_DESC, 'title' => SORT_ASC])->all() as $a) {
                $out[$a->code] = $a->label() . ($a->is_default ? ' — по умолчанию' : '');
            }
        } catch (\Throwable $e) {
            // таблицы ещё нет
        }

        return $out;
    }

    /** Ящик по коду; пустой или неизвестный код — ящик по умолчанию; нет ни одного — null. */
    public static function account(?string $code = null): ?MailAccount
    {
        try {
            if ($code !== null && $code !== '' && ($a = MailAccount::findOne(['code' => $code])) !== null) {
                return $a;
            }

            return MailAccount::find()->orderBy(['is_default' => SORT_DESC, 'id' => SORT_ASC])->one();
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** Почтовый компонент ящика. */
    public static function build(MailAccount $a): MailerInterface
    {
        $config = [
            'class' => \yii\symfonymailer\Mailer::class,
            'viewPath' => '@common/mail',
            'useFileTransport' => $a->transport === MailAccount::TRANSPORT_FILE,
        ];
        if ($a->transport === MailAccount::TRANSPORT_SMTP) {
            $config['transport'] = $a->transportConfig();
        }

        return Yii::createObject($config);
    }

    /** Почтовый компонент ящика по коду (с кэшем); в режиме file или без ящиков — компонент `mailer` приложения. */
    public static function mailer(?string $code = null): MailerInterface
    {
        if (self::source() !== 'db') {
            return Yii::$app->mailer;
        }
        $a = self::account($code);
        if ($a === null) {
            return Yii::$app->mailer;
        }
        $key = $a->code . ':' . $a->updated_at;

        return self::$mailers[$key] ??= self::build($a);
    }

    /** Почта для писем пациентам и сотрудникам (notify.mail_account). */
    public static function forEmail(): MailerInterface
    {
        return self::mailer((string) Yii::$app->settings->get('notify.mail_account'));
    }

    /**
     * Адрес отправителя: настройка ($setting, если задана), иначе адрес выбранного ящика (режим db).
     *
     * @param string $setting email.sender | sms.sender
     * @param string $accountSetting notify.mail_account | sms.mail_account
     */
    public static function sender(string $setting, string $accountSetting): string
    {
        $sender = trim((string) Yii::$app->settings->get($setting));
        if ($sender === '' && self::source() === 'db') {
            $sender = (string) (self::account((string) Yii::$app->settings->get($accountSetting))?->from_email ?? '');
        }

        return $sender;
    }

    /**
     * Отправитель для setFrom(): с именем ящика, если адрес — адрес ящика и имя задано.
     *
     * @return string|array<string,string>
     */
    public static function from(string $address, string $accountSetting)
    {
        if (self::source() === 'db' && ($a = self::account((string) Yii::$app->settings->get($accountSetting))) !== null
            && $a->from_name !== '' && strcasecmp($a->from_email, $address) === 0) {
            return [$address => $a->from_name];
        }

        return $address;
    }

    /** Сбросить кэш компонентов (после правки ящика). */
    public static function reset(): void
    {
        self::$mailers = [];
    }
}
