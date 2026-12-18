<?php

declare(strict_types=1);

namespace common\components\notify;

use common\components\worker\WorkerOverview;
use common\components\worker\WorkerState;
use common\models\Branch;
use common\models\MisImportState;
use Medportal\Pacs\Models\PacsServer;
use Medportal\PortalLink\Models\PortalOutbox;
use common\models\StaffNotification;
use common\models\StudyArchive;
use Yii;

/**
 * Проверки для IT: что в системе сломалось, о чём нужно знать, не дожидаясь жалоб. Находка превращается в уведомление (StaffNotifier::notify):
 * то же самое не повторяется чаще, чем раз в notify.it_repeat_hours, пока причина не устранена.
 *
 * Лёгкие проверки (воркеры — по их записям в базе) идут на каждом проходе воркера staff-notifier; тяжёлые (обращения к PACS, хранилищам, LDAP, диску)
 * — раз в notify.check_interval_min минут. Сбой одной проверки не мешает остальным.
 */
final class StaffMonitor
{
    /** Воркеры, о которых не сообщаем: сам наблюдатель (он не может сообщить о собственной смерти). */
    private const IGNORE = ['staff-notifier'];

    /** Очередь порталу «застряла», если самая старая команда ждёт дольше (секунд). */
    private const PORTAL_STUCK = 900;

    private static int $lastHeavy = 0;

    /** Проверка → [вид «снова в порядке», виды сбоев, которые она замечает]. */
    private const RECOVERY = [
        'workers' => ['worker.ok', ['worker.failing', 'worker.silent', 'worker.stopped']],
        'pacs' => ['pacs.ok', ['pacs.down']],
        'storages' => ['storage.ok', ['storage.down']],
        'portal' => ['portal.ok', ['portal.queue']],
        'mis' => ['mis.ok', ['mis.error']],
        'ldap' => ['ldap.ok', ['ldap.down']],
        'disk' => ['disk.ok', ['disk.low']],
        'datadisk' => ['disk.mounted', ['disk.unmounted']],
        'retention' => ['retention.ok', ['retention.overdue']],
    ];

    /** Сбои, которые видны сейчас (вид|ссылка), в течение текущего прохода. */
    private static array $seen = [];

    /** Коды профилей хранилища, у которых последняя проверка нашла сбой (чтобы между проверками записью не считать их исправившимися). */
    private static array $storageBad = [];

    /** @return int сколько уведомлений создано */
    public static function run(): int
    {
        self::$seen = [];
        $n = 0;
        $n += self::guard('workers', static fn () => self::workers());
        $every = max(1, (int) Yii::$app->settings->get('notify.check_interval_min')) * 60;
        if (time() - self::$lastHeavy >= $every) {
            self::$lastHeavy = time();
            foreach (['pacs', 'storages', 'portal', 'mis', 'ldap', 'disk', 'datadisk', 'retention'] as $check) {
                $n += self::guard($check, static fn () => self::$check());
            }
        }

        return $n;
    }

    /** Выполнить проверку; если она отработала целиком — сообщить об устранённых сбоях. */
    private static function guard(string $check, callable $f): int
    {
        try {
            $n = (int) $f();
        } catch (\Throwable $e) {
            Yii::warning('Проверка IT-уведомлений: ' . $e->getMessage(), 'notify');

            return 0;
        }
        try {
            [$okKind, $kinds] = self::RECOVERY[$check];

            return $n + self::recovered($okKind, $kinds);
        } catch (\Throwable $e) {
            Yii::warning('Уведомления об устранении сбоев: ' . $e->getMessage(), 'notify');

            return $n;
        }
    }

