<?php

namespace console\controllers;

use Yii;
use yii\console\Controller;
use yii\console\ExitCode;
use yii\db\Connection;
use yii\db\Expression;
use yii\db\Query;
use common\components\pacs\PacsSchema;
use common\components\patient\Moid;

/**
 * Разведка базы PACS (dcm4chee 2.x): версия, таблицы, колонки, примеры строк, формат Patient ID, исследования пациента.
 * Только чтение (SELECT). Подключение: настройки из backend (Система → PACS), если не заданы --dsn/--user/--password и переменные окружения.
 *
 *   php yii pacs/inspect --dsn='mysql:host=192.168.1.201;dbname=pacsdb' --user=study --password=...
 *   PACS_DSN=... PACS_USER=... PACS_PASSWORD=... php yii pacs/inspect
 *   php yii pacs/schema --server=2 > pacs-schema.txt   # структура базы PACS (любой версии): таблицы, SHOW CREATE TABLE, число строк; без данных пациентов
 *   php yii pacs/studies <PatientID> --dsn=... --user=... --password=...
 *   php yii pacs/match            # сверка Patient ID из PACS с пациентами клиники (форматы, совпадения, коллизии); только чтение
 *   php yii pacs/retrieve <StudyUID> # проверка скачивания вручную (C-MOVE на свободном приёмнике): число файлов, сверка с PACS, команда; --force — заново, даже если уже скачано
 *   php yii pacs/jobs               # последние задания скачивания
 *   php yii pacs/archive-test       # самотест упаковки: маленький зашифрованный архив во временной папке (проверка 7-Zip и настроек)
 *   php yii pacs/archive <jobId>    # упаковать скачанное задание сейчас (без воркера); печатает имя и пароль архива
 *   php yii pacs/archives           # последние архивы
 *   php yii pacs/upload <jobId>     # выгрузить готовый архив задания в хранилище сейчас (без воркера)
 *   php yii pacs/archive-bench [папка] [--mb=300]  # замер скорости и размера архивации на ваших снимках: уровни сжатия, AES/ZipCrypto, потоки, Info-ZIP для сравнения
 *   (задания выполняет воркер pacs-download: systemctl enable --now medportal-worker@pacs-download)
 *   --server=<id>  сервер PACS из backend (по умолчанию первый включённый) для команд, читающих базу PACS
 *   --mask=0   показывать ФИО и даты рождения как есть (по умолчанию маскируются: «И*** П***», только год рождения)
 */
class PacsController extends Controller
{
    public $dsn;
    /** @var int|string|null id сервера PACS из backend (пусто — первый включённый) */
    public $server;
    public $user;
    public $password;
    /** @var int|bool маскировать персональные данные в выводе */
    public $mask = 1;
    /** @var bool retrieve: выполнить заново, даже если исследование уже скачано */
    public $force = false;
    /** @var int archive-bench: сколько мегабайт брать для замера */
    public $mb = 300;

    public function options($actionID)
    {
        return array_merge(parent::options($actionID), ['dsn', 'user', 'password', 'server', 'mask', 'force', 'mb']);
    }

    private function db(): Connection
    {
        if ($this->dsn === null && $this->user === null) {
            $srv = $this->server ? \common\models\PacsServer::activeById((int) $this->server) : (\common\models\PacsServer::actives()[0] ?? null);
            if ($srv !== null) {
                return $srv->db(); // настройки из backend (Интеграции → PACS); --server=<id> — не первый сервер
            }
        }
        $dsn = $this->dsn ?: getenv('PACS_DSN');
        if (!$dsn) {
            throw new \RuntimeException('Укажите --dsn (и --user, --password) или переменные PACS_DSN, PACS_USER, PACS_PASSWORD.');
        }

        return new Connection(['dsn' => $dsn, 'username' => $this->user ?? (string) getenv('PACS_USER'), 'password' => $this->password ?? (string) getenv('PACS_PASSWORD'), 'charset' => 'utf8', 'enableSchemaCache' => false]);
    }

    private function mask(string $field, $value): string
    {
        $v = $value === null ? '—' : (string) $value;
        if (!(int) $this->mask || $v === '—') {
            return $v;
        }
        if (in_array($field, ['pat_name', 'pat_name_ideographic'], true)) {
            return implode(' ', array_map(static fn ($p) => $p === '' ? '' : mb_substr($p, 0, 1) . '***', preg_split('/[\^\s]+/u', $v)));
        }
        if (in_array($field, ['pat_birthdate', 'pat_birthtime'], true)) {
            return substr($v, 0, 4) . '-**-**';
        }

        return $v;
    }

    private function rows(array $rows): void
    {
        foreach ($rows as $row) {
            $parts = [];
            foreach ($row as $k => $v) {
                $parts[] = $k . '=' . mb_strimwidth($this->mask($k, $v), 0, 60, '…');
            }
            $this->stdout('  ' . implode(' | ', $parts) . "\n");
        }
    }

