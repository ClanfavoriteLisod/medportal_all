<?php

namespace common\components\pacs;

use common\models\PacsServer;
use yii\db\Connection;
use yii\db\Expression;
use yii\db\Query;

/**
 * Чтение базы PACS: различия структуры dcm4chee 2.x и dcm4chee-arc 5.x собраны здесь, остальной код получает одинаковые строки.
 * Версия — поле сервера `db_schema` ('2' или '5'). Только чтение.
 *
 * Строка исследования: pk, study_iuid, study_id, study_datetime, created_time, study_desc, accession_no, mods_in_study, cuids_in_study,
 * num_series, num_instances, availability, pat_id, pat_name, pat_birthdate. Запрос строится псевдонимами s (study), p (pat_id, pat_name), и после
 * выполнения строки нужно пропустить через rows()/finish(): в 5.x число снимков и модальности лежат в отдельной таблице и добавляются вторым запросом.
 *
 * Различия:
 *  - 2.x: study.study_datetime, study.mods_in_study/num_*, patient.pat_id/pat_name, files.file_size, series.src_aet;
 *  - 5.x: study.study_date + study_time (строки DICOM), счётчики в study_query_attrs (по строке на «вид» — берём полный),
 *         ИД и имя в patient_id, series.sending_aet.
 */
final class PacsSchema
{
    public const V2 = '2';
    public const V5 = '5';

    /** Исследование полностью отклонено или пусто (rejection_state: 0 нет, 1 частично, 2 полностью, 3 пусто) — в списках не показываем. */
    private const REJECTED_FROM = 2;

    public static function isV5(PacsServer $srv): bool
    {
        return (string) $srv->db_schema === self::V5;
    }

    /** Запрос исследований с общими псевдонимами; уже отсортирован по дате (новые сверху). */
    public static function studyQuery(PacsServer $srv): Query
    {
        if (!self::isV5($srv)) {
            return (new Query())
                ->select([
                    's.pk', 's.study_iuid', 's.study_id', 's.study_datetime', 's.created_time', 's.study_desc', 's.accession_no', 's.mods_in_study', 's.cuids_in_study',
                    's.num_series', 's.num_instances', 's.availability', 'p.pat_id', 'p.pat_name', 'p.pat_birthdate',
                ])
                ->from(['s' => 'study'])
                ->innerJoin(['p' => 'patient'], 'p.pk = s.patient_fk')
                ->orderBy(['s.study_datetime' => SORT_DESC]);
        }

        return (new Query())
            ->select([
                's.pk', 's.study_iuid', 's.study_id', 'study_datetime' => self::datetimeExpr(), 's.created_time', 's.study_desc', 's.accession_no',
                'mods_in_study' => new Expression("''"), 'cuids_in_study' => new Expression("''"),
                'num_series' => new Expression('0'), 'num_instances' => new Expression('0'), 'availability' => new Expression('0'),
                'p.pat_id', 'p.pat_name', 'pat_birthdate' => 'pt.pat_birthdate',
            ])
            ->from(['s' => 'study'])
            ->innerJoin(['pt' => 'patient'], 'pt.pk = s.patient_fk')
            ->innerJoin(['p' => 'patient_id'], 'p.patient_fk = pt.pk')
            ->where(['<', 's.rejection_state', self::REJECTED_FROM])
            ->orderBy(['s.study_date' => SORT_DESC, 's.study_time' => SORT_DESC]);
    }

    /**
     * Запрос пациентов (псевдоним p: pat_id, pat_name) для отбора по имени и ИД. Отбор пациентов делается ОТДЕЛЬНЫМ запросом до выборки исследований:
     * при «ORDER BY дата LIMIT N» сервер БД идёт по индексу даты исследований и для каждого проверяет пациента — при редком имени это полный проход
     * по всем исследованиям (секунды). Сначала находим пациентов (мало), потом их исследования по индексу patient_fk.
     */
    public static function patientQuery(PacsServer $srv): Query
    {
        return self::isV5($srv)
            ? (new Query())->select(['k' => 'p.patient_fk'])->distinct()->from(['p' => 'patient_id'])
            : (new Query())->select(['k' => 'p.pk'])->from(['p' => 'patient']);
    }

    /**
     * Ключи найденных пациентов (patient.pk), не больше $limit новейших; пусто — исследований искать не нужно.
     *
     * @return int[]
     */
    public static function patientKeys(PacsServer $srv, Query $pq, int $limit = 1000): array
    {
        return array_map('intval', $pq->orderBy(['k' => SORT_DESC])->limit($limit)->column($srv->db()));
    }

    /** Выполняет запрос исследований на сервере и приводит строки к общему виду. @return list<array<string,mixed>> */
    public static function rows(PacsServer $srv, Query $q, ?Connection $db = null): array
    {
        $db ??= $srv->db();

        return self::finish($srv, $q->all($db), $db);
    }

