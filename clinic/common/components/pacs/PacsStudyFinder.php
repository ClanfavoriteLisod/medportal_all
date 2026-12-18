<?php

declare(strict_types=1);

namespace common\components\pacs;

use common\components\patient\Moid;
use common\components\study\StudyProgress;
use Medportal\Pacs\Models\PacsServer;
use common\models\Patient;
use common\models\PatientMisCard;
use Yii;
use yii\db\Query;
use Medportal\Pacs\PacsSchema;

/**
 * Список исследований пациента из PACS (dcm4chee 2.x, только чтение; подключение — backend → Система → PACS).
 *
 * По правилам клиники исследования в PACS хранятся под первичным MOID (patient.moid), но администраторы иногда отправляют их под MOID
 * филиала. Поэтому ищем по всем связанным MOID: первичному, MOID всех карточек (в филиале уже с приставкой: BK65432) и branch_moid
 * карточек (MOID в другом подразделении, даже если та карточка ещё не импортирована). Найденное не под первичным MOID помечается.
 * У исследований одного пациента Patient ID бывает с хвостом: 12345-P (сделано не у нас, пациент принёс), 12345a, 12345aa …
 * (внутренние исследования клиники). Правило и настройку показа (moid.suffixed_studies) задаёт {@see Moid}.
 */
class PacsStudyFinder
{
    /**
     * MOID, по которым ищем: первичный MOID персоны и связанные (MOID карточек и их branch_moid, как в МИС, с приставкой филиала), без повторов.
     *
     * @param string[] $cardMoids
     * @return string[]
     */
    public static function patientIds(string $moid, array $cardMoids): array
    {
        $out = [];
        foreach (array_merge([$moid], $cardMoids) as $m) {
            $m = trim((string) $m);
            if ($m !== '') {
                $out[$m] = true;
            }
        }

        return array_map('strval', array_keys($out));
    }

    /**
     * Какой из MOID пациента стоит в начале Patient ID и хвост после него ('' — без хвоста), если исследование показывается по настройке;
     * иначе null. Берётся самый длинный подходящий MOID.
     *
     * @param string[] $moids
     * @return array{moid:string,tail:string}|null
     */
    public static function tailFor(string $patId, array $moids, ?string $show = null): ?array
    {
        $best = null;
        foreach ($moids as $m) {
            $t = Moid::tail($patId, (string) $m);
            if ($t !== null && ($best === null || strlen((string) $m) > strlen($best['moid']))) {
                $best = ['moid' => (string) $m, 'tail' => $t];
            }
        }

        return $best !== null && Moid::shown($best['tail'], $best['moid'], $show) ? $best : null;
    }

    /**
     * Совпадает ли дата рождения в PACS с датой рождения пациента клиники (сравнение по цифрам: 1975-03-02 и 19750302).
     * Нужна, чтобы заметить чужое исследование под тем же ИД (ошибка ввода на аппарате, тестовые ИД).
     *
     * @return string same | diff | unknown (у одной из сторон даты нет)
     */
    public static function dobState(?string $patientDob, ?string $pacsDob): string
    {
        $a = preg_replace('/\D+/', '', (string) $patientDob);
        $b = preg_replace('/\D+/', '', (string) $pacsDob);
        if ($a === '' || $b === '') {
            return 'unknown';
        }

        return $a === $b ? 'same' : 'diff';
    }

    /**
     * Какие из переданных StudyInstanceUID уже есть в PACS (поиск дублей присланных пациентом исследований). Запрос по индексу study_iuid, не более 500 UID за раз.
     *
     * @param string[] $uids
     * @return string[] найденные UID
     */
    public static function existingUids(array $uids): array
    {
        $uids = array_values(array_unique(array_filter($uids, static fn($u) => is_string($u) && preg_match('/^[0-9]+(\.[0-9]+)*$/', $u) === 1)));
        $servers = PacsServer::actives();
        if ($servers === []) {
            throw new \RuntimeException('Подключение к PACS не настроено: backend → Интеграции → PACS.');
        }
        $found = [];
        foreach ($servers as $srv) { // дубль может быть на любом включённом сервере; недоступный сервер — ошибка (проверка неполная)
            foreach (array_chunk($uids, 500) as $chunk) {
                $found = array_merge($found, (new Query())->select('study_iuid')->from('study')->where(['study_iuid' => $chunk])->column($srv->db()));
            }
        }

        return array_values(array_unique($found));
    }

