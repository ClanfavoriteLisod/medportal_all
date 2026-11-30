<?php

declare(strict_types=1);

namespace common\components\upload;

use common\components\i18n\Tr;

/**
 * Проверка присланного пациентом файла (без БД и хранилища: путь к скачанному файлу и контекст на входе, решение и отчёт на выходе).
 *
 * Решение: review (проверка пройдена, решает медадмин), rejected (не прошёл проверку архива/документа), duplicate (такое уже есть).
 * В отчёте — технические подробности для медадмина (русский); пациенту — короткая причина (patientReason): русский текст, который портал переводит на язык пациента.
 *
 * Контекст $ctx:
 *   zip       лимиты проверки архива (max_files, max_unpacked_bytes, max_ratio…); zip_password — пароль архива, если пациент его указал
 *   sevenzip  путь к 7-Zip для архивов не ZIP (7z, RAR, TAR…); ZIP проверяется без него
 *   doc       лимиты DocumentInspector (max_bytes, max_pages…)
 *   doc_mode  as_is | normalize
 *   patient   {full_name, dob} — пациент кабинета, для сверки (предупреждения)
 *   known_uids  [StudyInstanceUID => 'pacs'|'upload'] либо функция(array $uids): такой массив — исследования, которые уже есть в PACS или приняты ранее
 *   known_sha   [sha256 => true] — файлы, уже принятые/ожидающие решения
 */
final class UploadProcessor
{
    /**
     * @param array<string,mixed> $ctx
     * @return array{status:string,reason:?string,patientReason:?string,report:array<string,mixed>,sha256:string,studies:string[],normalized_path:?string}
     */
    public static function process(string $kind, string $path, array $ctx): array
    {
        $sha = is_file($path) ? (string) hash_file('sha256', $path) : '';
        $base = ['sha256' => $sha];
        $defaults = ['code' => null, 'reason' => null, 'patientReason' => null, 'studies' => [], 'normalized_path' => null];
        if ($sha !== '' && isset(($ctx['known_sha'] ?? [])[$sha])) {
            return $base + ['status' => UploadStatus::DUPLICATE, 'reason' => Tr::src('Точно такой же файл уже был получен.'), 'patientReason' => Tr::src('Этот файл уже был отправлен ранее.'), 'report' => ['kind' => $kind, 'duplicate' => 'sha256']] + $defaults;
        }
        $r = $kind === UploadStatus::KIND_STUDY ? self::study($path, $ctx, $base) : self::document($path, $ctx, $base);

        return $r + $defaults + ['code' => null];
    }

