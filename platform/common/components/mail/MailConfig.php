<?php

declare(strict_types=1);

namespace common\components\mail;

use Yii;
use yii\base\BootstrapInterface;
use yii\base\Component;
use yii\mail\MailerInterface;

/**
 * Компонент `mailer` приложения — ящик по умолчанию модуля «Почта» (mail_account), когда mail.source = db.
 * Подключается как компонент `mailConfig` + bootstrap раньше MailerBootstrap ядра (common/config/project.php приложения): тот регистрирует
 * в DI уже подменённый `mailer`, поэтому и письма ядра (сброс пароля …) уходят через ящик по умолчанию. Core не меняется.
 * В режиме file, без ящиков или при ошибке — прежний `mailer` из файла конфигурации.
 */
class MailConfig extends Component implements BootstrapInterface
{
    /** @var array{mailer:mixed,smsMailer:mixed,di:mixed}|null определения из файла конфигурации до подмены */
    private static ?array $file = null;

    public function bootstrap($app)
    {
        self::fileDefinitions();
        if ($app->has('mailer', true)) {
            Yii::warning('Почта: компонент mailer создан раньше bootstrap mailConfig — ящики из backend для него не применены.', 'mail');

            return;
        }
        $original = $app->getComponents(true)['mailer'] ?? null;
        $app->set('mailer', static function () use ($original): MailerInterface {
            try {
                if (MailAccounts::source() === 'db' && ($a = MailAccounts::account()) !== null) {
                    return MailAccounts::build($a);
                }
            } catch (\Throwable $e) {
                Yii::error('Почта: ящик по умолчанию не применён, используется mailer из файла: ' . $e->getMessage(), 'mail');
            }

            try {
                return Yii::createObject($original ?? MailerInterface::class);
            } catch (\Throwable $e) {
                // в файле почты уже нет (перенесена в ящики), а ящиков нет: письма — в runtime/mail, наружу не уходят
                Yii::error('Почта: нет ни ящика по умолчанию, ни mailer в файле — письма пишутся в runtime/mail: ' . $e->getMessage(), 'mail');

                return Yii::createObject(['class' => \yii\symfonymailer\Mailer::class, 'viewPath' => '@common/mail', 'useFileTransport' => true]);
            }
        });
    }

    /**
     * Определения почты из файла конфигурации (для переноса в ящики): компоненты mailer, smsMailer и singleton MailerInterface в DI.
     *
     * @return array{mailer:mixed,smsMailer:mixed,di:mixed}
     */
    public static function fileDefinitions(): array
    {
        if (self::$file === null) {
            $components = Yii::$app->getComponents(true); // true — определения (false в Yii — только уже созданные объекты)
            $di = Yii::$container->getDefinitions()[MailerInterface::class] ?? null;
            self::$file = [
                'mailer' => $components['mailer'] ?? null,
                'smsMailer' => $components['smsMailer'] ?? null,
                'di' => $di,
            ];
        }

        return self::$file;
    }
}
