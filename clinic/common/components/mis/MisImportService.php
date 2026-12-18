<?php

declare(strict_types=1);

namespace common\components\mis;

use common\models\Branch;
use common\models\MisImportState;
use Yii;
use yii\db\Connection;
use Medportal\Mis\MisSourceInterface;
use Medportal\Mis\MisTypes;
use Medportal\Mis\CharsetFix;
use Medportal\Mis\Aria;
use Medportal\Mis\Page;

/**
 * Один запуск импорта карточек из МИС подразделения: читает страницами с водяного знака, прогоняет через PatientImporter,
 * после каждой страницы сохраняет прогресс. Вызывается воркером (mis-import) и командой `php yii mis/import`.
 *
 * Настройки (backend → «Настройки системы», раздел МИС): mis.import_overlap_sec, mis.import_batch, mis.import_time_budget_sec.
 * Подключение к МИС, тип, кодировка и приставка ИД — у самого подразделения (backend → Система → Подразделения, docs/MIS-IMPORT.md).
 */
final class MisImportService
{
    /** @var Connection[] открытые подключения: живут до конца процесса и не закрываются раньше времени (см. fastExit) */
    private static $connections = [];
    /** @var bool в этом процессе использовалось подключение через ODBC */
    private static $odbcUsed = false;

    /**
     * Завершить консольный процесс без обычного останова PHP. ODBC-драйвер FreeTDS на части серверов падает (Segmentation fault)
     * при закрытии соединения, а PHP закрывает его при останове — уже после того, как вся работа сделана и результат выведен.
     * Поэтому после ODBC процесс заменяется на `sh -c 'exit КОД'` (pcntl_exec): код возврата сохраняется, останова PHP и падения
     * нет. Если ODBC не использовался или pcntl недоступен, ничего не делает (обычное завершение).
     */
    public static function fastExit(int $code): void
    {
        if (!self::$odbcUsed || !function_exists('pcntl_exec')) {
            return;
        }
        Yii::getLogger()->flush(true);
        @fflush(STDOUT);
        @fflush(STDERR);
        pcntl_exec('/bin/sh', ['-c', 'exit ' . max(0, min(255, $code))]);
    }

