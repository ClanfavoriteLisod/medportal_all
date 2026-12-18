<?php

declare(strict_types=1);

namespace common\components\mis;

use Medportal\Mis\PatientRecord;

/**
 * Строгая проверка идентичности перед автоматическим объединением персон.
 *
 * Сравнивает фамилию, имя, отчество, дату рождения и пол входящей карточки со всеми известными карточками обеих персон (spec/PATIENT-MERGE.md, 4.2).
 * Для объединения и «Привязать» — строго: фамилия, имя, дата и отчество (если есть в обеих карточках) совпадают как написаны (без учёта регистра, ё/е
 * и апострофа); украинское и русское написание — разные (Іван ≠ Иван, Григорівна ≠ Григоровна): такие пары — на ручную проверку.
 * Для проверочного отчёта (дубли без связи, $loose) — мягко: Іван = Иван, отчество по основе (Григорович = Григорівна = Григоровна).
 * Имя целиком отличает близнецов. Неполные (нет фамилии, имени или даты) или противоречивые данные запрещают автоматический merge.
 */
final class PatientIdentityMatcher
{
    /**
     * @param PatientRecord $incoming новая/обновляемая карточка из МИС
     * @param array[] $candidateCards карточки уже существующей персоны
     * @param array[] $otherCards карточки второй персоны
     */
    public function canMerge(PatientRecord $incoming, array $candidateCards, array $otherCards, bool $loose = false): bool
    {
        $incomingIdentity = self::fromRecord($incoming);
        if ($incomingIdentity === null) {
            return false;
        }

        $left = [$incomingIdentity];
        foreach ($candidateCards as $card) {
            $identity = self::fromCard($card);
            if ($identity !== null) {
                $left[] = $identity;
            }
        }

        $right = [];
        foreach ($otherCards as $card) {
            $identity = self::fromCard($card);
            if ($identity !== null) {
                $right[] = $identity;
            }
        }

        if ($right === []) {
            return false;
        }

        return self::compatibleSets($left, $right, $loose);
    }

    /**
     * Проверка уже существующих персон для общего merge workflow.
     * Обе стороны должны иметь хотя бы одну полноценную пару «фамилия + дата рождения».
     */
    public static function canMergeCards(array $leftCards, array $rightCards, bool $loose = false): bool
    {
        $left = [];
        foreach ($leftCards as $card) {
            $identity = self::fromCard($card);
            if ($identity !== null) {
                $left[] = $identity;
            }
        }
        $right = [];
        foreach ($rightCards as $card) {
            $identity = self::fromCard($card);
            if ($identity !== null) {
                $right[] = $identity;
            }
        }

        return $left !== [] && $right !== [] && self::compatibleSets($left, $right, $loose);
    }

    /**
     * Есть связь в МИС (рабочей или старой) — сравнивать ФИО мягко (Іван = Иван, Григорьевна = Григорівна)? Настройка
     * mis.loose_identity_linked (spec/PATIENT-MERGE.md, 4.2, 1д); фамилия, дата рождения и пол — как всегда. Без связи — строго.
     */
    public static function looseLinked(): bool
    {
        if (self::$looseLinked === null) {
            $v = class_exists('Yii', false) && \Yii::$app !== null && \Yii::$app->has('settings') ? \Yii::$app->settings->get('mis.loose_identity_linked') : null;
            self::$looseLinked = $v === null ? true : (bool) $v;
        }

        return self::$looseLinked;
    }

    private static ?bool $looseLinked = null;

    /** Перечитать настройки (воркер — после каждого прохода). */
    public static function reset(): void
    {
        self::$looseLinked = null;
        self::$junk = null;
    }

    /** Ключ «фамилия|имя (мягко)|дата рождения» карточки (для поиска возможных дублей); неполная карточка — null. */
    public static function identityKey(array $card): ?string
    {
        $identity = self::fromCard($card);

        return $identity === null ? null : $identity['surname'] . '|' . $identity['nameLoose'] . '|' . $identity['dob'];
    }