    /**
     * Исследования по основам ИД со ВСЕХ включённых серверов PACS, новые сверху. Одно исследование (тот же StudyInstanceUID) на нескольких серверах
     * показывается один раз: строка берётся с первого по порядку сервера, `servers` — id всех серверов, где оно есть (в порядке серверов).
     * Недоступный сервер не ломает список: его id и причина попадают в $errors, список строится по остальным. Если недоступны все — исключение.
     *
     * @param array<int,string> $errors id сервера => причина (заполняется)
     */
    public static function studies(array $bases, int $limit = 200, array &$errors = []): array
    {
        if ($bases === []) {
            return [];
        }
        $show = Moid::show();
        $or = Moid::pacsCondition('p.pat_id', $bases, $show, 'n');
        $servers = PacsServer::actives();
        $byIuid = [];
        foreach ($servers as $srv) {
            try {
                $pq = PacsSchema::patientQuery($srv)->andWhere($or); // пациенты — отдельным запросом (см. Schema::patientQuery)
                $keys = PacsSchema::patientKeys($srv, $pq, 500);
                $rows = $keys === [] ? [] : PacsSchema::rows($srv, PacsSchema::studyQuery($srv)->andWhere(['s.patient_fk' => $keys])->limit($limit));
            } catch (\Throwable $e) {
                $errors[(int) $srv->id] = mb_strimwidth($e->getMessage(), 0, 200, '…');
                continue;
            }
            foreach ($rows as $r) {
                // страховка: то же правило на стороне PHP (если сервер сравнил иначе из-за коллации); хвост — для пометки «внутреннее»
                $hit = self::tailFor((string) $r['pat_id'], $bases, $show);
                if ($hit === null) {
                    continue;
                }
                $r['moid_tail'] = $hit['tail'];
                $r['moid_kind'] = Moid::kind($hit['tail'], $hit['moid']);
                $r['moid_base'] = $hit['moid'];
                $iuid = (string) $r['study_iuid'];
                if (!isset($byIuid[$iuid])) {
                    $r['server_id'] = (int) $srv->id;
                    $r['servers'] = [(int) $srv->id];
                    $byIuid[$iuid] = $r;
                } else {
                    $byIuid[$iuid]['servers'][] = (int) $srv->id;
                }
            }
        }
        if ($servers !== [] && count($errors) === count($servers)) {
            throw new \RuntimeException(implode('; ', $errors));
        }
        $out = array_values($byIuid);
        usort($out, static fn (array $a, array $b): int => strcmp((string) $b['study_datetime'], (string) $a['study_datetime']));

        return array_slice($out, 0, $limit);
    }

    /**
     * Серверы (включённые, по порядку), где есть исследование. Недоступные пропускаются. Нужен запасному серверу скачивания.
     *
     * @param int[] $exclude id серверов, которые не проверять
     * @return PacsServer[]
     */
    public static function serversWith(string $iuid, array $exclude = []): array
    {
        $out = [];
        foreach (PacsServer::actives() as $srv) {
            if (in_array((int) $srv->id, $exclude, true)) {
                continue;
            }
            try {
                if ((new Query())->from('study')->where(['study_iuid' => $iuid])->exists($srv->db())) {
                    $out[] = $srv;
                }
            } catch (\Throwable $e) {
                Yii::warning("PACS {$srv->name}: {$e->getMessage()}", 'pacs');
            }
        }

        return $out;
    }

    /**
     * Дополнительные сведения об исследованиях из PACS: заклад (InstitutionName), ділянка.
     * В dcm4chee это поля серий (institution, body_part).
     * Каждое поле читается отдельным запросом по индексу: если в этой версии PACS столбца нет, пропускается только оно, карточка не страдает.
     *
     * @param array<int,array{pk:mixed,server_id:mixed}> $studies строки исследований (pk у каждого сервера свой)
     * @return array<string,array<string,mixed>> «server_id:pk» исследования => institution[], body_part[], added_by[] (AE Title отправителя)
     */
    public static function extras(array $studies): array
    {
        $by = [];
        foreach ($studies as $st) {
            if (!empty($st['pk'])) {
                $by[(int) $st['server_id']][] = (int) $st['pk'];
            }
        }
        $result = [];
        foreach ($by as $serverId => $pks) {
            foreach (self::extrasOne((int) $serverId, array_values(array_unique($pks))) as $pk => $v) {
                $result[$serverId . ':' . $pk] = $v;
            }
        }

        return $result;
    }

