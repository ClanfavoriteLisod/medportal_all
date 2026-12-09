<?php
// namespace common\components\cabinet

declare(strict_types=1);

namespace common\components\cabinet;

use common\components\handout\tpl\Tpl;
use common\components\handout\tpl\TplDoc;

/** Данные пациента для документов конструктора «Буклет входа» (cabinet-login) и «Буклет исследования» (study). */
final class BookletDocs
{
    /** @param array<string,mixed> $d Booklet::context() */
    public static function login(array $d): TplDoc
    {
        return new TplDoc(Tpl::chosen('cabinet.login_booklet', 'cabinet-login'), [
            'vars' => [
                'name' => (string) $d['name'], 'link' => (string) $d['linkUrl'], 'portal' => $d['base'] !== '' ? $d['base'] : '—',
                'login' => (string) ($d['cabinet']->phone ?: '—'), 'password' => (string) $d['password'],
            ],
            'flags' => ['link' => $d['linkUrl'] !== null, 'password' => $d['password'] !== null],
            'contacts' => $d['contacts'],
        ]);
    }

    /** @param array<string,mixed> $d StudyBooklet::context() */
    public static function study(array $d): TplDoc
    {
        $until = $d['until'] !== null ? date('d.m.Y', (int) $d['until']) : '';

        return new TplDoc(Tpl::chosen('cabinet.study_booklet', 'study'), [
            'vars' => ['name' => (string) $d['name'], 'link' => (string) $d['url'], 'what' => (string) $d['what'], 'date' => (string) $d['date'], 'until' => $until],
            'flags' => ['what' => $d['what'] !== '', 'date' => $d['date'] !== null, 'until' => $until !== ''],
            'contacts' => $d['contacts'],
        ]);
    }
}
