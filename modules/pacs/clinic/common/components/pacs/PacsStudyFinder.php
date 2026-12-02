<?php

declare(strict_types=1);

namespace common\components\pacs;

use common\models\Patient;
use common\models\PacsServer;
use common\models\PatientMisCard;
use Yii;
use yii\db\Expression;
use yii\db\Query;

/**
 * Список исследований пациента из PACS (dcm4chee 2.x, только чтение; подключение — backend → Система → PACS).
 *
 * Ищем по ИД самого пациента. У исследований одного пациента Patient ID бывает с разными окончаниями: 12345, 12345-P
 * («-P» — исследование сделано не у нас, пациент принёс его на диске или прислал), 12345a, 12345aa … Поэтому ищем по началу ИД
 * (LIKE '12345%'), но после основы не должно идти цифры: иначе нашлись бы чужие 123456, 1234567. Для карточек в филиалах основа —
 * приставка подразделения + ИД в МИС.
 */
class PacsStudyFinder
{
    /**
     * Основы Patient ID, от которых ищем по началу.
     *
     * @param string $moid ИД пациента (главная клиника)
     * @param array<int,array{prefix:string,moid:string}> $cards карточки в подразделениях: приставка подразделения и ИД в МИС
     * @return string[]
     */
    public static function patientIds(string $moid, array $cards): array
    {
        $bases = [trim($moid)];
        foreach ($cards as $c) {
            if (trim((string) ($c['moid'] ?? '')) !== '') { // приставка без ИД — не идентификатор
                $bases[] = trim((string) ($c['prefix'] ?? '')) . trim((string) $c['moid']);
            }
        }
        $out = [];
        foreach ($bases as $b) {
            if ($b !== '') {
                $out[$b] = true;
            }
        }

        return array_map('strval', array_keys($out));
    }

    /** Относится ли Patient ID из PACS к основе: начинается с неё, и дальше не цифра (12345, 12345-P, 12345a — да; 123456 — нет). */
    public static function matchesBase(string $patId, string $base): bool
    {
        $patId = trim($patId);
        if ($base === '' || !str_starts_with($patId, $base)) {
            return false;
        }
        $next = substr($patId, strlen($base), 1);

        return $next === '' || !ctype_digit($next);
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
        $or = ['or'];
        foreach (array_values($bases) as $i => $base) {
            $or[] = [
                'and',
                // начало ИД (по индексу); % и _ внутри самого ИД экранируем, сам шаблон — без повторного экранирования
                ['like', 'p.pat_id', addcslashes($base, '%_\\') . '%', false],
                // сразу после основы — не цифра (позиции в символах)
                new Expression("SUBSTRING(p.pat_id, :n{$i}, 1) NOT BETWEEN '0' AND '9'", [":n{$i}" => mb_strlen($base) + 1]),
            ];
        }
        $servers = PacsServer::actives();
        $byIuid = [];
        foreach ($servers as $srv) {
            try {
                $pq = PacsSchema::patientQuery($srv)->andWhere($or); // пациенты — отдельным запросом (см. PacsSchema::patientQuery)
                $keys = PacsSchema::patientKeys($srv, $pq, 500);
                $rows = $keys === [] ? [] : PacsSchema::rows($srv, PacsSchema::studyQuery($srv)->andWhere(['s.patient_fk' => $keys])->limit($limit));
            } catch (\Throwable $e) {
                $errors[(int) $srv->id] = mb_strimwidth($e->getMessage(), 0, 200, '…');
                continue;
            }
            foreach ($rows as $r) {
                // страховка: то же правило на стороне PHP (если сервер сравнил иначе из-за коллации)
                $ok = false;
                foreach ($bases as $b) {
                    if (self::matchesBase((string) $r['pat_id'], $b)) {
                        $ok = true;
                        break;
                    }
                }
                if (!$ok) {
                    continue;
                }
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
     * @param array<int,\common\models\Branch> $branches по id
     * @return array{configured:bool,ids:string[],studies:array,error:?string,warnings:string[]} warnings — недоступные серверы (список неполный); studies[]: servers (на каких серверах есть: id и название), строки PACS + dob_state, external, decision (approved|hidden|null), size
     */
    public static function forPatient(Patient $patient, array $cards, array $branches): array
    {
        $suffix = (string) Yii::$app->settings->get('patient_id.other_clinic_suffix');
        $list = [];
        foreach ($cards as $c) {
            $list[] = ['prefix' => (string) (isset($branches[$c->branch_id]) ? $branches[$c->branch_id]->patient_id_prefix : ''), 'moid' => (string) $c->mis_moid];
        }
        $ids = self::patientIds((string) $patient->moid, $list);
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
                $st['external'] = $suffix !== '' && str_ends_with(trim((string) $st['pat_id']), $suffix); // «-P»: сделано не у нас, принесено пациентом
            }
            unset($st);
            $decisions = \common\models\PatientStudyApproval::forPatient((int) $patient->id);
            $sizes = \common\models\PacsStudySize::forIuids(array_column($studies, 'study_iuid'));
            $jobs = \common\models\PacsDownloadJob::latestFor(array_column($studies, 'study_iuid'));
            $archives = \common\models\StudyArchive::forJobs(array_map(static fn ($j) => (int) $j->id, $jobs));
            $extras = self::extras($studies);
            foreach ($studies as &$st) {
                $st['decision'] = isset($decisions[$st['study_iuid']]) ? $decisions[$st['study_iuid']]->decision : null;
                $st['decided_by'] = isset($decisions[$st['study_iuid']]) ? (int) $decisions[$st['study_iuid']]->decided_by : null;
                $st['decided_at'] = isset($decisions[$st['study_iuid']]) ? (int) $decisions[$st['study_iuid']]->decided_at : null;
                $st['size'] = $sizes[$st['study_iuid']] ?? null;
                $st += $extras[$st['server_id'] . ':' . $st['pk']] ?? [];
                $st['job'] = $jobs[$st['study_iuid']] ?? null;
                $st['archive'] = isset($jobs[$st['study_iuid']]) ? ($archives[(int) $jobs[$st['study_iuid']]->id] ?? null) : null;
                if ($st['archive'] !== null && $st['archive']->retention_state === 'deleted') {
                    // архив стёрт вместе с кабинетом пациента: запись остаётся в истории и в списке «Сроки хранения», но у исследования его уже нет —
                    // карточка выглядит как у ещё не обработанного (подтвердить — и архив создастся заново), без статуса «Архив удалён»
                    $st['archive'] = null;
                    if (in_array($st['job']->status, [\common\models\PacsDownloadJob::DONE, \common\models\PacsDownloadJob::CANCELLED], true)) {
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