    /** @param int[] $pks @return array<int,array<string,mixed>> */
    private static function extrasOne(int $serverId, array $pks): array
    {
        // «Family^Given» → «Family Given»; заглушки аппаратов («<FULL INSTITUTION NAME>», «UNKNOWN») не показываем
        $fmt = static function (string $v): string {
            $v = trim(preg_replace('/\s+/', ' ', str_replace('^', ' ', $v)));

            return ($v === '' || preg_match('/^<.*>$/', $v) === 1 || preg_match('/^(unknown|n\/a|none)( unknown)*$/i', $v) === 1) ? '' : $v;
        };
        $out = [];
        try {
            $srv = PacsServer::activeById($serverId) ?? throw new \RuntimeException('PACS выключен');
            $db = $srv->db();
        } catch (\Throwable $e) {
            return [];
        }
        $cols = self::seriesColumns($db);
        $queries = [];
        // added_by — «кем добавлено»: AE Title аппарата или станции, приславших серии (как в списке «Исследования в PACS»)
        foreach (['institution' => 'institution', 'body_part' => 'body_part', 'added_by' => PacsSchema::sourceColumn($srv)] as $key => $col) {
            if (in_array($col, $cols, true)) {
                $queries[$key] = (new Query())->select(['study_fk', 'v' => $col])->distinct()->from('series')->where(['study_fk' => $pks]);
            }
        }
        foreach ($queries as $key => $q) {
            try {
                $rows = $q->all($db);
            } catch (\Throwable $e) {
                Yii::info("PACS: поле $key недоступно: " . $e->getMessage(), 'pacs'); // не ошибка: в этой версии PACS поля может не быть
                continue;
            }
            foreach ($rows as $r) {
                $v = $fmt((string) $r['v']);
                if ($v !== '' && !in_array($v, $out[(int) $r['study_fk']][$key] ?? [], true)) {
                    $out[(int) $r['study_fk']][$key][] = $v;
                }
            }
        }
        return $out;
    }

    /** Столбцы таблицы series этого PACS (определяется один раз за запрос; схема у версий dcm4chee различается). @return string[] */
    public static function seriesColumns($db): array
    {
        static $cache = [];
        $id = spl_object_id($db);
        if (!isset($cache[$id])) {
            try {
                $cache[$id] = array_map('strval', array_column($db->createCommand('SHOW COLUMNS FROM series')->queryAll(), 'Field'));
            } catch (\Throwable $e) {
                $cache[$id] = ['institution', 'body_part']; // не удалось узнать схему: пробуем только поля, которые есть во всех версиях
            }
        }

        return $cache[$id];
    }

