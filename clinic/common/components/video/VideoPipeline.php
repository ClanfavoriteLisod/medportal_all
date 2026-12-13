<?php
// namespace common\components\video

declare(strict_types=1);

namespace common\components\video;

use common\components\i18n\Tr;
use common\components\storage\StorageCheck;
use common\components\storage\StorageRegistry;
use common\models\PatientEvent;
use common\models\VideoRecord;
use common\components\media\Ffmpeg;
use common\components\media\MediaException;
use Yii;

/**
 * Обработка записи видео процедуры (spec/MODULES.md, 7.4), по шагу на воркер:
 *   copy    — исходник из общей папки → рабочая папка на диске данных (дальше общую папку можно переименовывать);
 *   prepare — ffprobe; H.264 (+AAC или без звука) — дорожки переносятся в MP4 без перекодирования, с заголовком для быстрого старта (faststart);
 *             иначе перекодирование в H.264/AAC MP4 до video.max_height; «прибрать звук» — без звуковой дорожки; кадр-обложка;
 *   upload  — MP4 и обложка в хранилище назначения «Видео процедур», рабочая папка удаляется; затем «на проверке» или сразу
 *             «опубликовано» — по настройке источника «Кто публикует» (VideoPublishRule).
 * Сбой сети/хранилища — повтор с нарастающей паузой (video.attempts), затем «ошибка»; ошибка файла (нет, изменился, не видео) — сразу «ошибка».
 * Удалённую запись воркер выгрузки убирает с сервера и из облака (purge). Исходник в общей папке не меняется никогда.
 */
final class VideoPipeline
{
    /** Шаг: статус «ждёт» → статус «в работе» → статус «готово». */
    public const STEPS = [
        'copy' => [VideoRecord::QUEUED, VideoRecord::COPYING, VideoRecord::COPIED],
        'prepare' => [VideoRecord::COPIED, VideoRecord::PREPARING, VideoRecord::PREPARED],
        'upload' => [VideoRecord::PREPARED, VideoRecord::UPLOADING, null],
    ];

    /** Прерванные шаги (воркер остановлен посреди работы) — снова в «ждёт». */
    public static function resetInterrupted(string $step): void
    {
        [$wait, $busy] = self::STEPS[$step];
        VideoRecord::updateAll(['status' => $wait, 'progress' => null], ['status' => $busy, 'task_id' => null]); // записи задач — у воркеров задач
    }

    /** Следующая запись для шага (старые первыми, с учётом паузы до повтора). */
    public static function next(string $step): ?VideoRecord
    {
        return VideoRecord::find()->where(['status' => self::STEPS[$step][0], 'task_id' => null])
            ->andWhere(['or', ['retry_after' => null], ['<=', 'retry_after', time()]])
            ->orderBy(['id' => SORT_ASC])->one();
    }

    /** Выполнить шаг для записи: статус «в работе» → работа → «готово» / повтор / «ошибка». Возвращает итоговый статус. */
    public static function run(string $step, VideoRecord $r): string
    {
        [$wait, $busy, $done] = self::STEPS[$step];
        if (VideoRecord::updateAll(['status' => $busy, 'progress' => null, 'updated_at' => time()], ['id' => $r->id, 'status' => $wait]) !== 1) {
            return (string) VideoRecord::find()->select('status')->where(['id' => $r->id])->scalar(); // запись успели удалить или взял другой
        }
        $r->refresh();
        try {
            match ($step) {
                'copy' => self::copy($r),
                'prepare' => self::prepare($r),
                'upload' => self::upload($r),
            };
            if (self::deletedMeanwhile($r)) {
                return VideoRecord::DELETED;
            }
            $attrs = ['attempts' => 0, 'retry_after' => null, 'progress' => null, 'error' => null, 'updated_at' => time()];
            if ($done !== null) {
                $attrs['status'] = $done;
            }
            $r->updateAttributes($attrs);
        } catch (\Throwable $e) {
            if (self::deletedMeanwhile($r)) {
                return VideoRecord::DELETED;
            }
            $msg = $e instanceof VideoFailure ? $e->getMessage() : Tr::fmt('сбой: {msg}', ['msg' => mb_strimwidth($e->getMessage(), 0, 900, '…')]);
            $max = max(1, (int) Yii::$app->settings->get('video.attempts'));
            $attempts = (int) $r->attempts + 1;
            if (!($e instanceof VideoFailure) && $attempts < $max) {
                $r->updateAttributes(['status' => $wait, 'attempts' => $attempts, 'retry_after' => time() + min(3600, 30 * 2 ** ($attempts - 1)), 'progress' => null, 'error' => $msg, 'updated_at' => time()]);
            } else {
                $r->updateAttributes(['status' => VideoRecord::FAILED, 'attempts' => $attempts, 'retry_after' => null, 'progress' => null, 'error' => $msg, 'updated_at' => time()]);
                PatientEvent::log((int) $r->patient_id, 'video', (string) $r->uid, 'failed', Tr::fmt('видео: ошибка обработки — {msg}', ['msg' => Tr::out($msg)]));
            }
            Yii::warning('Видео ' . $r->uid . ', шаг ' . $step . ': ' . $e->getMessage(), 'video');
        }
        $r->refresh();

        return (string) $r->status;
    }

