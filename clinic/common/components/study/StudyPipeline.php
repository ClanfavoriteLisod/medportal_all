<?php

declare(strict_types=1);

namespace common\components\study;

use Yii;

/**
 * Ход подготовки исследования для пациента — для мед.администратора: четыре шага «скачивание из PACS → упаковка → выгрузка в хранилище → передача на портал»
 * и итог. Шаг: [название, состояние, пояснение]. Состояния: done (готово), active (идёт), wait (ждёт очереди/предыдущего шага), error (ошибка), skip (ещё не нужно).
 * Чистая функция от данных задания, архива и последней команды порталу: ничего не читает из базы.
 */
final class StudyPipeline
{
    public const DONE = 'done';
    public const ACTIVE = 'active';
    public const WAIT = 'wait';
    public const ERROR = 'error';
    public const SKIP = 'skip';
    /** Итог «архив есть, но исследование не опубликовано для пациента» (не ошибка и не ожидание). */
    public const IDLE = 'idle';

    /**
     * @param array<string,mixed>|null $job     задание на скачивание: status, files_got, files_expected, bytes, attempts, error
     * @param array<string,mixed>|null $archive архив: status, upload_status, attempts, upload_attempts, error, upload_error, size
     * @param string|null $delivery             состояние последней команды study.upsert на портал: queued | sent | dead | null
     * @param bool $published                   исследование подтверждено для пациента (решение «підтверджено»); иначе передача на портал не ожидается
     * @param bool|null $stored                 архив есть в хранилище (проверка существования объекта): false — объекта нет, null — не проверялось
     * @param string|null $storageError         хранилище не ответило на проверку (причина; пустая строка — причину не показывать): наличие файла неизвестно — это не «файл пропал»
     * @return array{steps:array<int,array{0:string,1:string,2:string}>,overall:string,overallState:string,percent:int,current:string,step:?array{name:string,percent:?int}}
     */
    public static function steps(?array $job, ?array $archive, ?string $delivery, bool $published = true, ?bool $stored = null, ?string $storageError = null): array
    {
        $steps = [self::download($job, $archive), self::process($job, $archive), self::pack($job, $archive), self::upload($archive), self::portal($archive, $delivery, $published)];
        $gone = $archive !== null && ($archive['retention_state'] ?? null) === 'deleted'; // файл убран из хранилища (по сроку или вместе с кабинетом пациента)
        $lost = !$gone && $stored === false && $archive !== null && ($archive['status'] ?? '') === 'ready' && ($archive['upload_status'] ?? '') === 'uploaded';
        if ($lost) { // архив был выгружен, но объект из хранилища пропал (удалён вручную или хранилище потеряло): пациент скачать не сможет
            $steps[3] = [Yii::t('medadmin', 'Выгрузка'), self::ERROR, Yii::t('medadmin', 'файл пропал из хранилища')];
            $steps[4] = [Yii::t('medadmin', 'Портал'), self::SKIP, ''];
        }
        if ($gone) {
            $steps[3] = [Yii::t('medadmin', 'Выгрузка'), self::SKIP, Yii::t('medadmin', 'удалён из хранилища')];
            $steps[4] = [Yii::t('medadmin', 'Портал'), self::SKIP, ''];
        }
        $unreachable = !$gone && !$lost && $storageError !== null && $archive !== null && ($archive['status'] ?? '') === 'ready' && ($archive['upload_status'] ?? '') === 'uploaded';
        if ($unreachable) { // хранилище не отвечает: файл может быть на месте, пересоздавать архив рано
            $steps[3] = [Yii::t('medadmin', 'Выгрузка'), self::ERROR, Yii::t('medadmin', 'хранилище недоступно')];
        }
        // подготовка архива начинается после подтверждения: пока исследование не опубликовано и архива нет, «упаковка» ничего не ждёт
        $awaitDecision = !$published && $archive === null && $steps[2][1] === self::WAIT;
        if ($awaitDecision) {
            $steps[2] = [Yii::t('medadmin', 'Упаковка'), self::SKIP, Yii::t('medadmin', 'после подтверждения')];
        }
        $states = array_column($steps, 1);
        if ($gone) {
            $overall = $published ? Yii::t('medadmin', 'архив удалён из хранилища — пациент не может его скачать; нажмите «Создать заново»') : Yii::t('medadmin', 'архив удалён из хранилища; чтобы пациент снова получил исследование, подтвердите его и создайте архив заново');
            $os = self::SKIP;
        } elseif ($lost) {
            $overall = Yii::t('medadmin', 'архив пропал из хранилища — пациент не может его скачать; нажмите «Создать заново»');
            $os = self::ERROR;
        } elseif ($unreachable) {
            $overall = $storageError === ''
                ? Yii::t('medadmin', 'хранилище недоступно, наличие архива не проверено; обратитесь в IT')
                : Yii::t('medadmin', 'хранилище недоступно, наличие архива не проверено ({error}); проверьте подключение к хранилищу — файл может быть на месте', ['error' => $storageError]);
            $os = self::ERROR;
        } elseif (in_array(self::ERROR, $states, true)) {
            $overall = Yii::t('medadmin', 'ошибка — см. причину ниже');
            $os = self::ERROR;
        } elseif ($awaitDecision && !in_array(self::ACTIVE, $states, true) && !in_array(self::WAIT, $states, true)) {
            $overall = Yii::t('medadmin', 'ожидает подтверждения исследования');
            $os = self::SKIP;
        } elseif (!$published && $archive !== null && !in_array(self::ACTIVE, $states, true)) {
            $overall = Yii::t('medadmin', 'архив сохранён, но исследование не опубликовано для пациента');
            $os = self::IDLE;
        } elseif (count(array_filter($states, static fn ($x) => $x !== self::DONE)) === 0) {
            $overall = Yii::t('medadmin', 'готово: пациент может скачать архив');
            $os = self::DONE;
        } elseif (in_array(self::ACTIVE, $states, true)) {
            // что именно идёт сейчас, а не просто «виконується»
            $i = array_search(self::ACTIVE, $states, true);
            $overall = Yii::t('medadmin', 'выполняется: {step}{note}', ['step' => mb_strtolower($steps[$i][0]), 'note' => $steps[$i][2] !== '' ? ' — ' . $steps[$i][2] : '']);
            $os = self::ACTIVE;
        } elseif (($job === null || ($job['status'] ?? '') === 'cancelled') && $archive === null) {
            $overall = Yii::t('medadmin', 'архива нет: подготовка не запущена');
            $os = self::SKIP;
        } else {
            // какой шаг ждёт и чего: очередь воркера или завершение предыдущего шага
            $i = array_search(self::WAIT, $states, true);
            $overall = $i === false ? Yii::t('medadmin', 'ожидает обработки') : Yii::t('medadmin', 'ожидает: {step}{note}', ['step' => mb_strtolower($steps[$i][0]), 'note' => $steps[$i][2] !== '' ? ' (' . $steps[$i][2] . ')' : '']);
            $os = self::WAIT;
        }

        return ['steps' => $steps, 'overall' => $overall, 'overallState' => $os, 'percent' => self::percent($steps, $job, $archive, $os), 'current' => self::current($steps), 'step' => self::activeStep($steps, $job, $archive)];
    }

