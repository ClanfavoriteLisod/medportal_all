<?php
// namespace common\components\video

declare(strict_types=1);

namespace common\components\video;

use common\components\i18n\Tr;
use common\components\storage\StorageCheck;
use common\components\storage\StorageRegistry;
use common\models\PatientEvent;
use common\models\VideoRecord;
use common\models\Workplace;
use Symfony\Component\Process\Process;
use Yii;

/**
 * Обработка записи видео процедуры (spec/MODULES.md, 7.4), по шагу на воркер:
 *   copy    — исходник из общей папки → рабочая папка на диске данных (дальше общую папку можно переименовывать);
 *   prepare — ffprobe; H.264 (+AAC или без звука) — дорожки переносятся в MP4 без перекодирования, с заголовком для быстрого старта (faststart);
 *             иначе перекодирование в H.264/AAC MP4 до video.max_height; «прибрать звук» — без звуковой дорожки; кадр-обложка;
 *   upload  — MP4 и обложка в хранилище назначения «Видео процедур», рабочая папка удаляется; затем «на проверке» или сразу
 *             «опубликовано» — по настройке рабочего места «Кто публикует» (у кабинета мед.администратора — сразу).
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
        VideoRecord::updateAll(['status' => $wait, 'progress' => null], ['status' => $busy]);
    }

    /** Следующая запись для шага (старые первыми, с учётом паузы до повтора). */
    public static function next(string $step): ?VideoRecord
    {
        return VideoRecord::find()->where(['status' => self::STEPS[$step][0]])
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

    /** Копия исходника из общей папки на диск данных (с проверкой отпечатка — тот ли это файл). */
    public static function copy(VideoRecord $r): void
    {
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
        self::copyFile($full, $dst, static function (int $pct) use ($r): void {
            VideoRecord::updateAll(['progress' => $pct], ['id' => $r->id]);
        });
        if ((int) filesize($dst) !== (int) $r->size) {
            @unlink($dst);
            throw new \RuntimeException('Размер копии не совпал с исходником: повторим.');
        }
        $r->updateAttributes(['local_path' => $dst]);
    }

    /** Подготовка для браузера: faststart или перекодирование, обложка, длительность и размер кадра. */
    public static function prepare(VideoRecord $r): void
    {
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
        $tmp = $dir . '/video.tmp.mp4';
        @unlink($tmp);
        $s = Yii::$app->settings;
        $maxH = max(240, (int) $s->get('video.max_height'));
        // H.264 4:2:0 не выше предела — дорожка переносится как есть (из любого контейнера в MP4), иначе перекодирование
        $copyVideo = $v['codec'] === 'h264' && in_array($v['pix_fmt'], ['yuv420p', 'yuvj420p'], true) && (int) $v['height'] <= $maxH;
        $audio = !$r->mute && $info['audio'] !== null;
        $copyAudio = $audio && $info['audio']['codec'] === 'aac';
        $cmd = [self::bin('video.ffmpeg'), '-hide_banner', '-nostdin', '-y', '-i', $src, '-map', '0:v:0'];
        if ($audio) {
            $cmd = array_merge($cmd, ['-map', '0:a:0']);
        }
        $cmd = array_merge($cmd, $copyVideo ? ['-c:v', 'copy'] : [
            '-c:v', 'libx264', '-preset', (string) $s->get('video.preset'), '-crf', (string) (int) $s->get('video.crf'),
            '-vf', 'scale=-2:min(ih\\,' . $maxH . ')', '-pix_fmt', 'yuv420p', '-profile:v', 'high',
        ]);
        $cmd = array_merge($cmd, !$audio ? ['-an'] : ($copyAudio ? ['-c:a', 'copy'] : ['-c:a', 'aac', '-b:a', '128k', '-ac', '2']));
        $cmd = array_merge($cmd, ['-sn', '-dn', '-map_metadata', '-1', '-movflags', '+faststart', '-f', 'mp4', $tmp]);
        $duration = max(1.0, (float) $info['duration']);
        self::exec($cmd, 6 * 3600, static function (string $line) use ($r, $duration): void {
            if (preg_match('/time=(\d+):(\d+):(\d+(?:\.\d+)?)/', $line, $m)) {
                $pct = (int) min(99, ((int) $m[1] * 3600 + (int) $m[2] * 60 + (float) $m[3]) / $duration * 100);
                VideoRecord::updateAll(['progress' => $pct], ['id' => $r->id]);
            }
        });
        if (!is_file($tmp) || filesize($tmp) === 0) {
            throw new VideoFailure(Tr::src('ffmpeg не создал файл: запись повреждена или формат не поддерживается'));
        }
        rename($tmp, $out);
        $ready = self::probe($out);
        // обложка: кадр на трети записи (не дальше 10 с), ширина 640
        $poster = $dir . '/poster.jpg';
        $at = min(10.0, max(0.0, (float) $ready['duration'] / 3));
        try {
            self::exec([self::bin('video.ffmpeg'), '-hide_banner', '-nostdin', '-y', '-ss', sprintf('%.2f', $at), '-i', $out, '-frames:v', '1', '-vf', 'scale=640:-2', '-q:v', '4', $poster], 300);
        } catch (\Throwable $e) {
            @unlink($poster); // без обложки видео всё равно показывается
            Yii::warning('Видео ' . $r->uid . ': обложка не получилась — ' . $e->getMessage(), 'video');
        }
        @unlink($src);
        $rv = $ready['video'] ?? $v;
        $r->updateAttributes(['local_path' => $out, 'size' => (int) filesize($out), 'duration' => (int) round((float) $ready['duration']), 'width' => (int) $rv['width'], 'height' => (int) $rv['height']]);
    }

    /** Выгрузка MP4 и обложки в хранилище «Видео процедур», затем «на проверке» или «опубликовано». */
    public static function upload(VideoRecord $r): void
    {
        $file = (string) $r->local_path;
        if (!is_file($file)) {
            throw new VideoFailure(Tr::src('готовый файл записи на сервере клиники пропал: удалите запись и привяжите файл заново'));
        }
        $code = StorageRegistry::codeForUpload('video');
        $storage = StorageRegistry::forCode($code);
        $base = 'patient/' . \common\components\document\StorageKeys::patient($r->patient?->moid, (int) $r->patient_id) . '/video/' . $r->uid;
        $key = $base . '.mp4';
        $last = [0, 0.0];
        $storage->putFile($key, $file, ['contentType' => 'video/mp4', 'onProgress' => static function (int $pct) use ($r, &$last): void {
            if ($pct !== $last[0] && microtime(true) - $last[1] >= 2.0) {
                $last = [$pct, microtime(true)];
                VideoRecord::updateAll(['progress' => $pct], ['id' => $r->id]);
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
        $publish = self::publishPolicy($r->workplace) === 'self' && ($r->patient === null || \common\components\cabinet\CabinetAuto::blockedState($r->patient) === null);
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

    /** Кто публикует по настройке места: self — сразу, peer/medadmin — «на проверке». У кабинета мед.администратора — сразу. */
    public static function publishPolicy(?Workplace $w): string
    {
        return $w === null ? 'self' : (string) $w->option('video.publish_policy');
    }

    /**
     * ffprobe: формат, длительность, первая видео- и звуковая дорожки.
     *
     * @return array{format: string, duration: float, video: ?array{codec: string, width: int, height: int, pix_fmt: string}, audio: ?array{codec: string}}
     */
    public static function probe(string $file): array
    {
        $json = self::exec([self::bin('video.ffprobe'), '-v', 'error', '-print_format', 'json', '-show_format', '-show_streams', $file], 120);
        $d = json_decode($json, true);
        if (!is_array($d) || !isset($d['format'])) {
            throw new VideoFailure(Tr::src('ffprobe не распознал файл: это не видео или файл повреждён'));
        }
        $video = $audio = null;
        foreach ((array) ($d['streams'] ?? []) as $st) {
            if ($video === null && ($st['codec_type'] ?? '') === 'video' && empty($st['disposition']['attached_pic'])) {
                $video = ['codec' => (string) ($st['codec_name'] ?? ''), 'width' => (int) ($st['width'] ?? 0), 'height' => (int) ($st['height'] ?? 0), 'pix_fmt' => (string) ($st['pix_fmt'] ?? '')];
            } elseif ($audio === null && ($st['codec_type'] ?? '') === 'audio') {
                $audio = ['codec' => (string) ($st['codec_name'] ?? '')];
            }
        }

        return ['format' => (string) ($d['format']['format_name'] ?? ''), 'duration' => (float) ($d['format']['duration'] ?? 0), 'video' => $video, 'audio' => $audio];
    }

    private static function bin(string $setting): string
    {
        $v = (string) Yii::$app->settings->get($setting);

        return preg_match('#^[A-Za-z0-9_./-]+$#', $v) ? $v : basename($setting === 'video.ffprobe' ? 'ffprobe' : 'ffmpeg');
    }

    /** Запуск программы (без оболочки), вывод stdout; stderr — построчно в $onErr. Код возврата не 0 — исключение. */
    private static function exec(array $cmd, int $timeout, ?callable $onErr = null): string
    {
        $p = new Process($cmd, null, null, null, $timeout);
        $err = '';
        try {
            $p->run(static function (string $type, string $buf) use (&$err, $onErr): void {
                if ($type === Process::ERR) {
                    $err = substr($err . $buf, -4000);
                    if ($onErr !== null) {
                        foreach (preg_split('/[\r\n]+/', $buf) as $line) {
                            $onErr($line);
                        }
                    }
                }
            });
        } catch (\Symfony\Component\Process\Exception\ProcessStartFailedException|\Symfony\Component\Process\Exception\RuntimeException $e) {
            throw new VideoFailure(Tr::fmt('не удалось запустить {bin}: {msg} (установите ffmpeg: apt install ffmpeg)', ['bin' => $cmd[0], 'msg' => $e->getMessage()]));
        }
        if (!$p->isSuccessful()) {
            if ($p->getExitCode() === 127) {
                throw new VideoFailure(Tr::fmt('программа {bin} не найдена (установите ffmpeg: apt install ffmpeg)', ['bin' => $cmd[0]]));
            }
            throw new VideoFailure(Tr::fmt('{bin} завершился с ошибкой: {msg}', ['bin' => basename($cmd[0]), 'msg' => mb_substr(trim($err), -600)]));
        }

        return $p->getOutput();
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

    private static function removeDir(string $dir): void
    {
        if (!is_dir($dir) || !str_starts_with($dir, \common\components\storage\DataRoot::sub('video') . '/')) {
            return;
        }
        foreach (glob($dir . '/{,.}*', GLOB_BRACE) ?: [] as $f) {
            if (is_file($f)) {
                @unlink($f);
            }
        }
        @rmdir($dir);
    }

    /** Запись удалили, пока шёл шаг: ничего не меняем, остатки уберёт purge. */
    private static function deletedMeanwhile(VideoRecord $r): bool
    {
        return VideoRecord::find()->where(['id' => $r->id, 'status' => VideoRecord::DELETED])->exists();
    }
}