    /**
     * Шаг задачи «Видео процедуры» (video.copy / video.prepare / video.upload, spec/TASKS.md): тот же код шага, что у прежних воркеров, статус записи
     * меняется так же (копирование → скопировано …) — показ в кабинете не меняется. Ход — и в запись, и в шаг задачи.
     * Ошибка файла (VideoFailure) — постоянная (StepFailed); остальное — временная, повторы делает движок задач; запись удалили — StepCancelled.
     */
    public static function runTaskStep(string $step, VideoRecord $r, \common\components\tasks\StepContext $ctx): void
    {
        [$wait, $busy, $done] = self::STEPS[$step];
        if (self::deletedMeanwhile($r)) {
            throw new \common\components\tasks\StepCancelled('Запись удалили.');
        }
        $r->updateAttributes(['status' => $busy, 'progress' => null, 'updated_at' => time()]);
        $progress = static function (int $pct) use ($r, $ctx): void {
            VideoRecord::updateAll(['progress' => $pct], ['id' => $r->id]);
            $ctx->progress($pct, 100);
        };
        try {
            match ($step) {
                'copy' => self::copy($r, $progress),
                'prepare' => self::prepare($r, $progress),
                'upload' => self::upload($r, $progress),
            };
        } catch (\Throwable $e) {
            if (self::deletedMeanwhile($r)) {
                throw new \common\components\tasks\StepCancelled('Запись удалили.');
            }
            $msg = $e instanceof VideoFailure ? $e->getMessage() : Tr::fmt('сбой: {msg}', ['msg' => mb_strimwidth($e->getMessage(), 0, 900, '…')]);
            // запись — снова «ждёт» с текстом сбоя (кабинет показывает «повтор: …»); окончательную ошибку ставит шаблон задачи
            $r->updateAttributes(['status' => $wait, 'progress' => null, 'error' => $msg, 'updated_at' => time()]);
            Yii::warning('Видео ' . $r->uid . ', шаг задачи ' . $step . ': ' . $e->getMessage(), 'video');
            throw $e instanceof VideoFailure ? new \common\components\tasks\StepFailed(Tr::out($msg)) : $e;
        }
        if (self::deletedMeanwhile($r)) {
            throw new \common\components\tasks\StepCancelled('Запись удалили.');
        }
        $attrs = ['attempts' => 0, 'retry_after' => null, 'progress' => null, 'error' => null, 'updated_at' => time()];
        if ($done !== null) {
            $attrs['status'] = $done;
        }
        $r->updateAttributes($attrs);
        $ctx->progress(100, 100, true);
    }

    /** Копия исходника из общей папки на диск данных (с проверкой отпечатка — тот ли это файл). */
    public static function copy(VideoRecord $r, ?callable $onProgress = null): void
    {
        $onProgress ??= static function (int $pct) use ($r): void {
            VideoRecord::updateAll(['progress' => $pct], ['id' => $r->id]);
        };
        $source = $r->source;
        $full = $source !== null ? VideoFiles::resolve($source, $r->source_path) : null;
        if ($full === null) {
            throw new VideoFailure(Tr::fmt('файл не найден по пути {path}: удалите запись и привяжите файл заново', ['path' => ($source?->title ?? '?') . ': ' . $r->source_path]));
        }
        if (VideoFiles::fingerprint($full) !== $r->fingerprint) {
            throw new VideoFailure(Tr::fmt('файл по пути {path} изменился после привязки: удалите запись и привяжите файл заново', ['path' => $r->source_path]));
        }
        \common\components\storage\DataRoot::assertReady();
        $dir = $r->workDir();
        if (!is_dir($dir) && !@mkdir($dir, 0770, true) && !is_dir($dir)) {
            throw new \RuntimeException('Не удалось создать папку ' . $dir);
        }
        $dst = $dir . '/source.' . strtolower(pathinfo($full, PATHINFO_EXTENSION));
        self::copyFile($full, $dst, $onProgress);
        if ((int) filesize($dst) !== (int) $r->size) {
            @unlink($dst);
            throw new \RuntimeException('Размер копии не совпал с исходником: повторим.');
        }
        $r->updateAttributes(['local_path' => $dst]);
    }