    /**
     * @param bool $full читать с самого начала (первичная загрузка или повторная полная сверка)
     * @param int|null $budgetSec предел времени запуска, секунд (null — из настроек; 0 — без предела, для ручной загрузки)
     * @param int|null $batchOverride размер страницы на этот запуск (null — из настроек)
     * @return array итог запуска: processed, created, updated, merged, skipped, errors[], pages, status
     */
    public function run(int $branchId, bool $full = false, ?int $maxRecords = null, ?int $budgetSec = null, ?int $batchOverride = null): array
    {
        $branch = Branch::findOne($branchId);
        if ($branch === null || !(int) $branch->active) {
            throw new \RuntimeException("Подразделение $branchId не найдено или выключено.");
        }
        $settings = Yii::$app->settings;
        $overlap = max(0, (int) $settings->get('mis.import_overlap_sec'));
        $batch = max(1, $batchOverride ?? (int) $settings->get('mis.import_batch'));
        $budget = $budgetSec === null ? max(10, (int) $settings->get('mis.import_time_budget_sec')) : ($budgetSec === 0 ? PHP_INT_MAX : max(10, $budgetSec));
        $pauseMs = max(0, (int) $settings->get('mis.import_pause_ms'));

        $state = MisImportState::forBranch($branchId);
        $state->last_run_at = time();
        try {
            $source = $this->createSource($branch); // нет настроек или пароль не расшифровать — это ошибка запуска, а не исключение наружу
        } catch (\Throwable $e) {
            $state->last_status = 'error';
            $state->last_error = self::sanitizeText($e->getMessage());
            self::saveState($state);

            return ['processed' => 0, 'created' => 0, 'updated' => 0, 'merged' => 0, 'issues' => 0, 'skipped' => 0, 'errors' => [$e->getMessage()], 'pages' => 0, 'status' => 'error'];
        }

        $cursor = self::startCursor($full ? null : $state->cursor_dlc, $state->cursor_id, (bool) $state->in_progress, $overlap);
        $reachedEnd = false;

        Branch::resetMainIdsCache(); // воркер живёт долго: подразделения могли измениться
        $importer = self::importerFor((int) $branch->id, new DbPatientRepository());

        $total = ['processed' => 0, 'created' => 0, 'updated' => 0, 'merged' => 0, 'issues' => 0, 'skipped' => 0, 'errors' => [], 'pages' => 0, 'status' => 'ok', 'seconds' => 0.0];
        $started = time();
        $t0 = microtime(true);
        $lastCursor = null;
        try {
            while (true) {
                $pageLimit = self::pageLimit($batch, $maxRecords, $total['processed']);
                $page = $source->fetch($cursor, $pageLimit);
                if ($page->rawCount === 0) {
                    $reachedEnd = true;
                    break;
                }
                $res = $importer->import($page->records);
                foreach (['processed', 'created', 'updated', 'merged', 'issues', 'skipped'] as $k) {
                    $total[$k] += $res[$k];
                }
                $total['errors'] = array_merge($total['errors'], $page->errors, $res['errors']);
                $total['pages']++;

                if ($page->cursor === null) {
                    throw new \RuntimeException('Все строки страницы не удалось разобрать: ' . ($page->errors[0] ?? 'причина неизвестна'));
                }
                // зависание: курсор не сдвинулся (больше $batch записей с одной датой) — не крутимся вечно
                if ($cursor !== null && $page->cursor === $cursor) {
                    throw new \RuntimeException('Курсор не продвигается: страница вернула ту же последнюю запись. Возможные причины: слишком много записей с одинаковой датой изменения (увеличьте mis.import_batch) или несовпадение точности даты PatientDLC (проверьте тип столбца).');
                }
                $cursor = $page->cursor;
                $lastCursor = $cursor;
                // водяной знак двигаем только вперёд и только по успешно прочитанной странице
                $state->cursor_dlc = $cursor['dlc'];
                $state->cursor_id = $cursor['id'];
                $state->last_processed = $total['processed'];
                $state->total_processed += $res['processed'];
                $state->in_progress = 1; // позиция сохранена посреди данных: продолжение — точно с неё
                self::saveState($state);

                if ($page->rawCount < $pageLimit) {
                    $reachedEnd = true;
                    break; // последняя страница: данные кончились
                }
                if ($maxRecords !== null && $total['processed'] >= $maxRecords) {
                    $total['status'] = 'partial';
                    break;
                }
                if ($pauseMs > 0) {
                    usleep($pauseMs * 1000); // щадим базу МИС: не читаем страницу за страницей без передышки
                }
                if (time() - $started >= $budget) {
                    $total['status'] = 'partial'; // продолжим со следующего запуска
                    break;
                }
            }
            if ($total['errors'] !== [] || $total['issues'] > 0) {
                $total['status'] = $total['status'] === 'ok' ? 'partial' : $total['status'];
            }
            $state->in_progress = $reachedEnd ? 0 : (int) $state->in_progress; // дочитали до конца — в следующий раз запас назад; иначе продолжаем с позиции
            $state->last_status = $total['status'];
            $state->last_error = $total['errors'] === [] ? null : self::sanitizeText(implode("\n", array_slice($total['errors'], 0, 20)));
            $state->last_ok_at = time();
        } catch (\Throwable $e) {
            $total['status'] = 'error';
            $total['errors'][] = self::sanitizeText($e->getMessage());
            $state->last_status = 'error';
            $state->last_error = self::sanitizeText($e->getMessage());
        }
        $state->last_processed = $total['processed'];
        if ($total['status'] !== 'error') {
            self::refreshMisTotal($state, $source, max(1, (int) $settings->get('mis.count_refresh_min')));
        }
        self::saveState($state);
        $total['seconds'] = round(microtime(true) - $t0, 1);
        Yii::info(sprintf('МИС %d: %s, обработано %d (новых %d, обновлено %d, слито %d, без изменений %d, ошибок %d)',
            $branchId, $total['status'], $total['processed'], $total['created'], $total['updated'], $total['merged'], $total['skipped'], count($total['errors'])), 'mis');

        return $total;
    }

