<?php

declare(strict_types=1);

namespace common\components\hold;

use common\models\Patient;
use common\models\PatientStudyApproval;
use common\models\StudyHold;
use Yii;

/**
 * Показ ожиданий разрешения (spec/STUDY-HOLD.md, роль «View»): список страницы «Ожидают разрешения» и состояние для блока исследования.
 */
final class StudyHoldView
{
    /** Сколько дней показывать уже разрешённые (внизу страницы). */
    public const RECENT_DAYS = 7;

    /**
     * Строки страницы: ждущие (сначала дольше всех) и разрешённые за RECENT_DAYS дней.
     *
     * @return array{waiting: array<int,array<string,mixed>>, allowed: array<int,array<string,mixed>>}
     */
    public static function rows(int $now): array
    {
        $waiting = StudyHold::find()->where(['allowed_at' => null, 'cancelled_at' => null])->orderBy(['created_at' => SORT_ASC])->all();
        $allowed = StudyHold::find()->where(['>=', 'allowed_at', $now - self::RECENT_DAYS * 86400])->orderBy(['allowed_at' => SORT_DESC])->limit(200)->all();
        $all = array_merge($waiting, $allowed);
        $names = $all === [] ? [] : Patient::namesOf(array_values(array_unique(array_map(static fn (StudyHold $h): int => (int) $h->patient_id, $all))));
        $studies = [];
        if ($all !== []) {
            $q = PatientStudyApproval::find()->where(['or', ...array_map(static fn (StudyHold $h): array => ['patient_id' => $h->patient_id, 'study_iuid' => $h->study_iuid], $all)]);
            foreach ($q->all() as $ap) {
                $studies[$ap->patient_id . '|' . $ap->study_iuid] = $ap;
            }
        }
        $warn = max(1, (int) Yii::$app->settings->get('study_hold.warn_days')) * 86400;
        $row = static function (StudyHold $h) use ($names, $studies, $now, $warn): array {
            $ap = $studies[$h->patient_id . '|' . $h->study_iuid] ?? null;

            return [
                'hold' => $h,
                'patient' => $names[(int) $h->patient_id] ?? ('№' . $h->patient_id),
                'study' => $ap,
                'long' => $h->allowed_at === null && $now - (int) $h->created_at > $warn,
                'sheet' => self::sheetState($h),
                'by' => self::allowedText($h),
            ];
        };

        return ['waiting' => array_map($row, $waiting), 'allowed' => array_map($row, $allowed)];
    }

    /** Ожидание исследования для блока в карточке (ждёт или нет). */
    public static function waitingFor(int $patientId, string $iuid): ?StudyHold
    {
        $h = StudyHold::of($patientId, $iuid);

        return $h !== null && $h->isWaiting() ? $h : null;
    }

    /** Состояние строки таблицы врачей: [тон, текст]. @return array{0:string,1:string} */
    public static function sheetState(StudyHold $h): array
    {
        if (!self::sheetConfigured()) {
            return ['secondary', Yii::t('medadmin', 'таблица не подключена')];
        }
        if ($h->sheet_seen_at === null) {
            return match ((string) $h->sheet_note) {
                'other_date' => ['warning', Yii::t('medadmin', 'строки пациента есть, но с другой датой')],
                'several' => ['warning', Yii::t('medadmin', 'несколько строк пациента: нужна колонка даты, пока — только кнопкой')],
                default => ['secondary', Yii::t('medadmin', 'строка не найдена')],
            };
        }
        $name = $h->sheet_mismatch !== null ? ' — ' . Yii::t('medadmin', 'ФИО в таблице другое: {name}', ['name' => $h->sheet_mismatch]) : '';
        if ((int) $h->sheet_checked === 1) {
            return ['success', Yii::t('medadmin', 'галочка стоит (строка {n})', ['n' => (int) $h->sheet_row]) . $name];
        }

        return [$name !== '' ? 'danger' : 'warning', Yii::t('medadmin', 'строка {n}, галочки нет', ['n' => (int) $h->sheet_row]) . $name];
    }

    /** Таблица врачей подключена (настройки study_hold.sheet_*). */
    public static function sheetConfigured(): bool
    {
        return StudyHoldSheetCheck::configured();
    }

    /** Кто и как разрешил. */
    public static function allowedText(StudyHold $h): string
    {
        if ($h->allowed_at === null) {
            return '';
        }
        $who = $h->allowed_by !== null ? (string) (\Medportal\Core\Models\User::findOne((int) $h->allowed_by)?->getDisplayName() ?? ("#" . $h->allowed_by)) : '';

        return match ((string) $h->allowed_via) {
            StudyHold::VIA_SHEET => Yii::t('medadmin', 'таблица врачей ({note})', ['note' => (string) $h->allowed_note]),
            StudyHold::VIA_SKIP => Yii::t('medadmin', '«Не ждать» — {who}', ['who' => $who]),
            StudyHold::VIA_DOCTOR => Yii::t('medadmin', 'врач в кабинете — {who}', ['who' => $who]),
            default => Yii::t('medadmin', '«Врач разрешил» — {who}', ['who' => $who]),
        };
    }
}
