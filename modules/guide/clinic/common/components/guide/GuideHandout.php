<?php
// namespace common\components\guide

declare(strict_types=1);

namespace common\components\guide;

use common\components\handout\HandoutDoc;
use common\components\i18n\Tr;
use common\models\Patient;
use common\models\PatientEvent;
use common\models\PortalServer;
use Yii;
use yii\helpers\Html;

/**
 * Инструкция для пациента в окне «Печать и отправка» (точка handout.doc, тип `guide`): страницы текста (деление «===»), блок помощи внизу каждой
 * страницы; можно приложить к другим документам (буклет входа). Текст — настройки guide.* (Guide).
 */
final class GuideHandout implements HandoutDoc
{
    private const STYLE = <<<'CSS'
.gd h1 { font-size: 16pt; margin: 2px 0 6px; color: #0b7a5d; }
.gd h2 { font-size: 13pt; margin: 4mm 0 1.5mm; color: #0b7a5d; }
.gd h3 { font-size: 11pt; margin: 3mm 0 1mm; }
.gd p { margin: 0 0 1.5mm; }
.gd ol, .gd ul { margin: 0 0 1.5mm; padding-left: 6mm; }
.gd li { margin: 0 0 .6mm; }
.gd em { font-style: normal; color: #55645f; }
.gd a { color: #0b7a5d; }
.gd table { border-collapse: collapse; margin: 0 0 2mm; }
.gd th, .gd td { border: 1px solid #cfe3dc; padding: 2px 6px; }
.gd-help { padding: 2.5mm 4mm; border: 1.5px solid #0f9d78; border-radius: 8px; }
.gd-help h1, .gd-help h2, .gd-help h3 { font-size: 11pt; margin: 0 0 1mm; color: #0b7a5d; }
.gd-help p { margin: 0; }
CSS;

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
        return ['portal' => self::portalUrl()];
    }

    public function title(array $ctx, string $lang): string
    {
        return Guide::title($lang);
    }

    public function pages(array $ctx, string $lang): array
    {
        $out = [];
        foreach (Guide::pages($lang, $ctx['portal']) as $i => $html) {
            $out[] = '<div class="gd">' . ($i === 0 ? '<h1>' . Html::encode(Guide::title($lang)) . '</h1>' : '') . $html . '</div>';
        }

        return $out;
    }

    public function foot(array $ctx, string $lang): string
    {
        $help = Guide::help($lang, $ctx['portal']);

        return $help === '' ? '' : '<div class="gd-help">' . $help . '</div>';
    }

    public function style(): string
    {
        return self::STYLE;
    }

    public function mail(array $ctx, string $lang): array
    {
        $help = Guide::help($lang, $ctx['portal']);
        $plain = trim(preg_replace('/^[ \t]*={3,}[ \t]*$/m', '', Guide::markdown($lang, $ctx['portal'])) ?? '');

        return [
            'view' => 'guide-mail-html', 'params' => ['pages' => Guide::pages($lang, $ctx['portal']), 'help' => $help],
            'text' => $plain . "\n\n" . trim(strip_tags($help)), 'title' => Guide::title($lang), 'warn' => '', 'footer' => null,
            'log' => Guide::title($lang), 'ref' => 'guide',
        ];
    }

    public function attachable(): bool
    {
        return true;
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
