<?php
// namespace common\components\cabinet

declare(strict_types=1);

namespace common\components\cabinet;

use common\components\handout\HandoutDoc;
use common\components\handout\tpl\TplDoc;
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
final class CabinetLoginHandout implements HandoutDoc, \common\components\handout\HandoutOwnLayout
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
            $d = Booklet::context($patient);

            return ['d' => $d, 'tpl' => BookletDocs::login($d)];
        } catch (CabinetActionException $e) {
            throw new HandoutException($e->getMessage());
        }
    }

    public function title(array $ctx, string $lang): string
    {
        return $this->doc($ctx)->title($lang);
    }

    public function pages(array $ctx, string $lang): array
    {
        return $this->doc($ctx)->pages($lang);
    }

    public function foot(array $ctx, string $lang): string
    {
        return $this->doc($ctx)->foot($lang);
    }

    public function style(): string
    {
        return TplDoc::css();
    }

    public function mail(array $ctx, string $lang): array
    {
        return $this->doc($ctx)->mail($lang, 'cabinet');
    }

    /** Документ конструктора «Буклет входа» с данными пациента (один на окно: листы трёх языков, письмо). */
    private function doc(array $ctx): TplDoc
    {
        return $ctx['tpl'] ?? BookletDocs::login($ctx['d']);
    }

    public function attachable(): bool
    {
        return false;
    }

    public function attachDefault(string $place): bool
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