    public function actionInspect(): int
    {
        try {
            $db = $this->db();
            $this->stdout('Версия MySQL: ' . (new Query())->select(new Expression('VERSION()'))->scalar($db) . "\n\n");

            $this->stdout("== Таблицы (по убыванию числа строк) ==\n");
            $tables = (new Query())->select(['table_name', 'table_rows'])->from('information_schema.tables')
                ->where('table_schema = DATABASE()')->orderBy(['table_rows' => SORT_DESC])->all($db);
            foreach ($tables as $t) {
                $this->stdout(sprintf("  %-32s %s\n", $t['table_name'] ?? $t['TABLE_NAME'], $t['table_rows'] ?? $t['TABLE_ROWS']));
            }
            $names = array_map(static fn ($t) => $t['table_name'] ?? $t['TABLE_NAME'], $tables);

            $this->stdout("\n== Колонки ключевых таблиц ==\n");
            $watch = array_values(array_intersect(['patient', 'study', 'series', 'instance', 'files', 'filesystem', 'location', 'patient_id'], $names));
            if ($watch !== []) {
                $cols = (new Query())->select(['table_name', 'column_name', 'column_type'])->from('information_schema.columns')
                    ->where('table_schema = DATABASE()')->andWhere(['table_name' => $watch])->orderBy(['table_name' => SORT_ASC, 'ordinal_position' => SORT_ASC])->all($db);
                $by = [];
                foreach ($cols as $c) {
                    $by[$c['table_name'] ?? $c['TABLE_NAME']][] = ($c['column_name'] ?? $c['COLUMN_NAME']) . ' ' . ($c['column_type'] ?? $c['COLUMN_TYPE']);
                }
                foreach ($by as $table => $list) {
                    $this->stdout("  $table: " . implode(', ', $list) . "\n");
                }
            }

            if (in_array('patient', $names, true)) {
                $this->stdout("\n== Формат Patient ID ==\n");
                $stat = (new Query())->select([
                    'total' => 'COUNT(*)',
                    'with_dash' => "SUM(pat_id LIKE '%-%')",
                    'min_len' => 'MIN(CHAR_LENGTH(pat_id))',
                    'max_len' => 'MAX(CHAR_LENGTH(pat_id))',
                    'empty_id' => "SUM(pat_id IS NULL OR pat_id = '')",
                ])->from('patient')->one($db);
                $this->rows([$stat]);
                $this->stdout("  Примеры (последние добавленные):\n");
                $this->rows((new Query())->select(['pk', 'pat_id', 'pat_id_issuer', 'pat_name', 'pat_birthdate', 'pat_sex'])->from('patient')->orderBy(['pk' => SORT_DESC])->limit(5)->all($db));
                $this->stdout("  Самые частые окончания (после последнего «-»):\n");
                $this->rows((new Query())->select(['suffix' => "SUBSTRING_INDEX(pat_id, '-', -1)", 'cnt' => 'COUNT(*)'])->from('patient')->where(['like', 'pat_id', '-'])->groupBy('suffix')->orderBy(['cnt' => SORT_DESC])->limit(8)->all($db));
            }

            if (in_array('study', $names, true)) {
                $this->stdout("\n== Последние исследования ==\n");
                $srv = $this->schemaServer($db);
                $this->rows(PacsSchema::rows($srv, PacsSchema::studyQuery($srv)->limit(3), $db));
            }
            foreach (['files', 'filesystem'] as $t) {
                if (in_array($t, $names, true)) {
                    $this->stdout("\n== $t (2 строки) ==\n");
                    $this->rows((new Query())->from($t)->orderBy(['pk' => SORT_DESC])->limit(2)->all($db));
                }
            }
        } catch (\Throwable $e) {
            $this->stderr('Ошибка: ' . $e->getMessage() . "\n");

            return ExitCode::UNSPECIFIED_ERROR;
        }

        return ExitCode::OK;
    }

    /**
     * Структура базы PACS любой версии (dcm4chee 2.x и dcm4chee-arc 5.x) для настройки запросов: версия сервера, таблицы с числом строк,
     * SHOW CREATE TABLE ключевых таблиц, версия схемы (flyway). Данные пациентов не читаются — только описание таблиц и счётчики.
     */
    public function actionSchema(): int
    {
        try {
            $db = $this->db();
            $driver = $db->getDriverName();
            $this->stdout('Сервер БД: ' . (string) (new Query())->select(new Expression('VERSION()'))->scalar($db) . " ($driver)\n\n");
            if ($driver === 'pgsql') {
                $tables = (new Query())->select(['table_name'])->from('information_schema.tables')->where(['table_schema' => 'public'])->orderBy('table_name')->column($db);
            } else {
                $tables = (new Query())->select(['table_name'])->from('information_schema.tables')->where('table_schema = DATABASE()')->orderBy('table_name')->column($db);
            }
            // примерное число строк из служебной таблицы: COUNT(*) на больших таблицах PACS (instance, series) идёт минутами
            $approx = $driver === 'pgsql' ? [] : (new Query())->select(['table_rows'])->from('information_schema.tables')->where('table_schema = DATABASE()')->indexBy('table_name')->column($db);
            $this->stdout("== Таблицы ==\n" . implode(', ', $tables) . "\n\n");
            $watch = ['patient', 'patient_id', 'study', 'series', 'instance', 'study_query_attrs', 'series_query_attrs', 'code', 'issuer', 'files', 'location', 'filesystem', 'study_permission', 'metadata', 'series_attrs', 'study_attrs', 'patient_attrs', 'dicomattrs'];
            foreach (array_values(array_intersect($watch, $tables)) as $t) {
                $this->stdout("== $t ==\n");
                try {
                    $this->stdout('строк (примерно): ' . ($approx[$t] ?? $approx[strtoupper($t)] ?? '?') . "\n");
                    if ($driver === 'pgsql') {
                        $cols = (new Query())->select(["column_name || ' ' || data_type || ' ' || coalesce(character_maximum_length::text, '') || (CASE WHEN is_nullable = 'NO' THEN ' NOT NULL' ELSE '' END)"])
                            ->from('information_schema.columns')->where(['table_schema' => 'public', 'table_name' => $t])->orderBy('ordinal_position')->column($db);
                        $this->stdout(implode("\n", $cols) . "\n\n");
                    } else {
                        $row = $db->createCommand('SHOW CREATE TABLE ' . $db->quoteTableName($t))->queryOne();
                        $this->stdout((string) ($row['Create Table'] ?? implode(' ', (array) $row)) . "\n\n");
                    }
                } catch (\Throwable $e) {
                    $this->stdout('не прочитана: ' . $e->getMessage() . "\n\n");
                }
            }
            foreach (['flyway_schema_history', 'schema_version'] as $t) {
                if (in_array($t, $tables, true)) {
                    $this->stdout("== $t (последние версии) ==\n");
                    try {
                        foreach ((new Query())->select(['version', 'description'])->from($t)->orderBy(['installed_rank' => SORT_DESC])->limit(5)->all($db) as $r) {
                            $this->stdout('  ' . $r['version'] . '  ' . $r['description'] . "\n");
                        }
                    } catch (\Throwable $e) {
                        $this->stdout('не прочитана: ' . $e->getMessage() . "\n");
                    }
                }
            }
        } catch (\Throwable $e) {
            $this->stderr('Ошибка: ' . $e->getMessage() . "\n");

            return ExitCode::UNSPECIFIED_ERROR;
        }

        return ExitCode::OK;
    }