    /** Подготовка для браузера: faststart или перекодирование, обложка, длительность и размер кадра. */
    public static function prepare(VideoRecord $r, ?callable $onProgress = null): void
    {
        $onProgress ??= static function (int $pct) use ($r): void {
            VideoRecord::updateAll(['progress' => $pct], ['id' => $r->id]);
        };
        $src = (string) $r->local_path;
        if (!is_file($src)) {
            throw new VideoFailure(Tr::src('копия записи на сервере клиники пропала: удалите запись и привяжите файл заново'));
        }
        $info = self::probe($src);
        $v = $info['video'];
        if ($v === null) {
            throw new VideoFailure(Tr::src('в файле нет видеодорожки: это не запись процедуры'));
        }
        $dir = dirname($src);
        $out = $dir . '/video.mp4';
        $s = Yii::$app->settings;
        $ff = self::ffmpeg();
        self::media(static fn () => $ff->toMp4($src, $out, (int) $s->get('video.max_height'), (string) $s->get('video.preset'), (int) $s->get('video.crf'), (bool) $r->mute, $info, $onProgress));
        $ready = self::probe($out);
        // обложка: кадр на трети записи (не дальше 10 с), ширина 640
        $poster = $dir . '/poster.jpg';
        try {
            $ff->poster($out, $poster, min(10.0, max(0.0, (float) $ready['duration'] / 3)));
        } catch (\Throwable $e) {
            @unlink($poster); // без обложки видео всё равно показывается
            Yii::warning('Видео ' . $r->uid . ': обложка не получилась — ' . $e->getMessage(), 'video');
        }
        @unlink($src);
        $rv = $ready['video'] ?? $v;
        $r->updateAttributes(['local_path' => $out, 'size' => (int) filesize($out), 'duration' => (int) round((float) $ready['duration']), 'width' => (int) $rv['width'], 'height' => (int) $rv['height']]);
    }

    /** Выгрузка MP4 и обложки в хранилище «Видео процедур», затем «на проверке» или «опубликовано». */
    public static function upload(VideoRecord $r, ?callable $onProgress = null): void
    {
        $onProgress ??= static function (int $pct) use ($r): void {
            VideoRecord::updateAll(['progress' => $pct], ['id' => $r->id]);
        };
        $file = (string) $r->local_path;
        if (!is_file($file)) {
            throw new VideoFailure(Tr::src('готовый файл записи на сервере клиники пропал: удалите запись и привяжите файл заново'));
        }
        $code = StorageRegistry::codeForUpload('video');
        $storage = StorageRegistry::forCode($code);
        $base = 'patient/' . \common\components\document\StorageKeys::patient($r->patient?->moid, (int) $r->patient_id) . '/video/' . $r->uid;
        $key = $base . '.mp4';
        $last = [0, 0.0];
        $storage->putFile($key, $file, ['contentType' => 'video/mp4', 'onProgress' => static function (int $pct) use ($onProgress, &$last): void {
            if ($pct !== $last[0] && microtime(true) - $last[1] >= 2.0) {
                $last = [$pct, microtime(true)];
                $onProgress($pct);
            }
        }]);
        if ($storage->size($key) !== (int) filesize($file)) {
            $storage->delete($key);
            throw new \RuntimeException('Размер объекта в хранилище не совпал с файлом: повторим.');
        }
        $poster = dirname($file) . '/poster.jpg';
        $posterKey = null;
        if (is_file($poster)) {
            $posterKey = $base . '.jpg';
            $storage->putFile($posterKey, $poster, ['contentType' => 'image/jpeg']);
        }
        // «врач публикует сам», но кабинет удалён / пациент против портала — без ответа сотрудника не публикуется: «на проверке»
        $publish = VideoPublishRule::atOnce($r) && ($r->patient === null || \common\components\cabinet\CabinetAuto::blockedState($r->patient) === null);
        $now = time();
        $r->updateAttributes([
            'storage_code' => $code, 'storage_key' => $key, 'poster_key' => $posterKey, 'local_path' => null,
            'status' => $publish ? VideoRecord::PUBLISHED : VideoRecord::REVIEW,
            'published_by' => $publish ? ($r->doctor_id ?? $r->created_by) : null, 'published_at' => $publish ? $now : null,
        ]);
        self::removeDir($r->workDir());
        if ($publish) {
            VideoRetention::start($r, $now);
        }
        if ($publish && $r->patient !== null) {
            $note = \common\components\cabinet\CabinetAuto::onPublish($r->patient, (int) ($r->published_by ?? 0)); // кабинет создаётся сам при публикации
            if ($note !== null) {
                Yii::info('Видео ' . $r->uid . ': ' . $note, 'video');
            }
        }
        PatientEvent::log((int) $r->patient_id, 'video', (string) $r->uid, $publish ? 'publish' : 'ready',
            $publish ? Tr::fmt('видео готово и опубликовано: {title}', ['title' => $r->title]) : Tr::fmt('видео готово, ждёт проверки: {title}', ['title' => $r->title]));
        VideoPortal::sync($r); // опубликовано — на портал и уведомление пациенту (кабинет создан выше)
    }

