<?php

declare(strict_types=1);

namespace common\components\pacs;

use common\components\patient\Moid;
use Medportal\Pacs\Models\PacsServer;
use common\models\PatientMisCard;
use Yii;
use yii\db\Expression;
use yii\db\Query;
use Medportal\Archive\NameTranslit;
use Medportal\Pacs\PacsSchema;

/**
 * Поиск исследований прямо в PACS по фильтрам (страница «Исследования в PACS»): ФИО, MOID, дата исследования, дата добавления в PACS, модальность.
 * Исследования с хвостом после MOID показываются по настройке moid.suffixed_studies ({@see Moid}), внутренние помечаются.
 * Только чтение, по всем включённым серверам; одно исследование (тот же StudyInstanceUID) на нескольких серверах показывается один раз.
 * Недоступный сервер не ломает поиск: его причина попадает в $errors, результат строится по остальным; недоступны все — исключение.
 */
final class PacsStudySearch
{
    /** Модальности для фильтра (код DICOM => подпись). */
    public const MODALITIES = [
        'CT' => 'CT', 'MR' => 'MR', 'CR' => 'CR', 'DX' => 'DX', 'US' => 'US', 'MG' => 'MG', 'XA' => 'XA', 'RF' => 'RF', 'NM' => 'NM', 'PT' => 'PT', 'OT' => 'OT',
    ];

    public const PER_PAGE = 50;

    /** Глубже этой страницы не листаем: запрос к каждому серверу берёт страницы подряд, дальше нужно уточнять фильтры. */
    public const MAX_PAGE = 20;

    /**
     * Приводит параметры запроса к допустимому виду (мусор отбрасывается).
     *
     * @param array<string,mixed> $raw name, pid, study_date, added_from, added_to, modality
     * @return array{name:string,pid:string,study_date:string,added_from:string,added_to:string,modality:string}
     */
    public static function normalize(array $raw): array
    {
        $s = static fn (string $k): string => is_scalar($raw[$k] ?? null) ? trim((string) $raw[$k]) : '';
        $date = static function (string $v): string {
            if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
                return $v;
            }

            return '';
        };
        $modality = strtoupper($s('modality'));

