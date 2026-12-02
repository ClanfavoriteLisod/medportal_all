<?php
// namespace common\components\patient

namespace common\components\patient;

use common\components\i18n\Tr;
use common\models\PatientStudyApproval;
use Yii;

/**
 * Читаемый текст событий журнала для API: UID исследований в тексте заменяются подписью «тип · дата» (из решений по исследованиям пациента),
 * а код раздела (cabinet, study, document, upload, video) — названием раздела. Тот же приём, что у окон истории основного сайта (PatientViewHelper::evText).
 */
final class EventText
{
    /** Подписи разделов журнала. */
    private const SECTIONS = ['cabinet' => 'Кабинет', 'study' => 'Исследование', 'document' => 'Документ', 'upload' => 'Отправка', 'patient' => 'Пациент', 'video' => 'Видео'];

    /** Название раздела по коду сущности события (неизвестный код возвращается как есть). */
    public static function section(string $entity): string
    {
        return isset(self::SECTIONS[$entity]) ? Yii::t('medadmin', self::SECTIONS[$entity]) : $entity;
    }

    /**
     * Подписи исследований, упомянутых в текстах: study_iuid => «тип описание · дата».
     *
     * @param string[] $texts тексты событий и ключи
     * @return array<string,string>
     */
    public static function labels(int $patientId, array $texts): array
    {
        $uids = [];
        foreach ($texts as $t) {
            if (preg_match_all('/\b\d+(?:\.\d+){4,}\b/', (string) $t, $m)) {
                foreach ($m[0] as $u) {
                    $uids[$u] = true;
                }
            }
        }
        if ($uids === []) {
            return [];
        }
        $out = [];
        foreach (PatientStudyApproval::find()->where(['patient_id' => $patientId, 'study_iuid' => array_keys($uids)])->all() as $a) {
            $out[(string) $a->study_iuid] = trim(trim((string) $a->modality . ' ' . (string) $a->description) . ' · ' . substr((string) $a->study_datetime, 0, 16), ' ·');
        }

        return $out;
    }

    /** Заменяет UID исследований в тексте подписью из `labels()`; неизвестный UID — словом «исследование». */
    public static function replace(?string $text, array $labels): ?string
    {
        if ($text === null) {
            return null;
        }

        $text = Tr::out($text); // текст события хранится по-русски: переводим на язык пользователя

        return (string) preg_replace_callback('/\b\d+(?:\.\d+){4,}\b/', static fn (array $m): string => isset($labels[$m[0]]) ? '«' . $labels[$m[0]] . '»' : Yii::t('medadmin', 'исследование'), $text);
    }
}