    /**
     * Для карточки пациента: ИД поиска, исследования или текст ошибки (страница не должна падать, если PACS недоступен).
     *
     * @param PatientMisCard[] $cards
     * @param array<int,\common\models\Branch> $branches по id (не нужны: MOID карточки уже с приставкой; параметр оставлен для вызывающих)
     * @return array{configured:bool,ids:string[],studies:array,error:?string,warnings:string[]} warnings — недоступные серверы (список неполный); studies[]: servers (на каких серверах есть: id и название), строки PACS + dob_state, moid_tail, moid_base (под каким MOID найдено), moid_kind (plain|external|internal), external, internal, not_primary (не под первичным MOID), decision (approved|hidden|null), size
     */
    public static function forPatient(Patient $patient, array $cards, array $branches = []): array
    {
        $linked = [];
        foreach ($cards as $c) {
            $linked[] = (string) $c->moid;
            $linked[] = (string) $c->branch_moid;
        }
        // карточки, объединённые в МИС (spec/PATIENT-MERGE.md, 16): в МИС их больше нет, а исследования в PACS остались под их MOID
        foreach (\common\models\PatientMisCard::find()->select(['moid'])->where(['patient_id' => $patient->id])->andWhere(['not', ['merged_into' => null]])->column() as $m) {
            $linked[] = (string) $m;
        }
        $ids = self::patientIds((string) $patient->moid, $linked);
        $servers = [];
        foreach (PacsServer::actives() as $srv) {
            $servers[(int) $srv->id] = (string) $srv->name;
        }
        if ($servers === []) {
            return ['configured' => false, 'ids' => $ids, 'studies' => [], 'error' => null, 'warnings' => []];
        }
        try {
            $failed = [];
            $studies = self::studies($ids, 200, $failed);
            $warnings = [];
            foreach ($failed as $sid => $why) {
                $name = $servers[$sid] ?? $sid;
                $warnings[] = self::seesDetails()
                    ? Yii::t('medadmin', 'Сервер PACS «{name}» недоступен — список исследований может быть неполным: {error}', ['name' => $name, 'error' => $why])
                    : Yii::t('medadmin', 'Сервер PACS «{name}» недоступен — список исследований может быть неполным.', ['name' => $name]);
            }
            foreach ($studies as &$st) {
                $st['servers'] = array_map(static fn (int $id): array => ['id' => $id, 'name' => $servers[$id] ?? (string) $id], $st['servers']);
                $st['server_name'] = $servers[(int) $st['server_id']] ?? '';
                $st['dob_state'] = self::dobState($patient->dob, $st['pat_birthdate'] ?? null);
                $st['external'] = $st['moid_kind'] === Moid::EXTERNAL; // «-P»: сделано не у нас, принесено пациентом
                $st['internal'] = $st['moid_kind'] === Moid::INTERNAL; // 12345a: внутреннее исследование клиники (КТ-симуляция и т. п.)
                // по правилам — под первичным MOID; под MOID филиала — ошибка отправки, показываем
                $st['not_primary'] = trim((string) $patient->moid) !== '' && $st['moid_base'] !== trim((string) $patient->moid);
            }
            unset($st);
            $decisions = \common\models\PatientStudyApproval::forPatient((int) $patient->id);
            $sizes = \common\models\PacsStudySize::forIuids(array_column($studies, 'study_iuid'));
            $latest = StudyProgress::latestFor((int) $patient->id, array_column($studies, 'study_iuid')); // задание прежнего пути или ход задачи архива
            $extras = self::extras($studies);
            foreach ($studies as &$st) {
                $st['decision'] = isset($decisions[$st['study_iuid']]) ? $decisions[$st['study_iuid']]->decision : null;
                $st['decided_by'] = isset($decisions[$st['study_iuid']]) ? (int) $decisions[$st['study_iuid']]->decided_by : null;
                $st['decided_at'] = isset($decisions[$st['study_iuid']]) ? (int) $decisions[$st['study_iuid']]->decided_at : null;
                $st['size'] = $sizes[$st['study_iuid']] ?? null;
                $st += $extras[$st['server_id'] . ':' . $st['pk']] ?? [];
                $st['job'] = $latest[$st['study_iuid']]['job'] ?? null;
                $st['archive'] = $latest[$st['study_iuid']]['archive'] ?? null;
                if ($st['archive'] !== null && $st['archive']->retention_state === 'deleted') {
                    // архив стёрт вместе с кабинетом пациента: запись остаётся в истории и в списке «Сроки хранения», но у исследования его уже нет —
                    // карточка выглядит как у ещё не обработанного (подтвердить — и архив создастся заново), без статуса «Архив удалён»
                    $st['archive'] = null;
                    if ($st['job'] === null || in_array($st['job']->status, ['done', 'cancelled'], true)) {
                        $st['job'] = null;
                    }
                }
            }
            unset($st);

            return ['configured' => true, 'ids' => $ids, 'studies' => $studies, 'error' => null, 'warnings' => $warnings];
        } catch (\Throwable $e) {
            Yii::warning('PACS: ' . $e->getMessage(), 'pacs');

            return ['configured' => true, 'ids' => $ids, 'studies' => [], 'error' => self::seesDetails()
                ? Yii::t('medadmin', 'PACS «{name}» недоступен: {error}', ['name' => implode(', ', $servers), 'error' => mb_strimwidth($e->getMessage(), 0, 200, '…')])
                : Yii::t('medadmin', 'PACS «{name}» недоступен.', ['name' => implode(', ', $servers)]), 'warnings' => []];
        }
    }

    /** Технические подробности сбоя PACS (текст ошибки сервера БД) видит только IT; мед. администратору — лишь что сервер недоступен. */
    private static function seesDetails(): bool
    {
        $u = Yii::$app->has('user') ? Yii::$app->user : null;

        return $u !== null && !$u->isGuest && Yii::$app->authManager->checkAccess($u->id, 'manageSystem');
    }
}