    /**
     * Сверка Patient ID из PACS с пациентами клиники: какая доля находится по MOID (как есть или MOID + хвост), совпадают ли даты рождения,
     * какие хвосты после MOID встречаются (внешний «-P», внутренние 12345a …) и сколько из них скрыто настройкой moid.suffixed_studies,
     * и есть ли «коллизии» — один Patient ID у людей с разными датами рождения (тогда искать исследования только по ID нельзя).
     * Ключи клиники: первичный MOID (patient.moid) и связанные — MOID карточек (patient_mis_card.moid, в филиале уже с приставкой) и их branch_moid;
     * найденное не под первичным MOID (not_primary) — ошибка отправки в PACS.
     */
    public function actionMatch(): int
    {
        try {
            $db = $this->db();
            $show = Moid::show();
            $digits = static fn ($v) => preg_replace('/\D+/', '', (string) $v);

            // ключи — все связанные MOID (как ищет карточка пациента): первичный, MOID карточек и их branch_moid
            $ours = [];
            $primary = [];
            foreach ((new Query())->select(['p.moid', 'c.dob'])->from(['p' => '{{%patient}}'])->innerJoin(['c' => '{{%patient_mis_card}}'], 'c.patient_id = p.id AND c.moid = p.moid')->where(['p.merged_into_id' => null])->each(2000) as $r) {
                $ours[(string) $r['moid']] = $digits($r['dob']);
                $primary[(string) $r['moid']] = true;
            }
            foreach ((new Query())->select(['moid', 'branch_moid', 'dob'])->from('{{%patient_mis_card}}')->each(2000) as $r) {
                foreach ([$r['moid'], $r['branch_moid']] as $k) {
                    $k = trim((string) $k);
                    if ($k !== '') {
                        $ours[$k] = $ours[$k] ?? $digits($r['dob']);
                    }
                }
            }
            $this->stdout('MOID в клинике (первичные и связанные): ' . count($ours) . ', из них первичных ' . count($primary) . "; с хвостом показываются: {$show}\n");

            $st = array_fill_keys(['rows', 'exact', 'external', 'internal', 'hidden', 'not_primary', 'nomatch', 'dob_same', 'dob_diff', 'dob_missing'], 0);
            $samples = [];
            $notPrimary = [];
            $tails = [];
            foreach ((new Query())->select(['pat_id', 'pat_birthdate'])->from('patient')->each(5000, $db) as $r) {
                $id = trim((string) $r['pat_id']);
                $st['rows']++;
                $base = Moid::fromPacsId($id);
                if (isset($ours[$id])) {
                    $st['exact']++;
                    $dob = $ours[$id];
                    $base = $id;
                } elseif ($base !== '' && isset($ours[$base]) && ($tail = Moid::tail($id, $base)) !== null) {
                    $kind = Moid::kind($tail, $base);
                    $st[$kind]++;
                    $tails[$tail][$kind] = ($tails[$tail][$kind] ?? 0) + 1;
                    if (!Moid::shown($tail, $base, $show)) {
                        $st['hidden']++;
                    }
                    $dob = $ours[$base];
                } else {
                    $st['nomatch']++;
                    if (count($samples) < 8) {
                        $samples[] = $id;
                    }
                    continue;
                }
                if (!isset($primary[$base])) { // по правилам — под первичным MOID; под MOID филиала — ошибка отправки
                    $st['not_primary']++;
                    if (count($notPrimary) < 8) {
                        $notPrimary[] = $id;
                    }
                }
                $pd = $digits($r['pat_birthdate']);
                $st[$pd === '' || $dob === '' ? 'dob_missing' : ($pd === $dob ? 'dob_same' : 'dob_diff')]++;
            }
            $this->stdout("\n== Сверка Patient ID (строк patient в PACS) ==\n");
            $this->rows([$st]);
            $this->stdout('  exact — ровно MOID; external/internal — MOID + хвост другой клиники / внутренний; hidden — из них скрыто настройкой; not_primary — не под первичным MOID (ошибка отправки).' . "\n");
            $this->stdout('  Не под первичным MOID, примеры: ' . implode(', ', $notPrimary) . "\n");
            $this->stdout('  Не найдены, примеры Patient ID: ' . implode(', ', $samples) . "\n");
            // хвост и вид (у одного хвоста вид зависит от подразделения MOID: «-P» внешний только у главной клиники)
            $flat = [];
            foreach ($tails as $t => $byKind) {
                foreach ($byKind as $k => $n) {
                    $flat[] = [(string) $t, $k, $n];
                }
            }
            usort($flat, static fn (array $a, array $b): int => $b[2] <=> $a[2]);
            $this->stdout("\n== Хвосты после MOID (сколько строк) ==\n");
            foreach (array_slice($flat, 0, 20) as [$t, $k, $n]) {
                $hidden = $show === Moid::SHOW_NONE || ($show === Moid::SHOW_EXTERNAL && $k === Moid::INTERNAL);
                $this->stdout(sprintf("  %-10s %7d  %s%s\n", $t, $n, $k === Moid::EXTERNAL ? 'другая клиника' : 'внутреннее', $hidden ? ' (скрыто настройкой)' : ''));
            }
            if (count($flat) > 20) {
                $this->stdout('  … ещё ' . (count($flat) - 20) . " видов\n");
            }

            $sub = (new Query())->select(['pat_id'])->from('patient')->groupBy('pat_id')->having('COUNT(DISTINCT pat_birthdate) > 1');
            $this->stdout("\n== Коллизии: один Patient ID, разные даты рождения ==\n  Таких ID: " . (new Query())->from(['t' => $sub])->count('*', $db) . "\n  Примеры:\n");
            $this->rows((new Query())->select(['pat_id', 'birthdates' => 'COUNT(DISTINCT pat_birthdate)', 'rows' => 'COUNT(*)'])->from('patient')->groupBy('pat_id')->having('COUNT(DISTINCT pat_birthdate) > 1')->orderBy(['birthdates' => SORT_DESC, 'rows' => SORT_DESC])->limit(8)->all($db));
        } catch (\Throwable $e) {
            $this->stderr('Ошибка: ' . $e->getMessage() . "\n");

            return ExitCode::UNSPECIFIED_ERROR;
        }

        return ExitCode::OK;
    }