    /** Удалённая запись: рабочая папка на сервере и объекты в облаке убираются (исходник в общей папке — нет). */
    public static function purge(VideoRecord $r): void
    {
        self::removeDir($r->workDir());
        if ($r->storage_key !== null) {
            StorageCheck::dropQuietly($r->storage_key, $r->storage_code);
            StorageCheck::dropQuietly($r->poster_key, $r->storage_code);
        }
        $r->updateAttributes(['purged_at' => time(), 'local_path' => null]);
    }

    /** Удалённая запись, которую ещё не убрали с сервера и из облака. */
    public static function nextPurge(): ?VideoRecord
    {
        return VideoRecord::find()->where(['status' => VideoRecord::DELETED, 'purged_at' => null])->orderBy(['id' => SORT_ASC])->one();
    }

    /**
     * ffprobe (основа: common\components\media\Ffmpeg): формат, длительность, первая видео- и звуковая дорожки.
     *
     * @return array{format: string, duration: float, video: ?array{codec: string, width: int, height: int, pix_fmt: string}, audio: ?array{codec: string}}
     */
    public static function probe(string $file): array
    {
        return self::media(static fn (): array => self::ffmpeg()->probe($file));
    }

    /** ffmpeg и ffprobe по настройкам модуля «Видео процедур» (video.ffmpeg, video.ffprobe). */
    private static function ffmpeg(): Ffmpeg
    {
        $s = Yii::$app->settings;

        return new Ffmpeg((string) $s->get('video.ffmpeg'), (string) $s->get('video.ffprobe'));
    }

    /** Ошибка ffmpeg/ffprobe — ошибка записи (VideoFailure: без повторов), текст тот же. */
    private static function media(callable $fn): mixed
    {
        try {
            return $fn();
        } catch (MediaException $e) {
            throw new VideoFailure($e->getMessage(), 0, $e);
        }
    }

    /** Копирование частями с ходом в процентах. */
    private static function copyFile(string $from, string $to, callable $onProgress): void
    {
        $in = @fopen($from, 'rb');
        $out = @fopen($to . '.part', 'wb');
        if ($in === false || $out === false) {
            throw new \RuntimeException('Не удалось открыть файл для копирования: ' . ($in === false ? $from : $to));
        }
        $total = max(1, (int) filesize($from));
        $done = 0;
        $last = [0, 0.0];
        try {
            while (!feof($in)) {
                $buf = fread($in, 8 * 1024 * 1024);
                if ($buf === false) {
                    throw new \RuntimeException('Чтение прервалось: ' . $from);
                }
                if (fwrite($out, $buf) !== strlen($buf)) {
                    throw new \RuntimeException('Не хватило места на диске данных или запись прервалась.');
                }
                $done += strlen($buf);
                $pct = (int) min(99, $done * 100 / $total);
                if ($pct !== $last[0] && microtime(true) - $last[1] >= 2.0) {
                    $last = [$pct, microtime(true)];
                    $onProgress($pct);
                }
            }
        } finally {
            fclose($in);
            fclose($out);
        }
        if (!rename($to . '.part', $to)) {
            throw new \RuntimeException('Не удалось переименовать копию: ' . $to);
        }
    }

    /** Рабочая папка записи — только внутри каталога видео на диске данных (защита от ошибки в пути). */
    private static function removeDir(string $dir): void
    {
        if (str_starts_with($dir, \common\components\storage\DataRoot::sub('video') . '/')) {
            \common\components\files\Dirs::remove($dir);
        }
    }

    /** Запись удалили, пока шёл шаг: ничего не меняем, остатки уберёт purge. */
    private static function deletedMeanwhile(VideoRecord $r): bool
    {
        return VideoRecord::find()->where(['id' => $r->id, 'status' => VideoRecord::DELETED])->exists();
    }
}
