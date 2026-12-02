<?php

declare(strict_types=1);

namespace common\components\upload;

use Yii;

/**
 * Правила приёма заявки на загрузку на портале (дешёвые проверки без обработки файла): тип по расширению, размер, лимиты пациента.
 * Содержимое файла портал не разбирает — это делает клиника после забора из «буфера» (ZipInspector, DocumentInspector).
 * Тексты ошибок — для пациента: русские ключи словаря `portal`, переводятся на язык запроса.
 */
final class UploadRules
{
    public const MAX_PASSWORD = 128;
    public const MAX_COMMENT = 500;
    public const MAX_CLINIC = 150;
    /** Типы документа (П-10): код => [русская подпись (она же ключ словаря `portal`)]. «Исследование» — отдельный вид отправки. Для показа пациенту — label(). */
    public const DOC_TYPES = ['discharge' => ['Выписка'], 'prescription' => ['Назначение'], 'conclusion' => ['Заключение'], 'other' => ['Другое']];
    /** Модальность исследования (П-11, список — предл.): код => [русская подпись (ключ словаря `portal`)]. */
    public const MODALITIES = ['CT' => ['КТ'], 'MR' => ['МРТ'], 'XR' => ['Рентген'], 'US' => ['УЗИ'], 'PT' => ['ПЭТ/КТ'], 'MG' => ['Маммография'], 'NM' => ['Сцинтиграфия'], 'OT' => ['Другое']];
    /** Архивы исследования: ZIP проверяет PHP, остальные — 7-Zip на сервере клиники (ArchiveInspector). */
    private const EXT_STUDY = ['zip' => 'application/zip', '7z' => 'application/x-7z-compressed', 'rar' => 'application/vnd.rar', 'tar' => 'application/x-tar', 'gz' => 'application/gzip', 'tgz' => 'application/gzip', 'bz2' => 'application/x-bzip2', 'tbz2' => 'application/x-bzip2', 'xz' => 'application/x-xz', 'txz' => 'application/x-xz', 'iso' => 'application/x-iso9660-image'];
    private const EXT_DOC = ['pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png'];