    /** Короткая проверка подключения (её вызывает кнопка в backend): версия, число исследований, дата последнего. */
    public function actionProbe(): int
    {
        try {
            $db = $this->db();
            $v = (new Query())->select(new Expression('VERSION()'))->scalar($db);
            $srv = $this->schemaServer($db);
            $bad = PacsSchema::mismatch($srv);
            if ($bad !== null) {
                throw new \RuntimeException($bad);
            }
            $n = (new Query())->from('study')->count('*', $db);
            $last = PacsSchema::isV5($srv)
                ? PacsSchema::rows($srv, PacsSchema::studyQuery($srv)->limit(1), $db)[0]['study_datetime'] ?? null
                : (new Query())->from('study')->max('study_datetime', $db);
            $this->stdout('PACS ' . (PacsSchema::isV5($srv) ? 'dcm4chee-arc 5.x' : 'dcm4chee 2.x') . ", БД $v, исследований $n, последнее " . ($last ?: '—') . ".\n");
        } catch (\Throwable $e) {
            $this->stderr('Ошибка: ' . $e->getMessage() . "\n");

            return ExitCode::UNSPECIFIED_ERROR;
        }

        return ExitCode::OK;
    }

    /**
     * Выполнить одно задание скачивания (его запускает воркер pacs-download по одному процессу на скачивание; приёмник уже занят воркером).
     * Результат, команда и вывод утилиты пишутся в журнал задания.
     */
    public function actionDownloadJob(int $jobId, int $receiverId): int
    {
        try {
            $job = \common\models\PacsDownloadJob::findOne($jobId) ?? throw new \RuntimeException("Нет задания $jobId.");
            $rcv = \common\models\PacsReceiver::findOne($receiverId) ?? throw new \RuntimeException("Нет приёмника $receiverId.");
            $status = (new \common\components\pacs\PacsDownloadService())->run($job, $rcv);
            $this->stdout("Задание $jobId: $status.\n");

            return $status === \common\models\PacsDownloadJob::ERROR ? ExitCode::UNSPECIFIED_ERROR : ExitCode::OK;
        } catch (\Throwable $e) {
            $this->stderr('Ошибка: ' . $e->getMessage() . "\n");

            return ExitCode::UNSPECIFIED_ERROR;
        }
    }

    /**
     * Выполнить подготовку одного исследования: DICOMDIR, кадры браузерного просмотрщика (его запускает воркер pacs-prepare по одному процессу).
     */
    public function actionPrepareJob(int $jobId): int
    {
        try {
            $job = \common\models\PacsDownloadJob::findOne($jobId) ?? throw new \RuntimeException("Нет задания $jobId.");
            $status = (new \common\components\pacs\PacsPrepareService())->run($job);
            $this->stdout("Задание $jobId: $status.\n");

            return $status === \common\models\PacsDownloadJob::ERROR ? ExitCode::UNSPECIFIED_ERROR : ExitCode::OK;
        } catch (\Throwable $e) {
            $this->stderr('Ошибка: ' . $e->getMessage() . "\n");

            return ExitCode::UNSPECIFIED_ERROR;
        }
    }