    /**
     * Сбой был замечен (есть уведомление за последние 30 суток), а теперь не виден, и об этом ещё не сообщали — пишем «восстановлено».
     * Ссылка у воркера «остановлен» содержит время остановки (имя@время), при сравнении оно отбрасывается.
     *
     * @param string[] $kinds виды сбоев этой проверки
     */
    private static function recovered(string $okKind, array $kinds): int
    {
        $since = time() - 30 * 86400;
        $problems = [];
        foreach ($kinds as $kind) {
            $rows = StaffNotification::find()->select(['dedupe_key', 'MAX(created_at) AS t'])
                ->where(['like', 'dedupe_key', $kind . '|%', false])->andWhere(['>', 'created_at', $since])->groupBy('dedupe_key')->asArray()->all();
            foreach ($rows as $r) {
                $ref = substr((string) $r['dedupe_key'], strlen($kind) + 1);
                $key = preg_replace('~@\d+$~', '', $ref);
                foreach ($kinds as $k2) { // сбой мог смениться другим у того же объекта (молчит → с ошибкой): это не устранение
                    if (isset(self::$seen[$k2 . '|' . $ref]) || isset(self::$seen[$k2 . '|' . $key])) {
                        continue 2;
                    }
                }
                if ((int) $r['t'] >= (int) ($problems[$key]['t'] ?? 0)) { // берём самый свежий сбой: по его виду смотрим, куда сотрудник просил присылать
                    $problems[$key] = ['t' => (int) $r['t'], 'kind' => $kind, 'dedupe' => (string) $r['dedupe_key']];
                }
            }
        }
        $n = 0;
        foreach ($problems as $ref => $p) {
            $okKey = 'ok:' . $okKind . '|' . $ref;
            if (StaffNotification::find()->where(['dedupe_key' => $okKey])->andWhere(['>=', 'created_at', $p['t']])->exists()) {
                continue;
            }
            // воркер: «остановлен» по ссылке имя@время — если воркер всё ещё остановлен, он помечен как видимый по имени (см. workers())
            $last = StaffNotification::find()->where(['dedupe_key' => $p['dedupe']])->orderBy(['id' => SORT_DESC])->one();
            $params = $last !== null ? $last->paramsArray() : [];
            $params = ['name' => (string) ($params['name'] ?? $ref)];
            $n += StaffNotifier::notify($okKind, $params, ['dedupe' => $okKey, 'ttl' => 60, 'as_kind' => $p['kind']]); // «восстановлено» идёт туда же, куда шло само уведомление о сбое
        }

        return $n;
    }

    private static function it(string $kind, string $ref, array $params): int
    {
        self::$seen[$kind . '|' . $ref] = true;

        return StaffNotifier::notify($kind, $params, ['dedupe' => $kind . '|' . $ref]);
    }

    private static function workers(): int
    {
        $n = 0;
        $now = time();
        foreach (WorkerOverview::states() as $name => $row) {
            if (in_array($name, self::IGNORE, true) || !isset(WorkerOverview::catalog()[$name])) { // воркеры, которых нет в проекте (email-sender, sms-sender из ядра), не отслеживаем
                continue;
            }
            $h = WorkerState::health($row, $now);
            if ($h === WorkerState::STOPPED) {
                // остановлен по команде (systemctl stop): сообщаем один раз о свежей остановке; давно выключенные воркеры не тревожат
                $at = (int) ($row['stopped_at'] ?? 0);
                self::$seen['worker.stopped|' . $name] = true; // всё ещё остановлен (даже если об этом уже не сообщаем)
                if ($at > $now - max(1, (int) Yii::$app->settings->get('notify.it_repeat_hours')) * 3600) {
                    $n += self::it('worker.stopped', $name . '@' . $at, ['name' => $name, 'min' => (int) round(($now - $at) / 60)]);
                }
            } elseif ($h === WorkerState::SILENT) {
                $n += self::it('worker.silent', $name, ['name' => $name, 'min' => (int) round(($now - (int) $row['last_tick_at']) / 60)]);
            } elseif ($h === WorkerState::FAILING) {
                $n += self::it('worker.failing', $name, ['name' => $name, 'error' => mb_strimwidth((string) ($row['last_error'] ?? ''), 0, 300, '…')]);
            }
        }

        return $n;
    }

    private static function pacs(): int
    {
        $n = 0;
        foreach (PacsServer::actives() as $s) {
            try {
                $s->db()->createCommand('SELECT 1')->queryScalar();
            } catch (\Throwable $e) {
                $s->resetDb();
                $n += self::it('pacs.down', (string) $s->id, ['name' => (string) $s->name, 'error' => mb_strimwidth($e->getMessage(), 0, 300, '…')]);
            }
            $s->resetDb(); // проверка закончена — соединение с PACS не держим
        }

        return $n;
    }

    /** Когда в последний раз проверяли хранилище записью (код профиля → время): запись тестового объекта не чаще раза в 15 минут. */
    private static array $storageAt = [];