    /** Вес шагов в общей полосе прогресса, %: скачивание, обработка, пакование, выгрузка, портал (в сумме 100). */
    private const WEIGHTS = [30, 20, 20, 25, 5];

    /** Общий прогресс подготовки, 0–100: завершённые шаги целиком, идущий — по его собственному проценту. */
    private static function percent(array $steps, ?array $job, ?array $archive, string $overallState): int
    {
        if ($overallState === self::DONE || $overallState === self::IDLE) {
            return 100; // IDLE: всё, что нужно, сделано (архив готов); публикации для пациента нет и не ожидается — это не «незавершённое»
        }
        $frac = static fn ($d, $t): float => $t ? min(1.0, max(0.0, (int) $d / (int) $t)) : 0.0;
        $sum = 0.0;
        foreach ($steps as $i => [, $state]) {
            if ($state === self::DONE) {
                $f = 1.0;
            } elseif ($state !== self::ACTIVE) {
                $f = 0.0;
            } else {
                switch ($i) {
                    case 0:
                        $f = $frac($job['files_got'] ?? 0, $job['files_expected'] ?? 0);
                        break;
                    case 1:
                        $f = ($job['status'] ?? '') === 'compressing'
                            ? 0.5 * $frac($job['compress_done'] ?? 0, $job['compress_total'] ?? 0)
                            : 0.5 + 0.5 * $frac($job['prepare_done'] ?? 0, $job['prepare_total'] ?? 0);
                        break;
                    case 2:
                        $f = min(1.0, max(0.0, (int) ($archive['progress'] ?? 0) / 100));
                        break;
                    case 3:
                        $f = min(1.0, max(0.0, (int) ($archive['upload_progress'] ?? 0) / 100));
                        break;
                    default:
                        $f = 0.5;
                }
            }
            if ($state === self::WAIT && $i === 1 && in_array($job['status'] ?? '', ['compressed'], true)) {
                $f = 0.5; // сжатие уже сделано, ждёт подготовка просмотра
            }
            $sum += self::WEIGHTS[$i] * $f;
        }

        return (int) min(99, floor($sum));
    }