    /**
     * Выполнить сжатие одного скачанного исследования (его запускает воркер pacs-compress по одному процессу на сжатие).
     */
    public function actionCompressJob(int $jobId): int
    {
        try {
            $job = \common\models\PacsDownloadJob::findOne($jobId) ?? throw new \RuntimeException("Нет задания $jobId.");
            $status = (new \common\components\pacs\PacsCompressService())->run($job);
            $this->stdout("Задание $jobId: $status.\n");

            return $status === \common\models\PacsDownloadJob::ERROR ? ExitCode::UNSPECIFIED_ERROR : ExitCode::OK;
        } catch (\Throwable $e) {
            $this->stderr('Ошибка: ' . $e->getMessage() . "\n");

            return ExitCode::UNSPECIFIED_ERROR;
        }
    }

    /**
     * Проверка скачивания вручную, без воркера: ставит исследование в очередь и сразу выполняет на первом свободном приёмнике.
     * Покажет число файлов, сверку с PACS и точную команду скачивания.
     */
    public function actionRetrieve(string $studyUid): int
    {
        try {
            $job = \common\models\PacsDownloadJob::enqueue($studyUid, null, null);
            if (!$job->pacs_server_id || $this->server) {
                // сервер: --server, иначе первый, где исследование есть
                $srv = $this->server ? \common\models\PacsServer::activeById((int) $this->server)
                    : (\common\components\pacs\PacsStudyFinder::serversWith($studyUid)[0] ?? (\common\models\PacsServer::actives()[0] ?? null));
                if ($srv === null) {
                    throw new \RuntimeException('Нет включённого сервера PACS: backend → Интеграции → PACS.');
                }
                $job->updateAttributes(['pacs_server_id' => $srv->id]);
            }
            $rcv = \common\models\PacsReceiver::find()->where(['active' => 1, 'busy_job_id' => null, 'server_id' => $job->pacs_server_id])->orderBy('id')->all();
            if ($rcv === []) {
                throw new \RuntimeException('Нет свободных включённых приёмников этого сервера: backend → Интеграции → PACS.');
            }
            if ($job->status === \common\models\PacsDownloadJob::DONE && $this->force) {
                $job->requeue(); // повторное скачивание и упаковка (например, после смены раскладки или настроек)
            }
            if ($job->status === \common\models\PacsDownloadJob::DONE) {
                $this->stdout("Уже скачано: задание {$job->id}, {$job->files_got} файлов, {$job->dir}.\n");

                return ExitCode::OK;
            }
            if (in_array($job->status, [\common\models\PacsDownloadJob::DOWNLOADED, \common\models\PacsDownloadJob::COMPRESSED], true)) {
                $this->stdout("Исследование скачано и ждёт сжатия/подготовки (задание {$job->id}) …\n");
                $status = $this->finishStages($job);
                $this->stdout("Итог: $status.\n");

                return $status === \common\models\PacsDownloadJob::DONE ? ExitCode::OK : ExitCode::UNSPECIFIED_ERROR;
            }
            $receiver = null;
            foreach ($rcv as $r) {
                if (\common\models\PacsReceiver::claim((int) $r->id, (int) $job->id)) {
                    $receiver = $r;
                    break;
                }
            }
            if ($receiver === null) {
                throw new \RuntimeException('Приёмники заняты, повторите позже.');
            }
            $this->stdout("Задание {$job->id}, приёмник {$receiver->aet}:{$receiver->port} …\n");
            $status = (new \common\components\pacs\PacsDownloadService())->run($job, $receiver);
            $job->refresh();
            if (in_array($status, [\common\models\PacsDownloadJob::DOWNLOADED, \common\models\PacsDownloadJob::COMPRESSED], true)) {
                $this->stdout("Скачано, дальше сжатие и подготовка (при работе через воркеры это делают pacs-compress и pacs-prepare) …\n");
                $status = $this->finishStages($job);
                $job->refresh();
            }
            $this->stdout('Итог: ' . $status . '. Файлов ' . ($job->files_got ?? '—') . ' из ' . ($job->files_expected ?? '—') . ($job->bytes !== null ? ', байт ' . $job->bytes : '') . ".\n");
            if ($job->error) {
                $this->stdout("Причина: {$job->error}\n");
            }
            $this->stdout("--- журнал ---\n" . ($job->log ?? '') . "\n");

            return $status === \common\models\PacsDownloadJob::DONE ? ExitCode::OK : ExitCode::UNSPECIFIED_ERROR;
        } catch (\Throwable $e) {
            $this->stderr('Ошибка: ' . $e->getMessage() . "\n");

            return ExitCode::UNSPECIFIED_ERROR;
        }
    }

    /** Сжатие (если задание его ждёт), затем подготовка просмотра — подряд, без воркеров. Возвращает итоговый статус. */
    private function finishStages(\common\models\PacsDownloadJob $job): string
    {
        $status = (string) $job->status;
        if ($status === \common\models\PacsDownloadJob::DOWNLOADED) {
            $status = (new \common\components\pacs\PacsCompressService())->run($job);
        }
        if ($status === \common\models\PacsDownloadJob::COMPRESSED) {
            $status = (new \common\components\pacs\PacsPrepareService())->run($job);
        }

        return $status;
    }