    /** Источник карточек подразделения: тип МИС, подключение, пароль и кодировка берутся из его записи в БД. */
    /**
     * Обновляет число карточек в МИС не чаще раза в $intervalMin минут (лёгкий COUNT); сбой подсчёта не влияет на импорт.
     */
    private static function refreshMisTotal(MisImportState $state, MisSourceInterface $source, int $intervalMin): void
    {
        if ($state->mis_total !== null && $state->mis_total_at !== null && time() - (int) $state->mis_total_at < $intervalMin * 60) {
            return;
        }
        try {
            $state->mis_total = $source->countCards();
            $state->mis_total_at = time();
        } catch (\Throwable $e) {
            Yii::warning('МИС ' . $source->branchId() . ': не удалось посчитать карточки: ' . self::sanitizeText($e->getMessage()), 'mis');
        }
    }

    public function createSource(Branch $branch): MisSourceInterface
    {
        if (!$branch->hasMisSource()) {
            throw new \RuntimeException("У подразделения «{$branch->name}» не настроен источник МИС (тип и строка подключения): backend → Система → Подразделения.");
        }
        $this->assertDriver((string) $branch->mis_dsn);
        // одно подключение на подразделение и настройки, на весь процесс: закрытие ODBC-соединения может уронить драйвер (fastExit)
        $key = (int) $branch->id . '|' . md5((string) $branch->mis_dsn . '|' . (string) $branch->mis_username . '|' . (string) $branch->mis_password);
        if (!isset(self::$connections[$key])) {
            self::$connections[$key] = new Connection([
                'dsn' => $branch->mis_dsn,
                'username' => (string) $branch->mis_username,
                'password' => (string) $branch->misPassword(),
                'enableSchemaCache' => false,
            ]);
        }
        $db = self::$connections[$key];
        if (stripos((string) $branch->mis_dsn, 'odbc:') === 0) {
            self::$odbcUsed = true;
        }
        // Напрямую через PDO: Yii не знает схему для odbc: (ARIA), а нам нужен только выполнить запрос и прочитать строки
        $dsn = (string) $branch->mis_dsn;
        $who = 'пользователь «' . (string) $branch->mis_username . '», пароль ' . ($branch->mis_password ? 'задан' : 'НЕ ЗАДАН');
        $isOdbc = stripos($dsn, 'odbc:') === 0;
        $query = static function (string $sql, array $params) use ($db, $dsn, $who, $isOdbc): array {
            // Соединение с МИС могло «умереть» между страницами (простой во время записи в нашу базу, сброс сессии файрволом,
            // перезапуск службы): FreeTDS отвечает 20047 «DBPROCESS is dead». Страница читается заново на новом соединении (до 3 раз).
            $delays = [2, 5, 10];
            for ($attempt = 0;; $attempt++) {
                try {
                    $statement = $db->getMasterPdo()->prepare($sql);
                    $statement->execute($params);

                    return $statement->fetchAll(\PDO::FETCH_ASSOC);
                } catch (\Throwable $e) {
                    if (!$isOdbc && $attempt < count($delays) && self::isDeadConnection($e)) {
                        try {
                            $db->close();
                        } catch (\Throwable $ignore) {
                        }
                        sleep($delays[$attempt]);
                        continue;
                    }
                    throw self::explain($e, $dsn, $who);
                }
            }
        };
        $types = MisTypes::all();
        $charset = $branch->mis_charset !== '' ? $branch->mis_charset : ($types[$branch->mis_type]['charset'] ?? CharsetFix::NONE);
        self::$queries[(int) $branch->id] = $query;

        $source = MisTypes::create($branch->mis_type, $query, (int) $branch->id, $charset);
        if ($branch->archive_of !== null && $source instanceof Aria\Source) {
            $source->byId = true; // старая МИС не меняется: страницы по ключу карточки, без сортировки всей таблицы по дате
        }

        return $source;
    }