        return [
            'name' => mb_substr($s('name'), 0, 100),
            'pid' => mb_substr($s('pid'), 0, 64),
            'study_date' => $date($s('study_date')),
            'added_from' => $date($s('added_from')),
            'added_to' => $date($s('added_to')),
            'modality' => isset(self::MODALITIES[$modality]) ? $modality : '',
        ];
    }

    /**
     * @param array{name:string,pid:string,study_date:string,added_from:string,added_to:string,modality:string} $f результат normalize()
     * @param array<int,string> $errors id сервера => причина (заполняется)
     * @return array{rows:list<array<string,mixed>>,has_more:bool,page:int}
     */
    public static function search(array $f, int $page, array &$errors = []): array
    {
        $page = max(1, min(self::MAX_PAGE, $page));
        $servers = PacsServer::actives();
        if ($servers === []) {
            throw new \RuntimeException('Подключение к PACS не настроено: backend → Интеграции → PACS.');
        }
        $need = $page * self::PER_PAGE + 1; // +1 — понять, есть ли следующая страница
        $byIuid = [];
        $show = Moid::show();
        foreach ($servers as $srv) {
            try {
                $q = self::query($f, $srv);
                $rows = $q === null ? [] : PacsSchema::rows($srv, $q->limit($need));
            } catch (\Throwable $e) {
                $errors[(int) $srv->id] = mb_strimwidth($e->getMessage(), 0, 200, '…');
                continue;
            }
            foreach ($rows as $r) {
                if (!self::shown((string) $r['pat_id'], $f['pid'], $show)) {
                    continue;
                }
                $iuid = (string) $r['study_iuid'];
                if (!isset($byIuid[$iuid])) {
                    $r['servers'] = [(string) $srv->name];
                    $r['server_id'] = (int) $srv->id; // дополнительные данные (кем добавлено) читаем с первого сервера, где исследование есть
                    $byIuid[$iuid] = $r;
                } else {
                    $byIuid[$iuid]['servers'][] = (string) $srv->name;
                }
            }
        }
        if (count($errors) === count($servers)) {
            throw new \RuntimeException(implode('; ', $errors));
        }
        $all = array_values($byIuid);
        usort($all, static fn (array $a, array $b): int => strcmp((string) $b['study_datetime'], (string) $a['study_datetime']));
        $slice = array_slice($all, ($page - 1) * self::PER_PAGE, self::PER_PAGE);

        return ['rows' => self::decorate($slice, self::sources($slice)), 'has_more' => count($all) > $page * self::PER_PAGE, 'page' => $page];
    }

    /**
     * Показывать ли строку по настройке moid.suffixed_studies. Хвост считается после введённого MOID, а без фильтра — после MOID в начале
     * Patient ID (буквы приставки и цифры номера). Patient ID не вида MOID (ANON, TEST) не скрываются.
     */
    private static function shown(string $patId, string $pid, string $show): bool
    {
        $moid = $pid !== '' ? $pid : Moid::fromPacsId($patId);
        $tail = Moid::tail($patId, $moid);

        return $tail === null ? $pid === '' : Moid::shown($tail, $moid, $show);
    }

    /** Запрос к одному серверу по фильтрам (без limit). */
    private static function query(array $f, PacsServer $srv): ?Query
    {
        $q = PacsSchema::studyQuery($srv); // общие псевдонимы s, p; версия базы PACS учтена внутри
        $pq = PacsSchema::patientQuery($srv); // отбор по имени и ИД — отдельным запросом по пациентам (см. patientQuery)
        if ($f['name'] !== '') {
            // каждое слово — отдельное условие (порядок «Фамилия Имя» не важен); в PACS имя чаще латиницей, поэтому кириллицу ищем и в транслитерации
            foreach (preg_split('/[\s^]+/u', $f['name'], -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
                $or = ['or'];
                foreach (array_unique(array_merge([mb_strtolower($word)], NameTranslit::variants($word))) as $v) {
                    // регистр не важен (у колонки в PACS бывает регистрозависимая сортировка): сравниваем в верхнем регистре с обеих сторон
                    $or[] = ['like', new Expression('UPPER(p.pat_name)'), '%' . addcslashes(mb_strtoupper($v), '%_\\') . '%', false];
                }
                $pq->andWhere($or);
            }
        }
        if ($f['pid'] !== '') {
            // как везде в клинике: после MOID (12345, 12345-P, 12345a) не должно идти цифры, иначе нашлись бы чужие 123456; хвосты — по настройке
            $pq->andWhere(Moid::pacsCondition('p.pat_id', [$f['pid']], null, 'pn'));
        }
        if ($f['name'] !== '' || $f['pid'] !== '') {
            $keys = PacsSchema::patientKeys($srv, $pq);
            if ($keys === []) {
                return null; // таких пациентов нет — исследования искать незачем
            }
            $q->andWhere(['s.patient_fk' => $keys]);
        }
        PacsSchema::whereStudyDay($q, $srv, $f['study_date']);
        self::range($q, 's.created_time', $f['added_from'], $f['added_to']);
        PacsSchema::whereModality($q, $srv, $f['modality']);

        return $q;
    }

    private static function range(Query $q, string $col, string $from, string $to): void
    {
        if ($from !== '') {
            $q->andWhere(['>=', $col, $from . ' 00:00:00']);
        }
        if ($to !== '') {
            $q->andWhere(['<', $col, date('Y-m-d', strtotime($to . ' +1 day')) . ' 00:00:00']);
        }
    }

    /**
     * Приводит строки к виду для показа и находит пациентов клиники по MOID карточек (MOID — начало Patient ID до хвоста «-P», «a»; у филиала с приставкой).
     *
     * @param list<array<string,mixed>> $rows
     * @param array<string,list<string>> $sources StudyInstanceUID => кем добавлено
     * @return list<array<string,mixed>>
     */
    private static function decorate(array $rows, array $sources = []): array
    {
        $bases = [];
        foreach ($rows as $r) {
            $b = Moid::fromPacsId((string) $r['pat_id']);
            if ($b !== '') {
                $bases[$b] = true;
            }
        }
        $ids = $bases === [] ? [] : PatientMisCard::find()->select(['patient_id', 'moid'])->where(['moid' => array_map('strval', array_keys($bases))])->orderBy(['id' => SORT_ASC])->asArray()->all();
        $ids = array_column(array_reverse($ids), 'patient_id', 'moid'); // при повторе MOID — первая карточка
        $out = [];
        foreach ($rows as $r) {
            $base = Moid::fromPacsId((string) $r['pat_id']);
            $tail = $base !== '' ? (string) Moid::tail((string) $r['pat_id'], $base) : '';
            $out[] = [
                'study_iuid' => (string) $r['study_iuid'],
                'study_datetime' => $r['study_datetime'] ?: null,
                'created_time' => $r['created_time'] ?: null,
                'description' => trim((string) $r['study_desc']) ?: null,
                'accession_no' => trim((string) $r['accession_no']) ?: null,
                'modality' => trim(str_replace('\\', ', ', (string) $r['mods_in_study'])) ?: null,
                'num_series' => (int) $r['num_series'],
                'num_instances' => (int) $r['num_instances'],
                'pat_id' => (string) $r['pat_id'],
                'pat_name' => trim(preg_replace('/\s+/', ' ', str_replace('^', ' ', (string) $r['pat_name']))),
                'pat_birthdate' => trim((string) $r['pat_birthdate']) ?: null,
                'patient_id' => $base !== '' && isset($ids[$base]) ? (int) $ids[$base] : null, // пациент клиники, если нашёлся по MOID карточки
                'moid_tail' => $tail,
                'internal' => $tail !== '' && Moid::kind($tail, $base) === Moid::INTERNAL, // 12345a: внутреннее исследование клиники
                'added_by' => $sources[(string) $r['study_iuid']] ?? [],
                'servers' => array_values(array_unique($r['servers'])),
            ];
        }

        return $out;
    }

    /**
     * Кто добавил исследование в PACS: AE Title отправителя (`series.src_aet` в dcm4chee) — аппарат или рабочая станция, приславшие серии.
     * Читается одним запросом на сервер по индексу study_fk, только для строк страницы. Нет столбца или запрос не удался — поле просто пустое.
     *
     * @param list<array<string,mixed>> $rows строки страницы (pk, study_iuid, server_id)
     * @return array<string,list<string>>
     */
    private static function sources(array $rows): array
    {
        $byServer = [];
        foreach ($rows as $r) {
            $byServer[(int) $r['server_id']][(int) $r['pk']] = (string) $r['study_iuid'];
        }
        $out = [];
        foreach ($byServer as $serverId => $pks) {
            try {
                $db = (PacsServer::activeById($serverId) ?? throw new \RuntimeException('PACS выключен'))->db();
                $srvRow = PacsServer::activeById($serverId);
                $col = PacsSchema::sourceColumn($srvRow);
                if (!in_array($col, PacsStudyFinder::seriesColumns($db), true)) {
                    continue;
                }
                $found = (new Query())->select(['study_fk', 'src_aet' => $col])->distinct()->from('series')->where(['study_fk' => array_keys($pks)])->all($db);
            } catch (\Throwable $e) {
                Yii::info('PACS: «кем добавлено» недоступно: ' . $e->getMessage(), 'pacs');
                continue;
            }
            foreach ($found as $f) {
                $v = trim((string) $f['src_aet']);
                $iuid = $pks[(int) $f['study_fk']] ?? null;
                if ($v !== '' && $iuid !== null && !in_array($v, $out[$iuid] ?? [], true)) {
                    $out[$iuid][] = $v;
                }
            }
        }

        return $out;
    }
}