    private static function study(string $path, array $ctx, array $base): array
    {
        $z = ArchiveInspector::inspect($path, (array) ($ctx['zip'] ?? []), isset($ctx['zip_password']) ? (string) $ctx['zip_password'] : null, isset($ctx['sevenzip']) ? (string) $ctx['sevenzip'] : null);
        $report = ['kind' => 'study', 'encrypted' => $z['encrypted'] ?? 0, 'files' => $z['files'], 'unpacked' => $z['unpacked'], 'compressed' => $z['compressed'], 'dicom_files' => $z['dicom_files'], 'checked_files' => $z['checked_files'],
            'warnings' => $z['warnings'], 'errors' => $z['errors'], 'studies' => array_values($z['studies']), 'patients' => array_values($z['patients'])];
        if (!$z['ok']) {
            $code = preg_match('/пароль не указан|Неверный пароль/u', implode(' ', $z['errors'])) === 1 ? 'password_required' : null;

            return $base + ['status' => UploadStatus::REJECTED, 'reason' => implode(' ', array_slice($z['errors'], 0, 3)), 'patientReason' => self::patientReason($z['errors']), 'report' => $report, 'code' => $code];
        }
        $provider = $ctx['known_uids'] ?? [];
        $known = (array) (is_callable($provider) ? $provider(array_map(static fn($s) => (string) $s['uid'], $report['studies'])) : $provider);
        $dup = 0;
        foreach ($report['studies'] as &$s) {
            $s['known'] = $known[$s['uid']] ?? null;
            $dup += $s['known'] !== null ? 1 : 0;
        }
        unset($s);
        $report['studies_total'] = count($report['studies']);
        $report['studies_known'] = $dup;
        $uids = array_map(static fn($s) => (string) $s['uid'], $report['studies']);
        // «возможно, чужое исследование»: ФИО/дата рождения в снимках не совпадают с пациентом, либо в архиве снимки разных пациентов — нужно и для дубликатов
        $identity = self::compare($report['patients'], (array) ($ctx['patient'] ?? []));
        if (count($report['patients']) > 1) {
            $identity[] = Tr::fmt('В архиве снимки с разными данными пациента ({n}): проверьте, что все они относятся к одному человеку.', ['n' => count($report['patients'])]);
        }
        $report['identity'] = array_values(array_unique($identity));
        if ($uids !== [] && $dup === count($uids)) {
            $report['warnings'] = array_values(array_unique(array_merge($report['warnings'], $identity)));
            $where = in_array('pacs', array_column($report['studies'], 'known'), true) ? Tr::src('в архиве клиники (PACS)') : Tr::src('среди уже полученных'); // для пациента: русский текст, на языке пациента его переводит портал
            return $base + ['status' => UploadStatus::DUPLICATE, 'reason' => Tr::fmt('Все исследования из архива уже есть: {where}.', ['where' => in_array('pacs', array_column($report['studies'], 'known'), true) ? Tr::src('в PACS') : Tr::src('среди принятых ранее')]),
                'patientReason' => Tr::fmt('Эти исследования уже есть {where}.', ['where' => $where]), 'report' => $report, 'studies' => $uids];
        }
        if ($dup > 0) {
            $report['warnings'][] = Tr::fmt('Часть исследований уже есть в клинике: {dup} из {total} (отмечены в списке).', ['dup' => $dup, 'total' => count($uids)]);
        }
        $report['warnings'] = array_values(array_unique(array_merge($report['warnings'], $identity)));

        return $base + ['status' => UploadStatus::REVIEW, 'report' => $report, 'studies' => $uids];
    }

    private static function document(string $path, array $ctx, array $base): array
    {
        $d = DocumentInspector::inspect($path, (array) ($ctx['doc'] ?? []));
        $report = ['kind' => 'document', 'type' => $d['type'], 'pages' => $d['pages'], 'size' => $d['size'], 'width' => $d['width'], 'height' => $d['height'], 'warnings' => $d['warnings'], 'errors' => $d['errors'], 'normalized' => false];
        if (!$d['ok']) {
            return $base + ['status' => UploadStatus::REJECTED, 'reason' => implode(' ', $d['errors']), 'patientReason' => self::patientReason($d['errors']), 'report' => $report];
        }
        $out = $base + ['status' => UploadStatus::REVIEW, 'report' => $report, 'normalized_path' => null];
        if (($ctx['doc_mode'] ?? 'as_is') === 'normalize') {
            if (!DocumentNormalizer::available()) {
                $out['report']['warnings'][] = Tr::src('Режим «привести к PDF» включён, но на сервере нет ImageMagick/poppler: документ принят как есть.');

                return $out;
            }
            $tmp = \common\components\storage\WorkDir::tmp() . '/docnorm-out-' . bin2hex(random_bytes(6)) . '.pdf';
            $n = DocumentNormalizer::normalize($path, (string) $d['type'], $tmp, (int) (($ctx['doc']['max_pages'] ?? DocumentInspector::DEFAULTS['max_pages'])));
            if (!$n['ok']) {
                @unlink($tmp);

                return $base + ['status' => UploadStatus::REJECTED, 'reason' => Tr::fmt('Не удалось обработать документ: {error}', ['error' => $n['error']]), 'patientReason' => Tr::src('Не удалось обработать документ. Попробуйте отправить PDF или чёткое фото.'), 'report' => $report];
            }
            $out['normalized_path'] = $tmp;
            $out['report']['normalized'] = true;
            $out['report']['normalized_size'] = $n['size'];
            $out['report']['pages'] = $n['pages'];
        }

        return $out;
    }