    private static function compatibleSets(array $left, array $right, bool $loose = false): bool
    {
        $n = $loose ? 'nameLoose' : 'name';
        $pt = $loose ? 'patronymicLoose' : 'patronymic';
        if ($left === [] || $right === []) {
            return false;
        }
        foreach ($left as $a) {
            foreach ($right as $b) {
                if ($a['surname'] !== $b['surname'] || $a[$n] !== $b[$n] || $a['dob'] !== $b['dob']) {
                    return false;
                }
                if ($a[$pt] !== '' && $b[$pt] !== '' && $a[$pt] !== $b[$pt]) {
                    return false;
                }
                if ($a['sex'] !== null && $b['sex'] !== null && $a['sex'] !== $b['sex']) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Чем расходятся карточки двух сторон по тем же правилам, что canMergeCards (для причины в «Проблемных карточках МИС»).
     * Поля: surname, name, patronymic, dob, sex — значения как в карточках; missing — у стороны нет фамилии, имени или даты рождения.
     *
     * @return array<string, array{left:string, right:string}> поле => значения левой и правой стороны (через запятую, без повторов)
     */
    public static function differences(array $leftCards, array $rightCards, bool $loose = false): array
    {
        $side = static fn (array $cards): array => array_values(array_filter(array_map([self::class, 'fromCard'], $cards)));
        [$left, $right] = [$side($leftCards), $side($rightCards)];
        if ($left === [] || $right === []) {
            return ['missing' => ['left' => $left === [] ? '!' : '', 'right' => $right === [] ? '!' : '']];
        }
        $n = $loose ? 'nameLoose' : 'name';
        $pt = $loose ? 'patronymicLoose' : 'patronymic';
        $out = [];
        $add = static function (string $field, array $a, array $b) use (&$out): void {
            $out[$field]['left'][$a['raw'][$field]] = true;
            $out[$field]['right'][$b['raw'][$field]] = true;
        };
        foreach ($left as $a) {
            foreach ($right as $b) {
                if ($a['surname'] !== $b['surname']) {
                    $add('surname', $a, $b);
                }
                if ($a[$n] !== $b[$n]) {
                    $add('name', $a, $b);
                }
                if ($a[$pt] !== '' && $b[$pt] !== '' && $a[$pt] !== $b[$pt]) {
                    $add('patronymic', $a, $b);
                }
                if ($a['dob'] !== $b['dob']) {
                    $add('dob', $a, $b);
                }
                if ($a['sex'] !== null && $b['sex'] !== null && $a['sex'] !== $b['sex']) {
                    $add('sex', $a, $b);
                }
            }
        }

        return array_map(static fn (array $v): array => ['left' => implode(', ', array_keys($v['left'])), 'right' => implode(', ', array_keys($v['right']))], $out);
    }

    private static function fromRecord(PatientRecord $record): ?array
    {
        return self::normalize((string) $record->fullname, $record->dob, $record->sex);
    }

    private static function fromCard(array $card): ?array
    {
        return self::normalize(
            (string) ($card['fullname'] ?? ''),
            isset($card['dob']) ? (string) $card['dob'] : null,
            isset($card['sex']) ? (string) $card['sex'] : null
        );
    }

    private static function normalize(string $fullname, ?string $dob, ?string $sex): ?array
    {
        $fullname = self::cleanFullname($fullname);
        if ($fullname === '' || $dob === null || trim($dob) === '') {
            return null;
        }

        // В источниках МИС ФИО формируется в порядке «фамилия имя отчество».
        $parts = preg_split('/\s+/u', $fullname, -1, PREG_SPLIT_NO_EMPTY);
        if (!$parts) {
            return null;
        }

        $surname = self::normalizeSurname($parts[0]);
        $name = isset($parts[1]) ? self::exactWord($parts[1]) : '';
        $patronymic = isset($parts[2]) ? self::exactWord($parts[2]) : '';
        $date = self::normalizeDate($dob);
        if ($surname === '' || $name === '' || $date === null) {
            return null;
        }

        $normalizedSex = self::normalizeSex($sex);

        return ['surname' => $surname, 'name' => $name, 'patronymic' => $patronymic, 'dob' => $date, 'sex' => $normalizedSex,
            'nameLoose' => self::normalizeName($parts[1]), 'patronymicLoose' => isset($parts[2]) ? self::patronymicStem($parts[2]) : '',
            'raw' => ['surname' => $parts[0], 'name' => $parts[1], 'patronymic' => $parts[2] ?? '', 'dob' => $date, 'sex' => trim((string) $sex)]];
    }

    /** @var string|null мусорные символы из настройки (кэш на процесс) */
    private static ?string $junk = null;

    /**
     * ФИО перед разбором на слова: без части в скобках (прежняя фамилия: «Терлецька (Веркаш)») и без мусорных символов
     * (настройка mis.name_junk_chars: «Володимирівна&»), пробелы — по одному. Иначе слово в скобках или отдельный символ сдвигают имя и отчество.
     */
    public static function cleanFullname(string $fullname): string
    {
        $s = (string) preg_replace('/\([^)]*\)?/u', ' ', $fullname);
        $junk = self::junkChars();
        if ($junk !== '') {
            $s = (string) preg_replace('/[' . preg_quote($junk, '/') . ']/u', ' ', $s);
        }

        return trim((string) preg_replace('/\s+/u', ' ', $s));
    }

    /** Мусорные символы ФИО (настройка mis.name_junk_chars; без приложения — значение по умолчанию). */
    public static function junkChars(): string
    {
        if (self::$junk === null) {
            $default = '&*#№"«»_.,;:!?+=/\\|<>~^%$@[]{}';
            $v = class_exists('Yii', false) && \Yii::$app !== null && \Yii::$app->has('settings') ? \Yii::$app->settings->get('mis.name_junk_chars') : null;
            self::$junk = $v === null ? $default : (string) $v;
            self::$junk = str_replace(['-', "'", '’', 'ʼ', '`'], '', self::$junk); // дефис и апостроф — части слов
        }

        return self::$junk;
    }

    /** Имя или отчество как написано (строго): без регистра, ё = е, без апострофа. */
    private static function exactWord(string $word): string
    {
        $w = strtr(mb_strtolower(trim($word), 'UTF-8'), ['ё' => 'е', "'" => '', '’' => '', 'ʼ' => '', '`' => '']);

        return (string) preg_replace('/[^\p{L}-]/u', '', $w);
    }

    /** Имя или отчество для мягкого сравнения (отчёт): регистр, буквы, которые в украинском и русском написании одного имени разные (Іван = Иван), без апострофа и ь. */
    private static function normalizeName(string $word): string
    {
        $w = mb_strtolower(trim($word), 'UTF-8');
        $w = strtr($w, ['і' => 'и', 'ї' => 'и', 'ы' => 'и', 'є' => 'е', 'э' => 'е', 'ё' => 'е', 'ґ' => 'г', 'ь' => '', "'" => '', '’' => '', 'ʼ' => '', '`' => '']);

        return (string) preg_replace('/[^\p{L}-]/u', '', $w);
    }

    /** Основа отчества без окончания (Григорович = Григорівна = Григоровна, Сергійович = Сергеевич, Васильович = Васильевна). */
    private static function patronymicStem(string $word): string
    {
        $w = self::normalizeName($word);
        $w = (string) preg_replace('/(йович|ович|евич|ивич|ич|ивна|овна|евна|ична|инична)$/u', '', $w);

        return (string) preg_replace('/[аеиоуйя]+$/u', '', $w);
    }

    private static function normalizeSurname(string $surname): string
    {
        $surname = mb_strtolower(trim($surname), 'UTF-8');
        $surname = strtr($surname, [
            'ё' => 'е',
            '’' => '',
            '‘' => '',
            'ʼ' => '',
            "'" => '', // Дем'яненко = Демяненко
            '‐' => '-',
            '‑' => '-',
            '–' => '-',
            '—' => '-',
        ]);
        $surname = preg_replace('/[^\p{L}\p{N}-]+/u', '', $surname) ?? '';

        return $surname;
    }

    private static function normalizeDate(string $date): ?string
    {
        $date = trim($date);
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', substr($date, 0, 10));
        $errors = \DateTimeImmutable::getLastErrors();
        if ($parsed === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            return null;
        }

        return $parsed->format('Y-m-d') === substr($date, 0, 10) ? $parsed->format('Y-m-d') : null;
    }

    private static function normalizeSex(?string $sex): ?string
    {
        $sex = mb_strtoupper(trim((string) $sex), 'UTF-8');
        if ($sex === '') {
            return null;
        }

        return match ($sex) {
            'M', 'М', 'MALE', 'Ч', 'ЧОЛ', 'ЧОЛОВІЧА' => 'M',
            'F', 'Ж', 'FEMALE', 'ЖІН', 'ЖІНОЧА' => 'F',
            default => 'X:' . $sex,
        };
    }
}
