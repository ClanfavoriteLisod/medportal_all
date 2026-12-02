<?php

declare(strict_types=1);

namespace common\components\document;

/**
 * Ключи объектов в хранилище «данные»: patient/<ИД пациента в МИС>/study/<имя>.zip (архивы) и patient/<ИД в МИС>/docs/<uid>-v<N>.<расширение> (документы).
 * ИД — основной идентификатор пациента из МИС (patient.moid, например 133252). Символы вне латиницы, цифр, «_» и «-» заменяются на «_»; если ИД пуст —
 * используется внутренний номер вида id<номер>, чтобы ключ не терял связь с пациентом. Ключ уже выгруженного файла хранится в базе и не пересчитывается.
 */
final class StorageKeys
{
    public static function patient(?string $misId, int $patientId): string
    {
        $seg = trim((string) preg_replace('/[^A-Za-z0-9_\-]+/', '_', trim((string) $misId)), '_');

        return $seg !== '' ? mb_substr($seg, 0, 64) : 'id' . max(0, $patientId);
    }

    public static function archive(?string $misId, int $patientId, string $name): string
    {
        return 'patient/' . self::patient($misId, $patientId) . '/study/' . $name . '.zip';
    }

    public static function document(?string $misId, int $patientId, string $uid, int $version, string $ext): string
    {
        return 'patient/' . self::patient($misId, $patientId) . '/docs/' . $uid . '-v' . $version . '.' . $ext;
    }
}