    /**
     * Импортёр подразделения: архивная (старая) МИС — MisArchiveImport (карточка к пациенту с тем же MOID, пациенты не создаются;
     * spec/MIS-ARCHIVE.md), остальные — PatientImporter. Тот же выбор — повтор и решения по проблемным карточкам.
     *
     * @return PatientImporter|MisArchiveImport
     */
    public static function importerFor(int $branchId, DbPatientRepository $repo, bool $skipUnchanged = true): object
    {
        $branch = Branch::findOne($branchId);

        return $branch !== null && $branch->archive_of !== null
            ? new MisArchiveImport($repo, (int) $branch->id, (int) $branch->archive_of)
            : new PatientImporter($repo, Branch::mainIds(), $skipUnchanged);
    }

    /** @var array<int, callable> запрос к МИС подразделения (для разведки и чтения документов) */
    private static array $queries = [];

    /**
     * Выполнить запрос к МИС подразделения (только чтение: разведка документов, чтение документа).
     *
     * @return callable function (string $sql, array $params): array
     */
    public function queryFor(Branch $branch): callable
    {
        if (!isset(self::$queries[(int) $branch->id])) {
            $this->createSource($branch);
        }

        return self::$queries[(int) $branch->id];
    }

    /**
     * Откуда начинать запуск. Прошлый проход дошёл до конца данных — отступаем назад на запас (поздно зафиксированные записи),
     * ключ сбрасывается; прошлый проход остановился посреди данных — продолжаем точно с сохранённой позиции, без отступа
     * (иначе большой блок записей с одной датой перечитывался бы с начала на каждом запуске).
     *
     * @return array{dlc:string,id:string}|null null — с самого начала
     */
    public static function startCursor(?string $cursorDlc, ?string $cursorId, bool $inProgress, int $overlapSec): ?array
    {
        if ($cursorDlc === null || $cursorDlc === '') {
            return null;
        }
        if ($inProgress) {
            return ['dlc' => $cursorDlc, 'id' => $cursorId === null || $cursorId === '' ? '0' : $cursorId];
        }
        $t = strtotime(substr($cursorDlc, 0, 19));
        if ($t === false) {
            return null;
        }

        return ['dlc' => date('Y-m-d H:i:s', $t - max(0, $overlapSec)) . '.000', 'id' => '0']; // «0» меньше любого ключа МИС
    }

    /** Текст для хранения в БД: допустимый UTF-8 и разумная длина (сообщения драйверов бывают оборваны посреди буквы). */
    public static function sanitizeText(string $text, int $max = 4000): string
    {
        $text = CharsetFix::scrub($text);

        return mb_strlen($text) > $max ? mb_substr($text, 0, $max - 1) . '…' : $text;
    }

    /** Сохранение состояния не должно прерывать проход: при сбое повторяем с текстом только из безопасных символов. */
    private static function saveState(MisImportState $state): void
    {
        try {
            $state->save(false);
        } catch (\Throwable $e) {
            $state->last_error = 'Не удалось сохранить текст ошибки (' . preg_replace('/[^\x20-\x7E]/', '?', substr($e->getMessage(), 0, 200)) . ')';
            try {
                $state->save(false);
            } catch (\Throwable $e2) {
                Yii::error('mis_import_state не сохранён: ' . $e2->getMessage(), 'mis');
            }
        }
    }