    /**
     * @param array{kind?:mixed,filename?:mixed,size?:mixed} $in запрос пациента
     * @param array{enabled:bool,max_study_bytes:int,max_doc_bytes:int,per_day:int,pending_max:int} $cfg
     * @param array{today:int,open:int,recent_same:bool} $stats
     * @return array{errors:string[],kind:?string,ext:?string,contentType:?string,maxSize:int,safeName:string,size:int,password:?string,doc_type:?string,date:?string,comment:?string,modality:?string,clinic:?string}
     */
    public static function validateInit(array $in, array $cfg, array $stats): array
    {
        $out = ['errors' => [], 'kind' => null, 'ext' => null, 'contentType' => null, 'maxSize' => 0, 'safeName' => '', 'size' => 0, 'password' => null, 'doc_type' => null, 'date' => null, 'comment' => null, 'modality' => null, 'clinic' => null];
        if (!$cfg['enabled']) {
            $out['errors'][] = Yii::t('portal', 'Отправка файлов сейчас недоступна.');

            return $out;
        }
        $kind = $in['kind'] ?? null;
        if (!in_array($kind, [UploadStatus::KIND_STUDY, UploadStatus::KIND_DOCUMENT], true)) {
            $out['errors'][] = Yii::t('portal', 'Выберите, что вы отправляете: исследование или документ.');

            return $out;
        }
        $out['kind'] = $kind;
        $name = self::safeName(is_string($in['filename'] ?? null) ? $in['filename'] : '');
        $out['safeName'] = $name;
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $types = $kind === UploadStatus::KIND_STUDY ? self::EXT_STUDY : self::EXT_DOC;
        if ($kind === UploadStatus::KIND_STUDY) {
            // у образов и архивов с дисков расширения часто нет совсем: что это, определяет клиника по содержимому файла
            if (!isset($types[$ext])) {
                $types[$ext] = 'application/octet-stream';
                if (preg_match('/^[a-z0-9]{1,8}$/', $ext) !== 1) {
                    $ext = 'bin';
                    $types[$ext] = 'application/octet-stream';
                }
            }
        }
        if (!isset($types[$ext])) {
            $out['errors'][] = $kind === UploadStatus::KIND_STUDY ? Yii::t('portal', 'Исследование принимается только в виде архива: ZIP, RAR, 7z, TAR или TAR.GZ (.zip, .rar, .7z, .tar, .tar.gz, .tgz, .tar.bz2, .tar.xz).') : Yii::t('portal', 'Документ принимается в формате PDF, JPEG или PNG.');

            return $out;
        }
        $out['ext'] = $ext;
        $out['contentType'] = $types[$ext];
        $pw = $in['password'] ?? null;
        if ($pw !== null && $pw !== '') {
            if ($kind !== UploadStatus::KIND_STUDY) {
                $out['errors'][] = Yii::t('portal', 'Пароль можно указать только для архива исследования. Документ должен быть без пароля.');

                return $out;
            }
            if (!is_string($pw) || mb_strlen($pw) > self::MAX_PASSWORD || preg_match('/[\x00-\x1F\x7F]/', $pw) === 1) {
                $out['errors'][] = Yii::t('portal', 'Пароль к архиву: до {max} символов, без управляющих символов.', ['max' => self::MAX_PASSWORD]);

                return $out;
            }
            $out['password'] = $pw;
        }
        // поля формы (П-10, П-11): дата обязательна; тип — для документа; модальность и клиника — для исследования (необязательные)
        $date = $in['date'] ?? null;
        if (!is_string($date) || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $dm) !== 1 || !checkdate((int) $dm[2], (int) $dm[3], (int) $dm[1]) || (int) $dm[1] < 1900) {
            $out['errors'][] = $kind === UploadStatus::KIND_STUDY ? Yii::t('portal', 'Укажите дату исследования.') : Yii::t('portal', 'Укажите дату документа.');

            return $out;
        }
        if ($date > date('Y-m-d', time() + 86400)) {
            $out['errors'][] = Yii::t('portal', 'Дата не может быть в будущем.');

            return $out;
        }
        $out['date'] = $date;
        if ($kind === UploadStatus::KIND_DOCUMENT) {
            $dt = $in['doc_type'] ?? null;
            if (!is_string($dt) || !isset(self::DOC_TYPES[$dt])) {
                $out['errors'][] = Yii::t('portal', 'Выберите тип документа.');

                return $out;
            }
            $out['doc_type'] = $dt;
        } else {
            $mod = $in['modality'] ?? null;
            if ($mod !== null && $mod !== '') {
                if (!is_string($mod) || !isset(self::MODALITIES[$mod])) {
                    $out['errors'][] = Yii::t('portal', 'Неизвестный вид исследования.');

                    return $out;
                }
                $out['modality'] = $mod;
            }
            $cl = $in['clinic'] ?? null;
            if ($cl !== null && $cl !== '') {
                if (!is_string($cl) || mb_strlen($cl) > self::MAX_CLINIC || preg_match('/[\x00-\x1F\x7F]/', $cl) === 1) {
                    $out['errors'][] = Yii::t('portal', 'Название клиники: до {max} символов.', ['max' => self::MAX_CLINIC]);

                    return $out;
                }
                $out['clinic'] = trim($cl);
            }
        }
        $cm = $in['comment'] ?? null;
        if ($cm !== null && $cm !== '') {
            if (!is_string($cm) || mb_strlen($cm) > self::MAX_COMMENT || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $cm) === 1) {
                $out['errors'][] = Yii::t('portal', 'Комментарий: до {max} символов.', ['max' => self::MAX_COMMENT]);

                return $out;
            }
            $out['comment'] = trim($cm);
        }
        $size = $in['size'] ?? null;
        if (!is_int($size) && !(is_string($size) && ctype_digit($size))) {
            $out['errors'][] = Yii::t('portal', 'Не удалось определить размер файла.');

            return $out;
        }
        $size = (int) $size;
        $max = $kind === UploadStatus::KIND_STUDY ? $cfg['max_study_bytes'] : $cfg['max_doc_bytes'];
        $out['size'] = $size;
        $out['maxSize'] = $max;
        if ($size < 1) {
            $out['errors'][] = Yii::t('portal', 'Файл пустой.');
        } elseif ($size > $max) {
            $out['errors'][] = Yii::t('portal', 'Файл слишком большой: допустимо до {max}.', ['max' => self::human($max)]);
        }
        if ($stats['open'] >= $cfg['pending_max']) {
            $out['errors'][] = Yii::t('portal', 'У вас уже есть {n} отправленных файлов, которые ещё рассматриваются. Дождитесь решения и попробуйте снова.', ['n' => $stats['open']]);
        }
        if ($stats['today'] >= $cfg['per_day']) {
            $out['errors'][] = Yii::t('portal', 'Лимит отправок за сутки исчерпан ({n}). Попробуйте завтра.', ['n' => $cfg['per_day']]);
        }
        if ($stats['recent_same']) {
            $out['errors'][] = Yii::t('portal', 'Такой файл вы уже отправляли недавно.');
        }

        return $out;
    }

    /** Имя файла для показа: без путей и управляющих символов, не длиннее 120 символов. В ключ хранилища имя не попадает. */
    public static function safeName(string $name): string
    {
        $name = str_replace('\\', '/', $name);
        $name = basename($name);
        $name = preg_replace('/[\x00-\x1F\x7F]+/u', '', $name) ?? '';
        $name = trim($name);
        if (mb_strlen($name) > 120) {
            $ext = pathinfo($name, PATHINFO_EXTENSION);
            $name = mb_substr(pathinfo($name, PATHINFO_FILENAME), 0, 110) . ($ext !== '' ? '.' . mb_substr($ext, 0, 8) : '');
        }

        return $name;
    }

    /** Ключ объекта в «буфере»: patient/<ИД в МИС>/incoming/<uid>.<расширение>. */
    public static function key(string $moid, string $uid, string $ext): string
    {
        return 'patient/' . $moid . '/incoming/' . $uid . '.' . $ext;
    }

    /** Подпись вида документа или модальности для пациента на языке запроса (`label(self::DOC_TYPES, 'discharge')`). */
    public static function label(array $list, string $code, ?string $lang = null): string
    {
        return isset($list[$code]) ? Yii::t('portal', $list[$code][0], [], $lang ?? (string) Yii::$app->language) : $code;
    }

    public static function human(int $bytes): string
    {
        return $bytes >= 1073741824 ? round($bytes / 1073741824, 1) . ' ' . Yii::t('portal', 'ГБ') : round($bytes / 1048576) . ' ' . Yii::t('portal', 'МБ');
    }
}