    /**
     * Ход шага, который выполняется сейчас (его воркер): название и собственный процент (0–100); процент null — шаг идёт, но доли нет («триває»).
     * Для шага «Обробка» — доля текущего этапа: сжатия или подготовки просмотра. null — активного шага нет.
     *
     * @return array{name:string,percent:?int,count:?string}|null
     */
    private static function activeStep(array $steps, ?array $job, ?array $archive): ?array
    {
        foreach ($steps as $i => [$name, $state, $detail]) {
            if ($state !== self::ACTIVE) {
                continue;
            }
            $pct = static fn ($d, $t): ?int => $t ? (int) min(100, max(0, floor(100 * (int) $d / (int) $t))) : null;
            $cnt = null; // «N з M» — сколько единиц работы сделано из скольки
            switch ($i) {
                case 0:
                    $p = $pct($job['files_got'] ?? 0, $job['files_expected'] ?? 0);
                    $cnt = !empty($job['files_expected']) ? Yii::t('medadmin', 'файлов {done} из {total}', ['done' => min((int) ($job['files_got'] ?? 0), (int) $job['files_expected']), 'total' => (int) $job['files_expected']]) : null;
                    break;
                case 1:
                    $p = ($job['status'] ?? '') === 'compressing'
                        ? $pct($job['compress_done'] ?? 0, $job['compress_total'] ?? 0)
                        : $pct($job['prepare_done'] ?? 0, $job['prepare_total'] ?? 0);
                    $name = ($job['status'] ?? '') === 'compressing' ? Yii::t('medadmin', 'Сжатие') : Yii::t('medadmin', 'Подготовка просмотра');
                    [$cd, $ct] = ($job['status'] ?? '') === 'compressing' ? [$job['compress_done'] ?? 0, $job['compress_total'] ?? 0] : [$job['prepare_done'] ?? 0, $job['prepare_total'] ?? 0];
                    $cnt = $ct ? (($job['status'] ?? '') === 'compressing' ? Yii::t('medadmin', 'файлов {done} из {total}', ['done' => min((int) $cd, (int) $ct), 'total' => (int) $ct]) : Yii::t('medadmin', 'кадров {done} из {total}', ['done' => min((int) $cd, (int) $ct), 'total' => (int) $ct])) : null;
                    break;
                case 2:
                    $p = isset($archive['progress']) && $archive['progress'] !== null ? (int) min(100, max(0, (int) $archive['progress'])) : null;
                    break;
                case 3:
                    $p = isset($archive['upload_progress']) && $archive['upload_progress'] !== null ? (int) min(100, max(0, (int) $archive['upload_progress'])) : null;
                    if ($p !== null && (int) ($archive['size'] ?? 0) > 0) { // размер архива известен после упаковки: передано = доля от него
                        $cnt = Yii::t('medadmin', '{done} из {total}', ['done' => self::bytes((int) round((int) $archive['size'] * $p / 100)), 'total' => self::bytes((int) $archive['size'])]);
                    }
                    break;
                default:
                    $p = null;
            }

            return ['name' => $name, 'percent' => $p, 'count' => $cnt];
        }

        return null;
    }

