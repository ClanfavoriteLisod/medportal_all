<?php
// namespace common\components\video

declare(strict_types=1);

namespace common\components\video;

use common\models\VideoSource;

/**
 * Файл записи в источнике: безопасный путь (только внутри папки источника), отпечаток для поиска «тот же файл», сверка фамилии в пути с пациентом.
 */
final class VideoFiles
{
    /** Сколько читать с начала и с конца файла для отпечатка. */
    public const FINGERPRINT_CHUNK = 4 * 1024 * 1024;

    /**
     * Полный путь файла источника по относительному; null — вне папки источника, не файл записи или его нет.
     */
    public static function resolve(VideoSource $s, string $rel): ?string
    {
        $rel = ltrim(str_replace('\\', '/', $rel), '/');
        if ($rel === '' || str_contains($rel, "\0") || preg_match('#(^|/)\.\.?(/|$)#', $rel)) {
            return null;
        }
        if (!in_array(strtolower(pathinfo($rel, PATHINFO_EXTENSION)), $s->extensionList(), true)) {
            return null;
        }
        $base = $s->path();
        if ($base === '') {
            return null;
        }
        $root = realpath($base);
        $full = realpath($base . '/' . $rel);
        if ($root === false || $full === false || !str_starts_with($full, rtrim($root, '/') . '/') || !is_file($full)) {
            return null;
        }

        return $full;
    }

    /** Отпечаток файла: «размер:sha1(первые 4 МБ + последние 4 МБ)». */
    public static function fingerprint(string $full): ?string
    {
        $size = @filesize($full);
        $fh = @fopen($full, 'rb');
        if ($size === false || $fh === false) {
            return null;
        }
        try {
            $ctx = hash_init('sha1');
            hash_update($ctx, (string) fread($fh, self::FINGERPRINT_CHUNK));
            if ($size > self::FINGERPRINT_CHUNK) {
                fseek($fh, max(self::FINGERPRINT_CHUNK, $size - self::FINGERPRINT_CHUNK));
                hash_update($ctx, (string) fread($fh, self::FINGERPRINT_CHUNK));
            }

            return $size . ':' . hash_final($ctx);
        } finally {
            fclose($fh);
        }
    }

    /**
     * Совпадает ли фамилия в пути с пациентом (врачи иногда называют папку фамилией): null — в пути нет слов-имён,
     * true — есть слово, похожее на фамилию пациента, false — слова есть, но фамилии пациента среди них нет (предупреждение).
     *
     * @param string[] $fullnames ФИО пациента из карточек МИС
     */
    public static function nameMatch(string $rel, array $fullnames): ?bool
    {
        $words = [];
        foreach (preg_split('/[^\p{L}]+/u', pathinfo($rel, PATHINFO_DIRNAME) . '/' . pathinfo($rel, PATHINFO_FILENAME), -1, PREG_SPLIT_NO_EMPTY) as $w) {
            $n = self::norm($w);
            if (mb_strlen($n) >= 3 && !in_array($n, ['rec', 'sdi', 'record', 'video', 'mov', 'clip', 'new', 'copy', 'копия'], true) && preg_match('/[а-я]/u', $n) || (mb_strlen($n) >= 4 && preg_match('/^[a-z]+$/', $n) && !in_array($n, ['record', 'video', 'clip', 'copy', 'endo', 'scan'], true))) {
                $words[] = $n;
            }
        }
        if ($words === []) {
            return null;
        }
        $surnames = [];
        foreach ($fullnames as $fn) {
            $first = preg_split('/\s+/u', trim((string) $fn), -1, PREG_SPLIT_NO_EMPTY)[0] ?? '';
            if (mb_strlen($first) >= 2) {
                $surnames[] = self::norm($first);
                $surnames[] = self::norm(self::latin($first));
            }
        }
        if ($surnames === []) {
            return null;
        }
        foreach ($words as $w) {
            foreach ($surnames as $s) {
                $k = min(5, mb_strlen($s), mb_strlen($w));
                if ($k >= 3 && mb_substr($w, 0, $k) === mb_substr($s, 0, $k) && abs(mb_strlen($w) - mb_strlen($s)) <= 3) {
                    return true;
                }
            }
        }

        return false;
    }

    /** Нижний регистр, украинские и русские буквы приводятся к общим (і/и, є/е, ґ/г, ё/е…), без апострофов. */
    private static function norm(string $w): string
    {
        return strtr(mb_strtolower($w), ['і' => 'и', 'ї' => 'и', 'й' => 'и', 'ы' => 'и', 'є' => 'е', 'ё' => 'е', 'э' => 'е', 'ґ' => 'г', 'ь' => '', 'ъ' => '', "'" => '', '’' => '']);
    }

    /** Простая латиница для фамилии (папку могли назвать латиницей). */
    private static function latin(string $w): string
    {
        return strtr(mb_strtolower($w), [
            'а' => 'a', 'б' => 'b', 'в' => 'v', 'г' => 'h', 'ґ' => 'g', 'д' => 'd', 'е' => 'e', 'є' => 'ie', 'ё' => 'e', 'ж' => 'zh', 'з' => 'z', 'и' => 'y',
            'і' => 'i', 'ї' => 'i', 'й' => 'i', 'к' => 'k', 'л' => 'l', 'м' => 'm', 'н' => 'n', 'о' => 'o', 'п' => 'p', 'р' => 'r', 'с' => 's', 'т' => 't',
            'у' => 'u', 'ф' => 'f', 'х' => 'kh', 'ц' => 'ts', 'ч' => 'ch', 'ш' => 'sh', 'щ' => 'shch', 'ь' => '', 'ъ' => '', 'ы' => 'y', 'э' => 'e', 'ю' => 'iu', 'я' => 'ia',
        ]);
    }
}
