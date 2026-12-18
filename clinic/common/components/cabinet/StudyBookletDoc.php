<?php
// namespace common\components\cabinet

declare(strict_types=1);

namespace common\components\cabinet;

use Medportal\Templates\Tpl\TplSource;

/** Буклет исследования — документ конструктора (код `study`): страница буклета, письмо «исследование готово», письмо из окна буклета, API. */
final class StudyBookletDoc implements TplSource
{
    public function title(): string
    {
        return 'Буклет исследования';
    }

    public function description(): string
    {
        return 'Буклет исследования (печать, письмо, PDF/JPG), письмо пациенту «исследование готово», API.';
    }

    public function vars(): array
    {
        return ['name' => 'ФИО пациента', 'link' => 'ссылка на исследование (для QR)', 'what' => 'вид исследования (модальность, описание)', 'date' => 'дата исследования', 'until' => 'до какого числа действует ссылка', 'today' => 'сегодняшняя дата'];
    }

    public function flags(): array
    {
        return ['what' => 'вид исследования известен', 'date' => 'дата исследования известна', 'until' => 'у ссылки есть срок'];
    }

    public function sample(): array
    {
        $portal = rtrim((string) (\Medportal\PortalLink\Models\PortalServer::current()?->url ?? ''), '/') ?: 'https://portal.example';

        return [
            'vars' => ['name' => 'Іваненко Іван Іванович', 'link' => $portal . '/share/Q8wErT5yUi', 'what' => 'CT · ОГК', 'date' => date('d.m.Y', strtotime('-2 days')), 'until' => date('d.m.Y', strtotime('+30 days'))],
            'flags' => ['what' => true, 'date' => true, 'until' => true],
            'contacts' => ['phones' => LoginBookletDoc::phones(), 'admin' => ['name' => 'Петренко Олена', 'phone' => '+380 44 000 00 00']],
        ];
    }

    public function defaultDocument(): array
    {
        return json_decode((string) file_get_contents(__DIR__ . '/documents/study.json'), true) ?: [];
    }
}
