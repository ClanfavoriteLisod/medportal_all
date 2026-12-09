<?php
// namespace common\components\cabinet

declare(strict_types=1);

namespace common\components\cabinet;

use common\components\handout\HandoutDoc;
use common\components\handout\HandoutException;
use common\components\i18n\PortalLang;
use common\components\i18n\Tr;
use common\models\Patient;
use common\models\PatientEvent;
use Yii;

/**
 * Буклет входа в кабинет в окне «Печать и отправка» (точка handout.doc, тип `cabinet-login`): QR-код и ссылка входа, адрес портала, логин и временный пароль.
 * Плагин мягкий: модуль «Печать и отправка» выключен — кнопки «Печать буклета» нет, остальной кабинет работает (буклет в API — Booklet, BookletMail).
 */
final class CabinetLoginHandout implements HandoutDoc
{
    public function permission(): string
    {
        return 'cabinet.login';
    }

    public function labels(): array
    {
        return [
            'title' => Yii::t('medadmin', 'Печать буклета'),
            'toPatient' => Yii::t('medadmin', 'Отправить буклет пациенту'),
            'toMe' => Yii::t('medadmin', 'Отправить буклет на вашу почту'),
            'hint' => Yii::t('medadmin', 'В письме — текст буклета и ссылка; PDF или JPG — тот же буклет файлом во вложении.'),
        ];
    }

    public function context(Patient $patient, array $params): array
    {
        $cabinet = $patient->cabinet;
        if ($cabinet === null) {
            throw new HandoutException(Yii::t('medadmin', 'У пациента нет кабинета на портале.'));
        }
        if ($cabinet->linkKey() === null && $cabinet->tempPassword() === null) {
            throw new HandoutException(Yii::t('medadmin', 'Нечего печатать и отправлять: сначала выдайте пациенту пароль или ссылку для входа.'));
        }
        try {
            return ['d' => Booklet::context($patient)];
        } catch (CabinetActionException $e) {
            throw new HandoutException($e->getMessage());
        }
    }

    public function title(array $ctx, string $lang): string
    {
        return PortalLang::t('Личный кабинет пациента', [], $lang);
    }

    public function pages(array $ctx, string $lang): array
    {
        return [BookletSheet::sheet(BookletSheet::cabinet($ctx['d'], $lang))];
    }

    public function foot(array $ctx, string $lang): string
    {
        return '<div class="bk-printed">' . \yii\helpers\Html::encode(PortalLang::t('Распечатано {date}', ['date' => date('d.m.Y')], $lang)) . '</div>';
    }

    public function style(): string
    {
        return BookletSheet::STYLE;
    }

    public function mail(array $ctx, string $lang): array
    {
        $m = BookletSheet::cabinet($ctx['d'], $lang);

        return [
            'view' => 'booklet-mail-html', 'params' => ['m' => $m, 'qr' => BookletMail::qrPngs($m)], 'text' => implode("\n", BookletMail::plainLines($m)),
            'title' => (string) $m['title'], 'warn' => (string) $m['warn'], 'footer' => '', 'log' => implode("\n", BookletMail::logLines($m)), 'ref' => 'cabinet',
        ];
    }

    public function attachable(): bool
    {
        return false;
    }

    public function logged(Patient $patient, array $ctx, string $what): void
    {
        if ($what === 'print') {
            PatientEvent::cabinet((int) $patient->id, 'booklet', Tr::src('распечатан буклет с данными для входа'));
        } elseif ($what === 'mail') {
            PatientEvent::cabinet((int) $patient->id, 'booklet_mail', Tr::src('буклет входа отправлен на почту пациента'));
        }
    }
}
