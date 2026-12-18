<?php
// namespace common\components\guide

declare(strict_types=1);

namespace common\components\guide;

use common\components\handout\HandoutDoc;
use Medportal\Templates\Tpl\TplDoc;
use common\components\i18n\Tr;
use common\models\Patient;
use common\models\PatientEvent;
use Medportal\PortalLink\Models\PortalServer;
use Yii;

/**
 * Инструкция для пациента в окне «Печать и отправка» (точка handout.doc, тип `guide`): документ конструктора `guide` (GuideDoc) — листы, низ листа,
 * письмо; можно приложить к другим документам (буклет входа).
 */
final class GuideHandout implements HandoutDoc, \common\components\handout\HandoutOwnLayout
{
    public function permission(): string
    {
        return 'guide.send';
    }

    public function labels(): array
    {
        return [
            'title' => Yii::t('medadmin', 'Инструкция для пациента'),
            'toPatient' => Yii::t('medadmin', 'Отправить инструкцию пациенту'),
            'toMe' => Yii::t('medadmin', 'Отправить инструкцию на вашу почту'),
            'hint' => Yii::t('medadmin', 'В письме — текст инструкции; PDF или JPG — она же файлом во вложении.'),
            'attach' => Yii::t('medadmin', 'Приложить инструкцию для пациента'),
        ];
    }

    public function context(Patient $patient, array $params): array
    {
        return ['portal' => self::portalUrl(), 'tpl' => GuideDoc::doc($patient)];
    }

    public function title(array $ctx, string $lang): string
    {
        return $ctx['tpl']->title($lang);
    }

    public function pages(array $ctx, string $lang): array
    {
        return $ctx['tpl']->pages($lang);
    }

    public function foot(array $ctx, string $lang): string
    {
        return $ctx['tpl']->foot($lang);
    }

    public function style(): string
    {
        return TplDoc::css();
    }

    public function mail(array $ctx, string $lang): array
    {
        return $ctx['tpl']->mail($lang, 'guide');
    }

    public function attachable(): bool
    {
        return true;
    }

    /** Настройки модуля: guide.attach_print (окно печати), guide.attach_send (окно отправки на почту), guide.attach_auto (письма без окна). */
    public function attachDefault(string $place): bool
    {
        $key = ['print' => 'guide.attach_print', 'send' => 'guide.attach_send', 'auto' => 'guide.attach_auto'][$place] ?? null;

        return $key !== null && (bool) Yii::$app->settings->get($key);
    }

    public function logged(Patient $patient, array $ctx, string $what): void
    {
        if ($what === 'mail') {
            PatientEvent::cabinet((int) $patient->id, 'guide_mail', Tr::src('инструкция для пациента отправлена на почту'));
        }
    }

    /** Адрес портала для {portal}: сервер портала клиники (со слешем в конце) или пусто. */
    public static function portalUrl(): string
    {
        $url = rtrim(trim((string) (PortalServer::current()?->url ?? '')), '/');

        return $url === '' ? '' : $url . '/';
    }
}