    /** Самотест упаковки: создаёт архив из нескольких файлов, проверяет его (7z t) и удаляет. Быстро проверяет 7-Zip, шифрование и пароль. */
    public function actionArchiveTest(): int
    {
        $tmp = sys_get_temp_dir() . '/pacs-archive-test-' . getmypid();
        try {
            $bin = \common\components\pacs\SevenZip::binary((string) Yii::$app->settings->get('archive.7z_path')) ?? throw new \RuntimeException('Не найден 7-Zip (7zz, 7z или 7za): apt install 7zip (или p7zip-full).');
            @mkdir($tmp . '/DICOM', 0775, true);
            file_put_contents($tmp . '/DICOM/a.dcm', str_repeat('x', 100000));
            file_put_contents($tmp . '/DICOMDIR', 'dir');
            file_put_contents($tmp . '/Автозапуск ёЁ.txt', 'кириллица в имени файла');
            $enc = (string) Yii::$app->settings->get('archive.encryption') === 'zipcrypto' ? 'zipcrypto' : 'aes256';
            $pwd = \common\components\pacs\ArchivePassword::generate((int) Yii::$app->settings->get('archive.password_length'));
            $zip = $tmp . '.zip';
            $entries = array_values(array_diff(scandir($tmp), ['.', '..']));
            $add = \common\components\pacs\SevenZip::addCommand($bin, $zip, $entries, $pwd, $enc, (int) Yii::$app->settings->get('archive.compression_level'));
            $this->stdout('7-Zip: ' . $bin . "\n$ " . \common\components\pacs\SevenZip::printable($add) . "\n");
            $p = new \Symfony\Component\Process\Process($add, $tmp, null, null, 120);
            $p->run();
            $out = trim($p->getOutput() . "\n" . $p->getErrorOutput());
            if (!\common\components\pacs\SevenZip::isOk($out, $p->getExitCode())) {
                throw new \RuntimeException('Не удалось создать архив (код ' . $p->getExitCode() . '): ' . mb_strimwidth($out, 0, 600, '…'));
            }
            $t = new \Symfony\Component\Process\Process(\common\components\pacs\SevenZip::testCommand($bin, $zip, $pwd), null, null, null, 120);
            $t->run();
            $tout = trim($t->getOutput() . "\n" . $t->getErrorOutput());
            if (!\common\components\pacs\SevenZip::isOk($tout, $t->getExitCode())) {
                throw new \RuntimeException('Проверка архива не пройдена (код ' . $t->getExitCode() . '): ' . mb_strimwidth($tout, 0, 600, '…'));
            }
            $wrong = new \Symfony\Component\Process\Process(\common\components\pacs\SevenZip::testCommand($bin, $zip, '000000'), null, null, null, 120);
            $wrong->run();
            $this->stdout(sprintf("OK: архив создан и проверен (%s, %d байт), шифрование %s. С неверным паролем проверка %s.\n", basename($zip), filesize($zip), $enc, \common\components\pacs\SevenZip::isOk($wrong->getOutput(), $wrong->getExitCode()) ? 'ПРОШЛА (пароль не защищает — проверьте режим)' : 'не проходит (как и должно быть)'));
            $this->stdout('Пример имени: ' . \common\components\pacs\ArchiveNamer::name(['mods_in_study' => 'PT\\CT', 'study_datetime' => '2026-11-02 16:10:58', 'study_desc' => 'ОГК']) . ".zip\n");
        } catch (\Throwable $e) {
            $this->stderr('Ошибка: ' . $e->getMessage() . "\n");

            return ExitCode::UNSPECIFIED_ERROR;
        } finally {
            \common\components\pacs\PacsDownloadService::removeDir($tmp);
            @unlink($tmp . '.zip');
        }

        return ExitCode::OK;
    }