    private static function storages(): int
    {
        $n = 0;
        foreach (\common\components\storage\StorageRegistry::inUse() as $code => ['profile' => $p]) {
            $code = (string) $code;
            if (time() - (self::$storageAt[$code] ?? 0) < 900) {
                if (isset(self::$storageBad[$code])) {
                    self::$seen['storage.down|' . $code] = true; // сбой ещё не проверялся заново
                }
                continue;
            }
            self::$storageAt[$code] = time();
            // та же проверка, что кнопка «Проверить» на странице хранилища: S3 на отсутствующий бакет отвечает «нет объекта», а не ошибкой, поэтому одного чтения мало
            try {
                $r = \common\components\storage\StorageTester::run(\common\components\storage\StorageRegistry::forCode($code));
                $err = $r['ok'] ? '' : implode('; ', array_slice($r['lines'], -1));
            } catch (\Throwable $e) {
                $err = $e->getMessage();
            }
            unset(self::$storageBad[$code]);
            if ($err !== '') {
                self::$storageBad[$code] = true;
                $n += self::it('storage.down', $code, ['name' => (string) $p->name, 'error' => mb_strimwidth($err, 0, 300, '…')]);
            }
        }

        return $n;
    }

    private static function portal(): int
    {
        if (\Medportal\PortalLink\Models\PortalServer::current() === null) {
            return 0;
        }
        $now = time();
        $oldest = PortalOutbox::find()->where(['status' => PortalOutbox::QUEUED])->min('created_at');
        $dead = (int) PortalOutbox::find()->where(['status' => PortalOutbox::DEAD])->andWhere(['>', 'created_at', $now - 86400])->count();
        $stuck = $oldest !== null && $now - (int) $oldest > self::PORTAL_STUCK;
        if (!$stuck && $dead === 0) {
            return 0;
        }
        $last = PortalOutbox::find()->where(['not', ['error' => null]])->orderBy(['id' => SORT_DESC])->one();

        return self::it('portal.queue', 'outbox', [
            'n' => (int) PortalOutbox::find()->where(['status' => PortalOutbox::QUEUED])->count(),
            'min' => $oldest === null ? 0 : (int) round(($now - (int) $oldest) / 60), 'dead' => $dead,
            'error' => $last === null ? '' : mb_strimwidth((string) $last->error, 0, 200, '…'),
        ]);
    }

    private static function mis(): int
    {
        $n = 0;
        foreach (Branch::allActive() as $b) {
            if (!(int) $b->import_enabled) {
                continue;
            }
            $st = MisImportState::findOne($b->id);
            if ($st !== null && $st->last_status === 'error') {
                $n += self::it('mis.error', (string) $b->id, ['name' => (string) $b->name, 'error' => mb_strimwidth((string) $st->last_error, 0, 300, '…')]);
            }
        }

        return $n;
    }

    private static function ldap(): int
    {
        if (!Yii::$app->has('ldap')) {
            return 0;
        }
        try {
            $conn = \Medportal\Ldap\Directory::connect(Yii::$app->get('ldap'));
            @ldap_close($conn);

            return 0;
        } catch (\Throwable $e) {
            return self::it('ldap.down', 'ldap', ['error' => mb_strimwidth($e->getMessage(), 0, 300, '…')]);
        }
    }

    private static function disk(): int
    {
        $min = (float) Yii::$app->settings->get('notify.disk_min_free_gb');
        if ($min <= 0) {
            return 0;
        }
        $n = 0;
        foreach (array_unique([PacsServer::spoolDir(), PacsServer::archiveDir(), rtrim((string) Yii::getAlias('@core-runtime'), '/')]) as $dir) {
            $free = is_dir($dir) ? @disk_free_space($dir) : false;
            if ($free !== false && $free / 1073741824 < $min) {
                $n += self::it('disk.low', $dir, ['name' => $dir, 'free' => number_format($free / 1073741824, 1, '.', ''), 'min' => rtrim(rtrim(number_format($min, 1, '.', ''), '0'), '.')]);
            }
        }

        return $n;
    }

    /** Диск данных обязателен (setup-data-disk.sh), но не подключён. */
    private static function datadisk(): int
    {
        if (\common\components\storage\DataRoot::required() && !\common\components\storage\DataRoot::ready()) {
            return self::it('disk.unmounted', 'data', ['name' => \common\components\storage\DataRoot::path()]);
        }

        return 0;
    }

    private static function retention(): int
    {
        $over = (int) StudyArchive::find()->where(['retention_state' => null])->andWhere(['not', ['expires_at' => null]])->andWhere(['<', 'expires_at', time() - 86400])->count();

        return $over > 0 ? self::it('retention.overdue', 'archives', ['n' => $over]) : 0;
    }

    /** Убрать старые прочитанные уведомления (notify.keep_days) и очень старые любые. */
    public static function cleanup(): int
    {
        $days = max(7, (int) Yii::$app->settings->get('notify.keep_days'));

        return (int) StaffNotification::deleteAll(['or', ['and', ['not', ['read_at' => null]], ['<', 'created_at', time() - $days * 86400]], ['<', 'created_at', time() - 3 * $days * 86400]]);
    }
}