    /** Размер человекочитаемо: «675,7 МБ». */
    public static function bytes(int $n): string
    {
        $u = [Yii::t('medadmin', 'Б'), Yii::t('medadmin', 'КБ'), Yii::t('medadmin', 'МБ'), Yii::t('medadmin', 'ГБ'), Yii::t('medadmin', 'ТБ')];
        $i = 0;
        $v = (float) $n;
        while ($v >= 1024 && $i < 4) {
            $v /= 1024;
            $i++;
        }

        return str_replace('.', ',', $i === 0 ? (string) $n : number_format($v, 1, '.', '')) . ' ' . $u[$i];
    }

    /** Короткая подпись текущего шага для полосы прогресса: «Пакування — 68%». */
    private static function current(array $steps): string
    {
        foreach ([self::ACTIVE, self::WAIT, self::ERROR] as $want) {
            foreach ($steps as [$n, $state, $d]) {
                if ($state === $want) {
                    return $n . ($d !== '' ? ' — ' . $d : '');
                }
            }
        }

        return '';
    }

    /**
     * Текст ошибки для показа: «хранилище выключено» — подробности (куда нажимать) только для IT (право manageSystem), остальным — обратиться в IT.
     * Вне веб-запроса (воркеры, консоль) пользователя нет: возвращается как есть.
     */
    public static function visibleError(?string $error): ?string
    {
        // «хранилище выключено»: текст начинается с OFF_PREFIX или лежит в БД кодом (Tr::store) — прежний текст (до 2026-12-02) или нынешний
        $off = \common\components\storage\StorageRegistry::isOffMessage($error) || ($error !== null && in_array($error, array_filter([
            \common\components\i18n\Tr::codeOf(\common\components\i18n\Tr::src('Хранилище выключено: активного профиля нет. Включите профиль в backend → Хранилище («Сделать активным»).')),
            \common\components\i18n\Tr::codeOf(\common\components\i18n\Tr::src('Хранилище выключено: для этого назначения хранилище не выбрано (backend → Хранилища → Назначения).')),
        ]), true));
        if (!$off) {
            return $error;
        }
        $web = \Yii::$app instanceof \yii\web\Application;
        if ($web && !\Yii::$app->user->can('manageSystem')) {
            return \Yii::t('medadmin', 'Хранилище выключено. Обратитесь в IT.');
        }

        return $error === null ? null : \common\components\i18n\Tr::out($error);
    }

    /** Первая найденная причина ошибки по шагам (для вывода под цепочкой). */
    public static function firstError(?array $job, ?array $archive): ?string
    {
        foreach ([[$job['status'] ?? null, 'error', $job], [$archive['status'] ?? null, 'error', $archive]] as [$st, $key, $row]) {
            if ($st === 'error' && !empty($row[$key])) {
                return self::visibleError((string) $row[$key]);
            }
        }
        if (!empty($archive) && ($archive['upload_status'] ?? null) === 'error' && !empty($archive['upload_error'])) {
            return self::visibleError((string) $archive['upload_error']);
        }

        return null;
    }