    /** Сверка пациентов из заголовков DICOM с пациентом кабинета: только предупреждения. @return string[] */
    private static function compare(array $patients, array $patient): array
    {
        $w = [];
        $name = (string) ($patient['full_name'] ?? '');
        $dob = $patient['dob'] ?? null;
        foreach ($patients as $p) {
            $who = trim(($p['name'] ?: '—') . ($p['id'] !== '' ? ' (' . $p['id'] . ')' : ''));
            if ($name !== '' && $p['name'] !== '' && NameMatch::names((string) $p['name'], $name) === 'mismatch') {
                $w[] = Tr::fmt('ФИО в снимках («{who}») не совпадает с ФИО пациента кабинета («{name}»).', ['who' => $who, 'name' => $name]);
            }
            if (NameMatch::dob($p['dob'] ?? null, is_string($dob) ? $dob : null) === 'mismatch') {
                $w[] = Tr::fmt('Дата рождения в снимках ({dob}) не совпадает с датой рождения пациента ({patient}).', ['dob' => $p['dob'], 'patient' => substr((string) $dob, 0, 10)]);
            }
        }

        return array_values(array_unique($w));
    }

    /**
     * Короткая причина отказа для пациента по тексту технических ошибок. Возвращается русский текст (он пишется в БД и уходит порталу);
     * на язык пациента его переводит портал по словарю `portal`.
     */
    public static function patientReason(array $errors): string
    {
        $t = implode(' ', $errors);
        $map = [
            '/пароль не указан/u' => Tr::src('Архив защищён паролем. Укажите пароль в поле ниже и нажмите «Проверить ещё раз» — отправлять файл повторно не нужно.'),
            '/Неверный пароль/u' => Tr::src('Неверный пароль к архиву. Укажите правильный пароль в поле ниже и нажмите «Проверить ещё раз» — отправлять файл повторно не нужно.'),
            '/не ZIP|не открывается|поврежд|не читается|не распознан|не архив/u' => Tr::src('Файл повреждён или это не поддерживаемый архив (ZIP, RAR, 7z, TAR). Создайте архив заново и отправьте снова.'),
            '/паролем/u' => Tr::src('Файл защищён паролем. Отправьте файл без пароля.'),
            '/не найдено ни одного DICOM/u' => Tr::src('В архиве нет снимков DICOM. Отправьте папку с исследованием (DICOM) целиком.'),
            '/сжатие|файлов — больше|Распакованный|вложенность|Слишком длинное/u' => Tr::src('Архив не прошёл проверку безопасности (слишком большой после распаковки или подозрительное строение). Создайте архив заново.'),
            '/ссылка|\.\.|Абсолютный|символы/u' => Tr::src('Архив содержит недопустимые пути файлов. Создайте архив обычным способом.'),
            '/HEIC/u' => Tr::src('Формат HEIC не принимается. Сохраните фото как JPEG или отправьте PDF.'),
            '/активное|Допускаются только PDF/u' => Tr::src('Документ имеет недопустимое содержимое или формат. Отправьте обычный PDF, JPEG или PNG.'),
            '/страниц/u' => Tr::src('В документе слишком много страниц. Отправьте меньшее количество страниц.'),
            '/большая картинка|больше допустимых/u' => Tr::src('Файл слишком большой. Уменьшите размер и отправьте снова.'),
        ];
        foreach ($map as $re => $msg) {
            if (preg_match($re, $t) === 1) {
                return $msg;
            }
        }

        return Tr::src('Файл не прошёл проверку. Обратитесь к своему администратору.');
    }
}
