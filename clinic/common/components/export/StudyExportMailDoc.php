<?php
// namespace common\components\export

declare(strict_types=1);

namespace common\components\export;

use common\components\handout\tpl\TplSource;

/**
 * Письмо «Исследования для описания» — документ конструктора (код `study-export-mail`; модуль «Печать и отправка» → Шаблоны документов):
 * письмо сотруднику-получателю выгрузки со ссылкой на архив. Вид — как у остальных писем (шапка с логотипом, оформление конструктора).
 */
final class StudyExportMailDoc implements TplSource
{
    public const CODE = 'study-export-mail';

    public function title(): string
    {
        return 'Письмо «Исследования для описания»';
    }

    public function description(): string
    {
        return 'Письмо сотруднику со ссылкой на архив исследований для описания (вкладка карточки «Выгрузка для описания», «Мои выгрузки» → «Письмо ещё раз»).';
    }

    public function vars(): array
    {
        return [
            'patient' => 'ФИО пациента', 'moid' => 'MOID пациента', 'dob' => 'дата рождения', 'count' => 'сколько исследований',
            'studies' => 'список исследований (по строке: дата, модальность, описание)', 'link' => 'ссылка на архив', 'until' => 'до какого числа доступен архив',
            'size' => 'размер архива', 'author' => 'кто сделал выгрузку', 'comment' => 'комментарий к выгрузке', 'today' => 'сегодняшняя дата',
            'documents' => 'список документов для врача (по строке: имя файла)', 'docs_folder' => 'папка документов в архиве',
        ];
    }

    public function flags(): array
    {
        return ['comment' => 'есть комментарий', 'until' => 'у ссылки есть срок', 'author' => 'известно, кто сделал выгрузку', 'documents' => 'в архиве есть документы для врача'];
    }

    public function sample(): array
    {
        return [
            'vars' => [
                'patient' => 'Іваненко Іван Іванович', 'moid' => '67295', 'dob' => '18.10.1985', 'count' => '2',
                'studies' => "- 29.12.2023 MR — SPINE ADULT SPINE\n- 19.03.2026 US", 'link' => 'https://dmz.example/get.php?f=67295_20261213.zip&h=…',
                'until' => date('d.m.Y H:i', strtotime('+3 days')), 'size' => '45,6 МБ', 'author' => 'Петренко Олена', 'comment' => 'Порівняти з попереднім МРТ',
                'documents' => "- Направлення від 01.12.2026.pdf\n- Висновок МРТ 2023.pdf", 'docs_folder' => 'Документи',
            ],
            'flags' => ['comment' => true, 'until' => true, 'author' => true, 'documents' => true],
            'contacts' => ['phones' => [], 'admin' => null],
        ];
    }

    public function defaultDocument(): array
    {
        return json_decode((string) file_get_contents(__DIR__ . '/documents/study-export-mail.json'), true) ?: [];
    }
}