    /**
     * Дополняет строки: в 5.x убирает повторы (у пациента может быть несколько ИД) и читает модальности и число серий и снимков.
     *
     * @param list<array<string,mixed>> $rows
     * @return list<array<string,mixed>>
     */
    public static function finish(PacsServer $srv, array $rows, ?Connection $db = null): array
    {
        if (!self::isV5($srv) || $rows === []) {
            return $rows;
        }
        $uniq = [];
        foreach ($rows as $r) {
            $uniq[(int) $r['pk']] ??= $r;
        }
        $db ??= $srv->db();
        $attrs = [];
        foreach ((new Query())->select(['study_fk', 'mods_in_study', 'cuids_in_study', 'num_series', 'num_instances', 'availability'])
            ->from('study_query_attrs')->where(['study_fk' => array_keys($uniq)])->all($db) as $a) {
            $fk = (int) $a['study_fk'];
            // строк несколько (по виду выборки): берём ту, где снимков больше всего — это полное исследование
            if (!isset($attrs[$fk]) || (int) $a['num_instances'] > (int) $attrs[$fk]['num_instances']) {
                $attrs[$fk] = $a;
            }
        }
        $missing = array_diff(array_keys($uniq), array_keys($attrs));
        if ($missing !== []) {
            // счётчики ещё не посчитаны архивом — собираем по сериям
            $by = [];
            foreach ((new Query())->select(['study_fk', 'modality', 'num_instances'])->from('series')
                ->where(['study_fk' => array_values($missing)])->andWhere(['<', 'rejection_state', self::REJECTED_FROM])->all($db) as $se) {
                $fk = (int) $se['study_fk'];
                $by[$fk]['mods'][(string) $se['modality']] = true;
                $by[$fk]['series'] = ($by[$fk]['series'] ?? 0) + 1;
                $by[$fk]['inst'] = ($by[$fk]['inst'] ?? 0) + (int) $se['num_instances'];
            }
            foreach ($by as $fk => $v) {
                $attrs[$fk] = [
                    'mods_in_study' => implode('\\', array_keys($v['mods'])),
                    'cuids_in_study' => '', 'num_series' => $v['series'], 'num_instances' => $v['inst'], 'availability' => 0,
                ];
            }
        }
        foreach ($uniq as $pk => &$r) {
            $a = $attrs[$pk] ?? null;
            if ($a !== null) {
                $r['mods_in_study'] = (string) $a['mods_in_study'];
                $r['cuids_in_study'] = (string) $a['cuids_in_study'];
                $r['num_series'] = (int) $a['num_series'];
                $r['num_instances'] = (int) $a['num_instances'];
                $r['availability'] = (int) $a['availability'];
            }
        }
        unset($r);

        return array_values($uniq);
    }

    /** Условие «день исследования» (один день, формат Y-m-d). */
    public static function whereStudyDay(Query $q, PacsServer $srv, string $day): void
    {
        if ($day === '') {
            return;
        }
        if (self::isV5($srv)) {
            $q->andWhere(['s.study_date' => date('Ymd', (int) strtotime($day))]);

            return;
        }
        $q->andWhere(['>=', 's.study_datetime', $day . ' 00:00:00'])
            ->andWhere(['<', 's.study_datetime', date('Y-m-d', (int) strtotime($day . ' +1 day')) . ' 00:00:00']);
    }

    /** Условие «есть модальность» (CT, MR…). */
    public static function whereModality(Query $q, PacsServer $srv, string $modality): void
    {
        if ($modality === '') {
            return;
        }
        if (self::isV5($srv)) {
            $q->andWhere(['exists', (new Query())->select(new Expression('1'))->from(['sm' => 'series'])->where('sm.study_fk = s.pk')->andWhere(['sm.modality' => strtoupper($modality)])]);

            return;
        }
        $q->andWhere(['like', 's.mods_in_study', $modality]); // в поле коды через «\» (CT\MR); двухбуквенные коды между собой не пересекаются
    }

    /** Столбец серии с AE Title отправителя. */
    public static function sourceColumn(PacsServer $srv): string
    {
        return self::isV5($srv) ? 'sending_aet' : 'src_aet';
    }

    /** Подходит ли выбранная версия базе: null — да, иначе пояснение. */
    public static function mismatch(PacsServer $srv): ?string
    {
        try {
            $db = $srv->db();
            $isArc = (int) $db->createCommand("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'study_query_attrs'")->queryScalar() > 0;
        } catch (\Throwable $e) {
            return null; // не pgsql-совместимо или нет доступа к information_schema — не мешаем
        }
        if ($isArc && !self::isV5($srv)) {
            return 'В базе таблицы dcm4chee-arc 5.x, а у сервера выбрана версия 2.x — выберите «dcm4chee-arc 5.x».';
        }
        if (!$isArc && self::isV5($srv)) {
            return 'У сервера выбрана версия 5.x, но в базе нет таблиц dcm4chee-arc 5.x — проверьте версию и базу.';
        }

        return null;
    }

    /** SQL-выражение «дата и время исследования» из DICOM-строк study_date (ГГГГММДД) и study_time (ЧЧММСС[.дробь]). */
    private static function datetimeExpr(): Expression
    {
        return new Expression(
            "CASE WHEN LENGTH(s.study_date) = 8 THEN CONCAT(SUBSTR(s.study_date, 1, 4), '-', SUBSTR(s.study_date, 5, 2), '-', SUBSTR(s.study_date, 7, 2), ' ', "
            . "CASE WHEN LENGTH(s.study_time) >= 6 THEN CONCAT(SUBSTR(s.study_time, 1, 2), ':', SUBSTR(s.study_time, 3, 2), ':', SUBSTR(s.study_time, 5, 2)) ELSE '00:00:00' END) "
            . 'ELSE NULL END'
        );
    }

    /** Версия по составу таблиц базы (для консоли, когда сервер задан строкой подключения, а не записью). */
    public static function detect(Connection $db): string
    {
        try {
            return (int) $db->createCommand("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'study_query_attrs'")->queryScalar() > 0 ? self::V5 : self::V2;
        } catch (\Throwable $e) {
            return self::V2;
        }
    }
}