    private static function download(?array $job, ?array $archive): array
    {
        if ($job === null) {
            // скачивания нет в базе: либо ещё не подтверждено, либо архив есть без задания (старые данные)
            return $archive !== null ? [Yii::t('medadmin', 'Загрузка'), self::DONE, ''] : [Yii::t('medadmin', 'Загрузка'), self::SKIP, Yii::t('medadmin', 'не запускалось')];
        }
        switch ($job['status'] ?? '') {
            case 'queued':
                return [Yii::t('medadmin', 'Загрузка'), self::WAIT, Yii::t('medadmin', 'в очереди{attempt}', ['attempt' => !empty($job['attempts']) ? ', ' . Yii::t('medadmin', 'попытка {n}', ['n' => (int) $job['attempts'] + 1]) : ''])];
            case 'running':
                $got = (int) ($job['files_got'] ?? 0);
                $exp = $job['files_expected'] ?? null;

                return [Yii::t('medadmin', 'Загрузка'), self::ACTIVE, $exp ? Yii::t('medadmin', '{got} из {total} файлов ({pct}%)', ['got' => $got, 'total' => (int) $exp, 'pct' => (int) floor(100 * $got / max(1, (int) $exp))]) : Yii::t('medadmin', '{got} файлов', ['got' => $got])];
            case 'error':
                // ошибка на этапе обработки (сжатие, подготовка просмотра) — её показывает шаг «Обробка», скачивание к этому моменту завершено
                if ((!empty($job['compress_started_at']) && empty($job['compress_finished_at'])) || (!empty($job['prepare_started_at']) && empty($job['prepare_finished_at']))) {
                    return [Yii::t('medadmin', 'Загрузка'), self::DONE, ''];
                }

                return [Yii::t('medadmin', 'Загрузка'), self::ERROR, Yii::t('medadmin', 'ошибка')];
            case 'cancelled':
                return [Yii::t('medadmin', 'Загрузка'), self::SKIP, Yii::t('medadmin', 'отменено')];
            default:
                return [Yii::t('medadmin', 'Загрузка'), self::DONE, !empty($job['warning']) ? Yii::t('medadmin', 'без служебных объектов: {list}', ['list' => (string) $job['warning']]) : ''];
        }
    }

    /** Обработка снимков перед упаковкой: сжатие без потерь и подготовка просмотра (статусы задания downloaded, compressing, compressed, preparing). */
    private static function process(?array $job, ?array $archive): array
    {
        $n = Yii::t('medadmin', 'Обработка');
        if ($job === null) {
            return $archive !== null ? [$n, self::DONE, ''] : [$n, self::SKIP, ''];
        }
        $pct = static fn (?int $d, ?int $t): string => $t ? Yii::t('medadmin', '{done} из {total} ({pct}%)', ['done' => (int) $d, 'total' => $t, 'pct' => (int) min(100, floor(100 * (int) $d / max(1, $t)))]) : '';
        switch ($job['status'] ?? '') {
            case 'queued':
            case 'running':
            case 'cancelled':
                return [$n, self::SKIP, ''];
            case 'downloaded':
                return [$n, self::WAIT, Yii::t('medadmin', 'ждёт воркер сжатия')];
            case 'compressing':
                $d = $pct(isset($job['compress_done']) ? (int) $job['compress_done'] : null, isset($job['compress_total']) ? (int) $job['compress_total'] : null);

                return [$n, self::ACTIVE, Yii::t('medadmin', 'сжатие{progress}', ['progress' => $d !== '' ? ': ' . $d : ''])];
            case 'compressed':
                return [$n, self::WAIT, Yii::t('medadmin', 'ждёт воркер подготовки просмотра')];
            case 'preparing':
                $d = $pct(isset($job['prepare_done']) ? (int) $job['prepare_done'] : null, isset($job['prepare_total']) ? (int) $job['prepare_total'] : null);

                return [$n, self::ACTIVE, Yii::t('medadmin', 'подготовка просмотра{progress}', ['progress' => $d !== '' ? ': ' . Yii::t('medadmin', 'кадров') . ' ' . $d : ''])];
            case 'error':
                // на каком этапе остановилось: по меткам начала и конца этапов
                if (!empty($job['compress_started_at']) && empty($job['compress_finished_at'])) {
                    return [$n, self::ERROR, Yii::t('medadmin', 'ошибка сжатия')];
                }
                if (!empty($job['prepare_started_at']) && empty($job['prepare_finished_at'])) {
                    return [$n, self::ERROR, Yii::t('medadmin', 'ошибка подготовки просмотра')];
                }

                return [$n, self::SKIP, ''];
            default:
                return [$n, self::DONE, ''];
        }
    }

