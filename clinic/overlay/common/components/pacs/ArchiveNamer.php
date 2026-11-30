<?php

declare(strict_types=1);

namespace common\components\pacs;

/**
 * Имя файла архива: латиница, цифры и «-», без кириллицы и персональных данных — из него видно, что внутри, и оно годится для ссылки.
 * Вид: <МОДАЛЬНОСТЬ>_<ГГГГММДД>[_<описание латиницей>]_<случайный суффикс>, например CT_20261102_ogk_k3f9x2.zip.
 * Случайный суффикс делает ссылку непредсказуемой.
 */
final class ArchiveNamer
{
    private const TOKEN_ALPHABET = 'abcdefghjkmnpqrstuvwxyz23456789';
    private const SLUG_MAX = 24;

    /** Украинская/русская кириллица → латиница (упрощённая транслитерация для имён файлов; «г» → g, чтобы читались и русские сокращения вроде ОГК). */
    private const MAP = [
        'а' => 'a', 'б' => 'b', 'в' => 'v', 'г' => 'g', 'ґ' => 'g', 'д' => 'd', 'е' => 'e', 'є' => 'ie', 'ж' => 'zh', 'з' => 'z',
        'и' => 'y', 'і' => 'i', 'ї' => 'i', 'й' => 'i', 'к' => 'k', 'л' => 'l', 'м' => 'm', 'н' => 'n', 'о' => 'o', 'п' => 'p',
        'р' => 'r', 'с' => 's', 'т' => 't', 'у' => 'u', 'ф' => 'f', 'х' => 'kh', 'ц' => 'ts', 'ч' => 'ch', 'ш' => 'sh', 'щ' => 'shch',
        'ь' => '', 'ю' => 'iu', 'я' => 'ia', 'ы' => 'y', 'э' => 'e', 'ъ' => '', 'ё' => 'e', "'" => '', 'ʼ' => '', '’' => '',
    ];

    /** Транслитерация и приведение к виду «строчные латиница и цифры через дефис». */
    public static function slug(?string $text, int $max = self::SLUG_MAX): string
    {
        $text = mb_strtolower(trim((string) $text));
        $text = strtr($text, self::MAP);
        $text = preg_replace('/[^a-z0-9]+/', '-', $text) ?? '';
        $text = trim($text, '-');
        if (strlen($text) > $max) {
            $text = rtrim(substr($text, 0, $max), '-');
        }

        return $text;
    }

    public static function token(int $length = 6): string
    {
        $t = '';
        $max = strlen(self::TOKEN_ALPHABET) - 1;
        for ($i = 0; $i < $length; $i++) {
            $t .= self::TOKEN_ALPHABET[random_int(0, $max)];
        }

        return $t;
    }

    public const DEFAULT_TEMPLATE = '{modality}_{date}_{desc}_{token}';
    private const MAX_LENGTH = 100;

    /** Параметры шаблона (настройка archive.name_template). */
    public const PLACEHOLDERS = ['modality', 'date', 'time', 'year', 'desc', 'studyid', 'accession', 'patient', 'token'];

    /**
     * Имя по шаблону: {modality} {date} {time} {year} {desc} {studyid} {accession} {patient} {token}.
     * Всё, что не латиница/цифры, заменяется; пустые параметры не оставляют «_» подряд; без {token} суффикс добавляется в конец
     * (ссылка не должна быть угадываемой); длина ограничена, суффикс не обрезается.
     *
     * @param array<string,mixed> $study mods_in_study, study_datetime, study_desc, study_id, accession_no, pat_id
     * @param string|null $token суффикс (для проверки); по умолчанию случайный
     */
    public static function name(array $study, ?string $token = null, ?string $template = null): string
    {
        $template = trim((string) $template) !== '' ? trim((string) $template) : self::DEFAULT_TEMPLATE;
        $token = $token ?? self::token();

        $mod = strtoupper(trim(preg_replace('/[^A-Za-z0-9]+/', '-', (string) ($study['mods_in_study'] ?? '')) ?? '', '-'));
        $dt = (string) ($study['study_datetime'] ?? '');
        $hasDate = preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2}):(\d{2}))?/', $dt, $m) === 1;
        $values = [
            'modality' => $mod !== '' ? substr($mod, 0, 12) : 'STUDY',
            'date' => $hasDate ? $m[1] . $m[2] . $m[3] : 'nodate',
            'time' => $hasDate && isset($m[4]) ? $m[4] . $m[5] . $m[6] : '',
            'year' => $hasDate ? $m[1] : '',
            'desc' => self::slug($study['study_desc'] ?? null),
            'studyid' => self::slug($study['study_id'] ?? null, 16),
            'accession' => self::slug($study['accession_no'] ?? null, 20),
            'patient' => self::slug($study['pat_id'] ?? null, 20),
            'token' => $token,
        ];
        $hadToken = str_contains($template, '{token}');
        $name = (string) preg_replace_callback('/\{([a-z]+)\}/', static fn (array $x) => $values[$x[1]] ?? '', $template);
        $name = preg_replace('/[^A-Za-z0-9_\-]+/', '', $name) ?? '';
        $name = preg_replace('/([_\-])[_\-]+/', '$1', $name) ?? '';
        $name = trim($name, '_-');
        if (!$hadToken) {
            $name = ($name !== '' ? $name . '_' : '') . $token;
        }
        if (strlen($name) > self::MAX_LENGTH) {
            // суффикс сохраняем и переносим в конец: обрезаем остальное
            $rest = trim(str_replace($token, '', $name), '_-');
            $name = rtrim(substr($rest, 0, self::MAX_LENGTH - strlen($token) - 1), '_-') . '_' . $token;
        }

        return $name !== '' ? $name : $token;
    }
}
