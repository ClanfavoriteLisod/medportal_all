<?php

declare(strict_types=1);

namespace common\components\mis;

/**
 * Типы МИС, из которых умеем читать карточки. Новый тип — новый класс источника и строка здесь; подразделений
 * одного типа может быть сколько угодно (у каждого свои подключение, приставка ИД и кодировка).
 */
final class MisTypes
{
    public const NONE = 'none';

    /** @return array<string,array{label:string,class:class-string<MisSourceInterface>,charset:string,dsnHint:string}> */
    public static function all(): array
    {
        return [
            'doctoreleks' => [
                'label' => 'Doctor Eleks (MS SQL)',
                'class' => DoctorEleksSource::class,
                'charset' => CharsetFix::NONE,
                'dsnHint' => 'dblib:version=8.0;host=АДРЕС;charset=UTF-8;dbname=БАЗА',
            ],
            'aria' => [
                'label' => 'ARIA (Sybase ASE)',
                'class' => AriaSource::class,
                'charset' => CharsetFix::CP1252_AS_CP1251,
                'dsnHint' => 'odbc:ИМЯ_ИСТОЧНИКА_ИЗ_ODBC_INI (например odbc:ARIADB2)',
            ],
        ];
    }

    /** @return array<string,string> код => подпись, с пунктом «без импорта» */
    public static function labels(): array
    {
        $labels = [self::NONE => 'Без импорта из МИС'];
        foreach (self::all() as $code => $type) {
            $labels[$code] = $type['label'];
        }

        return $labels;
    }

    /** @return array<string,string> */
    public static function charsets(): array
    {
        return [
            CharsetFix::NONE => 'UTF-8 (без перекодировки)',
            CharsetFix::CP1251 => 'cp1251 (байты как есть; ARIA через dblib)',
            CharsetFix::CP1252_AS_CP1251 => 'cp1251, прочитанная сервером как cp1252 (ARIA через ODBC)',
        ];
    }

    public static function create(string $type, callable $query, int $branchId, string $charset): MisSourceInterface
    {
        $all = self::all();
        if (!isset($all[$type])) {
            throw new \RuntimeException("Неизвестный тип МИС «{$type}».");
        }
        $class = $all[$type]['class'];

        return new $class($query, $branchId, $charset);
    }
}
