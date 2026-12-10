<?php
// namespace common\components\cabinet

declare(strict_types=1);

namespace common\components\cabinet;

use common\components\handout\HandoutDoc;
use common\components\handout\HandoutException;
use common\components\handout\HandoutOwnLayout;
use common\components\handout\tpl\TplDoc;
use common\components\i18n\Tr;
use common\models\Patient;
use common\models\PatientEvent;
use Yii;

/**
 * Буклет исследования как документ окна печати (страница буклета, PDF/JPG для письма): документ конструктора `study`.
 * Параметр — uid исследования (`p[uid]`). В окно «Печать и отправка» пока не встроен (отдельная страница буклета исследования).
 */
final class StudyBookletHandout implements HandoutDoc, HandoutOwnLayout
{
    public function permission(): string
    {
        return 'study.view';
    }

    public function labels(): array
    {
        return [
            'title' => Yii::t('medadmin', 'Буклет исследования'), 'toPatient' => Yii::t('medadmin', 'Отправить буклет пациенту'),
            'toMe' => Yii::t('medadmin', 'Отправить буклет на вашу почту'), 'hint' => Yii::t('medadmin', 'В письме — текст буклета и ссылка; PDF или JPG — тот же буклет файлом во вложении.'),
        ];
    }

    public function context(Patient $patient, array $params): array
    {
        $uid = (string) ($params['uid'] ?? '');
        try {
            $d = StudyBooklet::context($patient, $uid);
        } catch (CabinetActionException $e) {
            throw new HandoutException($e->getMessage());
        }

        return ['d' => $d, 'uid' => $uid, 'tpl' => BookletDocs::study($d)];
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
        return $ctx['tpl']->mail($lang, (string) $ctx['uid']);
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
            PatientEvent::study((int) $patient->id, (string) $ctx['uid'], 'booklet', Tr::src('распечатан буклет исследования'));
        } elseif ($what === 'mail') {
            PatientEvent::study((int) $patient->id, (string) $ctx['uid'], 'booklet_mail', Tr::src('буклет исследования отправлен на почту пациента'));
        }
    }
}
