<?php

declare(strict_types=1);

namespace common\components\pacs;

/**
 * Помощники скачивания и упаковки: ключи запроса исследования (ТЗ И-12, И-14), проверка AE Title и UID утилитой dcmdir (dcm4che2).
 * Само скачивание выполняет Python dicomtools (PyDicom); команды собираются массивом (без оболочки), значения проверяются здесь.
 *
 * Ключи запроса — все доступные, чтобы совпадение было точным (И-14): StudyInstanceUID, StudyDate (ГГГГММДД), StudyTime (ЧЧММСС),
 * ModalitiesInStudy (значение как в mods_in_study, например PT\CT; на уровне исследования DICOM ключ называется так, а не Modality), PatientID (pat_id исследования, включая суффикс), StudyID, AccessionNumber;
 * пустые значения не передаются. Разрешённые SOP-классы — из cuids_in_study.
 */
final class DicomQuery
{
    public static function validUid(string $uid): bool
    {
        return strlen($uid) <= 64 && preg_match('/^[0-9]+(\.[0-9]+)*$/', $uid) === 1;
    }

    public static function validAet(string $aet): bool
    {
        return preg_match('/^[A-Za-z0-9_.\-]{1,16}$/', $aet) === 1;
    }

    /**
     * Ключи запроса из строки исследования PACS (study + patient.pat_id), по формату И-14.
     *
     * @param array<string,mixed> $study study_iuid, study_datetime, mods_in_study, pat_id, study_id, accession_no
     * @return array<string,string> имя ключа => значение (только непустые)
     */
    public static function keys(array $study): array
    {
        $dt = trim((string) ($study['study_datetime'] ?? ''));
        $date = $time = '';
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2}):(\d{2}))?/', $dt, $m) === 1) {
            $date = $m[1] . $m[2] . $m[3];
            $time = isset($m[4]) ? $m[4] . $m[5] . $m[6] : '';
        }
        $keys = [
            'StudyInstanceUID' => trim((string) ($study['study_iuid'] ?? '')),
            'StudyDate' => $date,
            'StudyTime' => $time,
            'ModalitiesInStudy' => trim((string) ($study['mods_in_study'] ?? '')),
            'PatientID' => trim((string) ($study['pat_id'] ?? '')),
            'StudyID' => trim((string) ($study['study_id'] ?? '')),
            'AccessionNumber' => trim((string) ($study['accession_no'] ?? '')),
        ];
        foreach ($keys as $k => $v) {
            if ($v === '' || preg_match('/[\x00-\x1F]/', $v) === 1 || strlen($v) > 128) {
                unset($keys[$k]);
            }
        }

        return $keys;
    }

    /** SOP-классы из cuids_in_study (в dcm4chee 2.x — через обратную косую черту); неверные UID отбрасываются. @return string[] */
    public static function cuids(?string $cuidsInStudy): array
    {
        $out = [];
        foreach (preg_split('/[\\\\,;\s]+/', (string) $cuidsInStudy, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $c) {
            if (self::validUid($c)) {
                $out[$c] = true;
            }
        }

        return array_map('strval', array_keys($out));
    }

    /** Команда одной строкой для журнала (точная команда запуска — И-15). */
    public static function printable(array $argv): string
    {
        return implode(' ', array_map(static fn (string $a) => preg_match('/^[A-Za-z0-9_@:.,=\/+\-]+$/', $a) === 1 ? $a : escapeshellarg($a), $argv));
    }
}
