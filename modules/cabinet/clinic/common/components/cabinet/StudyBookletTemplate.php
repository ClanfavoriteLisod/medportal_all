<?php
// namespace common\components\cabinet

declare(strict_types=1);

namespace common\components\cabinet;

/** Шаблон буклета исследования (редактор шаблонов, код `study`): он же письмо «исследование готово». */
final class StudyBookletTemplate extends BookletHandoutTemplate
{
    public function title(): string
    {
        return 'Буклет исследования';
    }

    public function description(): string
    {
        return 'Окно буклета исследования (печать, письмо, PDF/JPG), письмо пациенту «исследование готово» и его копия сотрудникам, API.';
    }

    protected function kind(): string
    {
        return 'study';
    }

    protected function sample(string $portal): array
    {
        return ['name' => 'Іваненко Іван Іванович', 'link' => $portal . 'share/Q8wErT5yUi', 'what' => 'КТ органів грудної порожнини', 'date' => date('d.m.Y', strtotime('-2 days')), 'until' => date('d.m.Y', strtotime('+30 days'))];
    }
}
