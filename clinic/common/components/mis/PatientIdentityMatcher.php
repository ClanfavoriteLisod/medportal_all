<?php

declare(strict_types=1);

namespace common\components\mis;

/**
 * Строгая проверка идентичности перед автоматическим объединением персон.
 *
 * Сравнивает фамилию, первую букву имени, дату рождения и пол входящей карточки со всеми
 * известными карточками обеих персон. Первая буква имени отличает близнецов (одна фамилия и дата).
 * Неполные (нет фамилии, имени или даты) или противоречивые данные запрещают автоматический merge.
 */
final class PatientIdentityMatcher
{
    /**
     * @param PatientRecord $incoming новая/обновляемая карточка из МИС
     * @param array[] $candidateCards карточки уже существующей персоны
     * @param array[] $otherCards карточки второй персоны
     */
    public function canMerge(PatientRecord $incoming, array $candidateCards, array $otherCards): bool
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

        return self::compatibleSets($left, $right);
    }

    /**
     * Проверка уже существующих персон для общего merge workflow.
     * Обе стороны должны иметь хотя бы одну полноценную пару «фамилия + дата рождения».
     */
    public static function canMergeCards(array $leftCards, array $rightCards): bool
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

        return $left !== [] && $right !== [] && self::compatibleSets($left, $right);
    }

    /** Ключ «фамилия|первая буква имени|дата рождения» карточки (для поиска возможных дублей); неполная карточка — null. */
    public static function identityKey(array $card): ?string
    {
        $identity = self::fromCard($card);

        return $identity === null ? null : $identity['surname'] . '|' . $identity['initial'] . '|' . $identity['dob'];
    }

    private static function compatibleSets(array $left, array $right): bool
    {
        if ($left === [] || $right === []) {
            return false;
        }
        foreach ($left as $a) {
            foreach ($right as $b) {
                if ($a['surname'] !== $b['surname'] || $a['initial'] !== $b['initial'] || $a['dob'] !== $b['dob']) {
                    return false;
                }
                if ($a['sex'] !== null && $b['sex'] !== null && $a['sex'] !== $b['sex']) {
                    return false;
                }
            }
        }

        return true;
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
        $fullname = trim(preg_replace('/\s+/u', ' ', $fullname) ?? '');
        if ($fullname === '' || $dob === null || trim($dob) === '') {
            return null;
        }

        // В источниках МИС ФИО формируется в порядке «фамилия имя отчество».
        $parts = preg_split('/\s+/u', $fullname, -1, PREG_SPLIT_NO_EMPTY);
        if (!$parts) {
            return null;
        }

        $surname = self::normalizeSurname($parts[0]);
        $initial = isset($parts[1]) ? self::normalizeInitial($parts[1]) : '';
        $date = self::normalizeDate($dob);
        if ($surname === '' || $initial === '' || $date === null) {
            return null;
        }

        $normalizedSex = self::normalizeSex($sex);

        return ['surname' => $surname, 'initial' => $initial, 'dob' => $date, 'sex' => $normalizedSex];
    }

    /** Первая буква имени; буквы, которые в украинском и русском написании одного имени разные, сводятся к одной (Іван = Иван). */
    private static function normalizeInitial(string $name): string
    {
        $letter = mb_strtolower(mb_substr(trim($name), 0, 1, 'UTF-8'), 'UTF-8');

        return strtr($letter, ['і' => 'и', 'ї' => 'и', 'ы' => 'и', 'є' => 'е', 'э' => 'е', 'ё' => 'е', 'ґ' => 'г']);
    }

    private static function normalizeSurname(string $surname): string
    {
        $surname = mb_strtolower(trim($surname), 'UTF-8');
        $surname = strtr($surname, [
            'ё' => 'е',
            '’' => "'",
            '‘' => "'",
            'ʼ' => "'",
            '‐' => '-',
            '‑' => '-',
            '–' => '-',
            '—' => '-',
        ]);
        $surname = preg_replace('/[^\p{L}\p{N}\'-]+/u', '', $surname) ?? '';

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