    /** Сколько читать на очередной странице: страница настроек, но не больше оставшегося лимита записей запуска. */
    public static function pageLimit(int $batch, ?int $maxRecords, int $done): int
    {
        $batch = max(1, $batch);
        if ($maxRecords === null) {
            return $batch;
        }

        return max(1, min($batch, $maxRecords - $done));
    }

    /** В PHP должен быть драйвер PDO из DSN (pdo_dblib, pdo_odbc …): иначе сообщение «could not find driver» ничего не объясняет. */
    private function assertDriver(string $dsn): void
    {
        $driver = strtolower((string) strstr($dsn, ':', true));
        if ($driver !== '' && !in_array($driver, \PDO::getAvailableDrivers(), true)) {
            $hints = [
                'dblib' => 'php-sybase (расширение pdo_dblib, FreeTDS)',
                'odbc' => 'php-odbc unixodbc tdsodbc (расширение pdo_odbc, ODBC-драйвер FreeTDS)',
            ];
            throw new \RuntimeException("В PHP не установлено расширение pdo_{$driver}, нужное для строки подключения «{$driver}:…». Debian/Ubuntu: apt install " . ($hints[$driver] ?? "php-{$driver}") . '; затем перезапустите Apache и воркеры (systemctl restart apache2).');
        }
    }

    /** Обрыв уже установленного соединения (а не неверные настройки): стоит переподключиться и повторить. */
    private static function isDeadConnection(\Throwable $e): bool
    {
        return (bool) preg_match('/DBPROCESS is dead|\b2004[67]\b|\b2000[469]\b|server has gone away|Write to the server failed|Read from the server failed|connection (was )?(reset|closed|timed out)/i', $e->getMessage());
    }

    /** Типичные сбои подключения — понятным текстом; остальное без изменений. */
    private static function explain(\Throwable $e, string $dsn, string $who = ''): \Throwable
    {
        $message = $e->getMessage();
        if (stripos($message, 'Data source name not found') !== false) {
            return new \RuntimeException("Источник ODBC из строки «{$dsn}» не найден или не настроен драйвер: проверьте /etc/odbc.ini и /etc/odbcinst.ini (docs/MIS-IMPORT.md). Исходное сообщение: {$message}", 0, $e);
        }
        if (stripos($message, 'could not find driver') !== false) {
            return new \RuntimeException('В PHP нет драйвера PDO для этой строки подключения: установите расширение (php-sybase для dblib, php-odbc для odbc) и перезапустите Apache и воркеры.', 0, $e);
        }

        if (stripos($message, 'Adaptive Server connection failed') !== false || stripos($message, 'Adaptive Server is unavailable') !== false || stripos($message, 'Unable to connect') !== false) {
            return new \RuntimeException("Не удалось подключиться к серверу МИС по строке «{$dsn}»" . ($who !== '' ? " ($who)" : '') . ". Драйвер dblib скрывает причину (неверный логин или пароль, версия TDS, порт, доступ). Проверьте: логин и пароль подразделения заданы и верны; порт в DSN (host=АДРЕС:ПОРТ; Sybase ASE обычно 5000, MS SQL 1433); версию TDS (для Sybase ASE лучше задать в /etc/freetds/freetds.conf: [ИМЯ] host, port, tds version = 5.0, и указать в DSN host=ИМЯ). Сравните с рабочим tsql (tsql -S ИМЯ -U ПОЛЬЗОВАТЕЛЬ -D БАЗА). Точную причину покажет журнал FreeTDS: TDSDUMP=/tmp/tds.log php yii mis/probe ID, затем grep -iE 'login|error|msg' /tmp/tds.log. Исходное сообщение: {$message}", 0, $e);
        }

        return $e;
    }

    /** Пробное чтение первых карточек подразделения без записи в базу (кнопка «Проверить» и mis/probe). */
    public function probe(Branch $branch, int $count = 3): Page
    {
        return $this->createSource($branch)->fetch(null, max(1, $count));
    }
}