    /**
     * Замер архивации на реальных снимках: берёт первые --mb мегабайт из папки (по умолчанию — папка DICOM последнего скачанного задания),
     * пробует варианты 7-Zip (уровень сжатия, AES-256/ZipCrypto, число потоков) и Info-ZIP `zip` для сравнения, печатает время, скорость и размер.
     * Исходные файлы не меняются; временные архивы удаляются.
     */
    public function actionArchiveBench(?string $source = null): int
    {
        $tmp = sys_get_temp_dir() . '/pacs-archive-bench-' . getmypid();
        try {
            $bin = \common\components\pacs\SevenZip::binary((string) Yii::$app->settings->get('archive.7z_path')) ?? throw new \RuntimeException('Не найден 7-Zip (7zz, 7z или 7za): apt install 7zip (или p7zip-full).');
            if ($source === null) {
                $job = \common\models\PacsDownloadJob::find()->where(['status' => \common\models\PacsDownloadJob::DONE])->andWhere(['not', ['dir' => null]])->orderBy(['id' => SORT_DESC])->one();
                $source = $job !== null ? (is_dir($job->dir . '/DICOM') ? $job->dir . '/DICOM' : $job->dir) : null;
            }
            if ($source === null || !is_dir($source)) {
                throw new \RuntimeException('Укажите папку с DICOM-файлами: php yii pacs/archive-bench /путь/к/DICOM (или сначала скачайте исследование: pacs/retrieve).');
            }
            $limit = max(10, (int) $this->mb) * 1048576;
            @mkdir($tmp . '/data', 0775, true);
            $total = 0;
            $files = [];
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($source, \FilesystemIterator::SKIP_DOTS)) as $f) {
                if ($f->isFile()) {
                    $files[] = $f->getPathname();
                }
            }
            sort($files);
            foreach ($files as $f) {
                if ($total >= $limit) {
                    break;
                }
                copy($f, $tmp . '/data/' . basename($f));
                $total += filesize($f);
            }
            if ($total === 0) {
                throw new \RuntimeException("В $source нет файлов.");
            }
            $entries = array_values(array_diff(scandir($tmp . '/data'), ['.', '..']));
            $mb = $total / 1048576;
            $this->stdout(sprintf("Замер на %d файлах, %.0f МБ из %s; ядер: %s; 7-Zip: %s\n\n", count($entries), $mb, $source, trim((string) @shell_exec('nproc')) ?: '?', $bin));
            $this->stdout(sprintf("%-34s %8s %10s %10s %8s\n", 'вариант', 'время, с', 'МБ/с', 'размер, МБ', 'сжатие'));
            $pwd = '123456';
            $variants = [
                ['7z  без сжатия (-mx=0), AES-256', 0, 'aes256', 0], ['7z  быстро (-mx=1), AES-256', 1, 'aes256', 0],
                ['7z  (-mx=3), AES-256', 3, 'aes256', 0], ['7z  обычно (-mx=5), AES-256', 5, 'aes256', 0],
                ['7z  (-mx=1), ZipCrypto', 1, 'zipcrypto', 0], ['7z  (-mx=1), AES-256, 1 поток', 1, 'aes256', 1],
            ];
            $best = [];
            foreach ($variants as [$label, $level, $enc, $threads]) {
                $out = $tmp . '/v.zip';
                @unlink($out);
                $argv = \common\components\pacs\SevenZip::addCommand($bin, $out, $entries, $pwd, $enc, $level, $threads);
                $t = microtime(true);
                $p = new \Symfony\Component\Process\Process($argv, $tmp . '/data', null, null, 900);
                $p->run();
                $sec = microtime(true) - $t;
                if (!\common\components\pacs\SevenZip::isOk($p->getOutput(), $p->getExitCode())) {
                    $this->stdout(sprintf("%-34s ОШИБКА: %s\n", $label, mb_strimwidth(trim($p->getErrorOutput() . $p->getOutput()), 0, 120, '…')));
                    continue;
                }
                $size = filesize($out) / 1048576;
                $this->stdout(sprintf("%-34s %8.1f %10.0f %10.0f %7.0f%%\n", $label, $sec, $mb / max($sec, 0.001), $size, 100 * $size / $mb));
                $best[$label] = [$sec, $size];
                @unlink($out);
            }
            $zip = (new \Symfony\Component\Process\ExecutableFinder())->find('zip');
            if ($zip !== null) {
                $out = $tmp . '/z.zip';
                $t = microtime(true);
                $p = new \Symfony\Component\Process\Process(array_merge([$zip, '-r', '-1', '-q', '-P', $pwd, $out], $entries), $tmp . '/data', null, null, 900);
                $p->run();
                $sec = microtime(true) - $t;
                if ($p->isSuccessful() && is_file($out)) {
                    $size = filesize($out) / 1048576;
                    $this->stdout(sprintf("%-34s %8.1f %10.0f %10.0f %7.0f%%\n", 'zip (Info-ZIP) -1, ZipCrypto', $sec, $mb / max($sec, 0.001), $size, 100 * $size / $mb));
                }
                @unlink($out);
            } else {
                $this->stdout("zip (Info-ZIP) не установлен — для сравнения пропущен.\n");
            }
            $this->stdout("\nВыберите уровень по балансу «время упаковки / размер для пациента» и поставьте в Настройках системы → «Архивация исследований (ZIP)».\nЕсли «без сжатия» ненамного больше «быстро» по размеру — берите 0: упаковка упрётся только в диск.\n");
        } catch (\Throwable $e) {
            $this->stderr('Ошибка: ' . $e->getMessage() . "\n");

            return ExitCode::UNSPECIFIED_ERROR;
        } finally {
            \common\components\pacs\PacsDownloadService::removeDir($tmp);
        }

        return ExitCode::OK;
    }

    /** Упаковать скачанное задание сейчас (без воркера). Печатает имя архива и его пароль. */
    public function actionArchive(int $jobId): int
    {
        try {
            $job = \common\models\PacsDownloadJob::findOne($jobId) ?? throw new \RuntimeException("Нет задания $jobId.");
            if ($job->status !== \common\models\PacsDownloadJob::DONE) {
                throw new \RuntimeException('Задание не скачано (статус: ' . $job->status . ').');
            }
            $a = \common\models\StudyArchive::findOne(['job_id' => $jobId]) ?? \common\models\StudyArchive::createFor($job, (int) Yii::$app->settings->get('archive.password_length'));
            if ($a->status === \common\models\StudyArchive::READY) {
                $this->stdout("Уже готов: {$a->name}.zip, " . round(((int) $a->size) / 1048576) . " МБ, пароль {$a->plainPassword()}.\n");

                return ExitCode::OK;
            }
            $status = (new \common\components\pacs\ArchiveBuilderService())->run($a);
            $a->refresh();
            $this->stdout("Итог: $status." . ($a->name ? " {$a->path}, " . round(((int) $a->size) / 1048576) . " МБ, пароль {$a->plainPassword()}" : '') . "\n");
            if ($a->error) {
                $this->stdout("Причина: {$a->error}\n");
            }
            $this->stdout("--- журнал ---\n" . ($a->log ?? '') . "\n");

            return $status === \common\models\StudyArchive::READY ? ExitCode::OK : ExitCode::UNSPECIFIED_ERROR;
        } catch (\Throwable $e) {
            $this->stderr('Ошибка: ' . $e->getMessage() . "\n");

            return ExitCode::UNSPECIFIED_ERROR;
        }
    }

    /** Выгрузить готовый архив в хранилище «данные» сейчас (без воркера); хранилище проверяется командой storage/check. */
    public function actionUpload(int $jobId): int
    {
        try {
            $a = \common\models\StudyArchive::findOne(['job_id' => $jobId]) ?? throw new \RuntimeException("У задания $jobId нет архива: сначала pacs/archive $jobId.");
            if ($a->status !== \common\models\StudyArchive::READY) {
                throw new \RuntimeException('Архив ещё не готов (статус: ' . $a->status . ').');
            }
            if ($a->upload_status === \common\models\StudyArchive::UP_DONE) {
                $this->stdout("Уже выгружен: {$a->storage_key}" . ($a->expires_at ? ', хранится до ' . date('d.m.Y H:i', (int) $a->expires_at) : '') . ".\n");

                return ExitCode::OK;
            }
            $t = microtime(true);
            $status = (new \common\components\pacs\ArchiveUploadService())->run($a);
            $a->refresh();
            $this->stdout(sprintf("Итог: %s, %.1f с. %s\n", $status, microtime(true) - $t, $a->storage_key ? 'Ключ: ' . $a->storage_key . ($a->expires_at ? ', хранится до ' . date('d.m.Y H:i', (int) $a->expires_at) : ', срок хранения не ограничен/ещё не начался') . ($a->local_deleted ? '; локальный файл удалён' : '') : ''));
            if ($a->upload_error) {
                $this->stdout("Причина: {$a->upload_error}\n");
            }

            return $status === \common\models\StudyArchive::UP_DONE ? ExitCode::OK : ExitCode::UNSPECIFIED_ERROR;
        } catch (\Throwable $e) {
            $this->stderr('Ошибка: ' . $e->getMessage() . "\n");

            return ExitCode::UNSPECIFIED_ERROR;
        }
    }

    /** Последние архивы (пароли не показываются). */
    public function actionArchives(int $limit = 20): int
    {
        foreach (\common\models\StudyArchive::find()->orderBy(['id' => SORT_DESC])->limit(max(1, $limit))->all() as $a) {
            $this->stdout(sprintf("#%d задание %d %-8s %s | %s МБ%s\n", $a->id, $a->job_id, $a->status, $a->name ? $a->name . '.zip' : '—', $a->size !== null ? round(((int) $a->size) / 1048576) : '—', ' | выгрузка: ' . $a->upload_status . ($a->storage_key ? ' ' . $a->storage_key : '') . ($a->error ? ' | ' . mb_strimwidth($a->error, 0, 120, '…') : '') . ($a->upload_error ? ' | ' . mb_strimwidth($a->upload_error, 0, 120, '…') : '')));
        }

        return ExitCode::OK;
    }

    /** Последние задания скачивания. */
    public function actionJobs(int $limit = 20): int
    {
        foreach (\common\models\PacsDownloadJob::find()->orderBy(['id' => SORT_DESC])->limit(max(1, $limit))->all() as $j) {
            $this->stdout(sprintf("#%d %-10s попыток %d | %s | файлов %s из %s | приёмник %s%s\n", $j->id, $j->status, $j->attempts, $j->study_iuid, $j->files_got ?? '—', $j->files_expected ?? '—', $j->receiver_id ?? '—', $j->error ? ' | ' . mb_strimwidth($j->error, 0, 120, '…') : ''));
        }

        return ExitCode::OK;
    }

    /** Исследования пациента по Patient ID (как в клинике будет в кабинете). */
    public function actionStudies(string $patId): int
    {
        try {
            $db = $this->db();
            $srv = $this->schemaServer($db);
            $this->rows(PacsSchema::rows($srv, PacsSchema::studyQuery($srv)->where(['p.pat_id' => $patId]), $db));
        } catch (\Throwable $e) {
            $this->stderr('Ошибка: ' . $e->getMessage() . "\n");

            return ExitCode::UNSPECIFIED_ERROR;
        }

        return ExitCode::OK;
    }

    /** Сервер PACS для выбора версии базы: выбранный (--server) или первый включённый; при ручном --dsn версия определяется по таблицам. */
    private function schemaServer(Connection $db): \common\models\PacsServer
    {
        $srv = null;
        if ($this->dsn === null && $this->user === null) {
            $srv = $this->server ? \common\models\PacsServer::activeById((int) $this->server) : (\common\models\PacsServer::actives()[0] ?? null);
        }
        if ($srv === null) {
            $srv = new \common\models\PacsServer();
            $srv->db_schema = PacsSchema::detect($db);
        }

        return $srv;
    }
}