    private static function pack(?array $job, ?array $archive): array
    {
        if ($archive === null) {
            $jobDone = ($job['status'] ?? '') === 'done';

            return [Yii::t('medadmin', 'Упаковка'), $jobDone ? self::WAIT : self::SKIP, $jobDone ? Yii::t('medadmin', 'ждёт воркер') : ''];
        }
        switch ($archive['status'] ?? '') {
            case 'queued':
                return [Yii::t('medadmin', 'Упаковка'), self::WAIT, Yii::t('medadmin', 'в очереди{attempt}', ['attempt' => !empty($archive['attempts']) ? ', ' . Yii::t('medadmin', 'попытка {n}', ['n' => (int) $archive['attempts'] + 1]) : ''])];
            case 'running':
                return [Yii::t('medadmin', 'Упаковка'), self::ACTIVE, isset($archive['progress']) && $archive['progress'] !== null ? (int) $archive['progress'] . '%' : Yii::t('medadmin', 'идёт')];
            case 'error':
                return [Yii::t('medadmin', 'Упаковка'), self::ERROR, Yii::t('medadmin', 'ошибка')];
            default:
                return [Yii::t('medadmin', 'Упаковка'), self::DONE, !empty($archive['size']) ? self::size((int) $archive['size']) : ''];
        }
    }

    private static function upload(?array $archive): array
    {
        if ($archive === null || ($archive['status'] ?? '') !== 'ready') {
            return [Yii::t('medadmin', 'Выгрузка'), self::SKIP, ''];
        }
        switch ($archive['upload_status'] ?? '') {
            case 'pending':
                return [Yii::t('medadmin', 'Выгрузка'), self::WAIT, Yii::t('medadmin', 'в очереди{attempt}', ['attempt' => !empty($archive['upload_attempts']) ? ', ' . Yii::t('medadmin', 'попытка {n}', ['n' => (int) $archive['upload_attempts'] + 1]) : ''])];
            case 'uploading':
                return [Yii::t('medadmin', 'Выгрузка'), self::ACTIVE, isset($archive['upload_progress']) && $archive['upload_progress'] !== null ? (int) $archive['upload_progress'] . '%' : Yii::t('medadmin', 'идёт')];
            case 'error':
                return [Yii::t('medadmin', 'Выгрузка'), self::ERROR, Yii::t('medadmin', 'ошибка')];
            default:
                return [Yii::t('medadmin', 'Выгрузка'), self::DONE, ''];
        }
    }

    private static function portal(?array $archive, ?string $delivery, bool $published = true): array
    {
        $uploaded = $archive !== null && ($archive['status'] ?? '') === 'ready' && ($archive['upload_status'] ?? '') === 'uploaded';
        if (!$uploaded) {
            return [Yii::t('medadmin', 'Портал'), self::SKIP, ''];
        }
        if (!$published) {
            return [Yii::t('medadmin', 'Портал'), self::SKIP, Yii::t('medadmin', 'не опубликовано')]; // решение снято или «приховано»: на портале дослідження не показується
        }
        switch ($delivery) {
            case 'queued':
                return [Yii::t('medadmin', 'Портал'), self::ACTIVE, Yii::t('medadmin', 'передаётся')];
            case 'dead':
                return [Yii::t('medadmin', 'Портал'), self::ERROR, Yii::t('medadmin', 'портал отклонил команду')];
            case 'sent':
                return [Yii::t('medadmin', 'Портал'), self::DONE, Yii::t('medadmin', 'передано')];
            default:
                return [Yii::t('medadmin', 'Портал'), self::WAIT, Yii::t('medadmin', 'команда ещё не поставлена')];
        }
    }

    private static function size(int $bytes): string
    {
        return $bytes >= 1073741824 ? round($bytes / 1073741824, 1) . ' ' . Yii::t('medadmin', 'ГБ') : round($bytes / 1048576) . ' ' . Yii::t('medadmin', 'МБ');
    }
}
