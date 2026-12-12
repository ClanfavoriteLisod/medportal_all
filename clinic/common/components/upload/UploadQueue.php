<?php
// namespace common\components\upload

declare(strict_types=1);

namespace common\components\upload;

use common\components\action\ActionException;
use common\components\patient\Moid;
use common\models\Patient;
use common\models\PatientEvent;
use common\models\PatientUpload;
use Yii;

/**
 * Очередь для внешней программы загрузки в PACS (адреса /queue/uploads…, модуль patientapi): принятые мед.администратором исследования
 * пациентов (отправки kind = study, статус accepted), файл которых лежит на сервере клиники. Программа видит очередь целиком (без «Мои»),
 * берёт отправку в работу (закрепление на upload.queue_claim_minutes), скачивает архив с сервера клиники, отправляет снимки в PACS и сообщает
 * результат: «готово» — то же, что кнопка «Перенесено»; «ошибка» — отправка остаётся в очереди, причину видит мед.администратор в карточке.
 * Описание для разработчика программы — docs/QUEUE-API.md.
 */
final class UploadQueue
{
    public static function claimSeconds(): int
    {
        return max(5, (int) Yii::$app->settings->get('upload.queue_claim_minutes')) * 60;
    }

    public static function claimed(PatientUpload $u): bool
    {
        return $u->queue_claimed_at !== null && time() - (int) $u->queue_claimed_at < self::claimSeconds();
    }

    /**
     * @param string $moid только этого пациента: MOID (первичный или карточки подразделения), с суффиксом «-P» или без; пусто — вся очередь
     * @return list<array<string,mixed>> очередь: самые давно принятые первыми; закреплённые за программой — только при $withClaimed
     */
    public static function items(bool $withClaimed = false, string $moid = ''): array
    {
        $out = [];
        $q = PatientUpload::find()->where(['status' => UploadStatus::ACCEPTED, 'kind' => UploadStatus::KIND_STUDY])->orderBy(['decided_at' => SORT_ASC, 'id' => SORT_ASC]);
        $moid = trim($moid);
        if ($moid !== '') {
            $base = Moid::fromPacsId($moid); // 12345-P → 12345, если «-P» — суффикс других клиник подразделения этого MOID
            $suffix = $base !== '' ? Moid::externalSuffix($base) : '';
            if ($suffix !== '' && $moid === $base . $suffix) {
                $moid = $base;
            }
            $ids = Patient::find()->select('id')->where(['moid' => $moid, 'merged_into_id' => null])->column();
            $ids = array_merge($ids, \common\models\PatientMisCard::find()->select('patient_id')->where(['moid' => $moid])->column());
            $q->andWhere(['patient_id' => array_values(array_unique(array_map('intval', $ids)))]);
        }
        foreach ($q->each(100) as $u) {
            /** @var PatientUpload $u */
            if (UploadIntake::localPath($u) === null || (!$withClaimed && self::claimed($u))) {
                continue;
            }
            $out[] = self::item($u);
        }

        return $out;
    }

    /** @return array<string,mixed> */
    public static function item(PatientUpload $u): array
    {
        $patient = $u->patient_id > 0 ? Patient::findOne((int) $u->patient_id) : null;
        [$moid, $suffix] = self::target($patient, (string) $u->moid);
        $report = $u->report();
        $studies = [];
        foreach ((array) ($report['studies'] ?? []) as $s) {
            $studies[] = [
                'uid' => (string) ($s['uid'] ?? ''), 'modality' => array_values((array) ($s['modality'] ?? [])), 'date' => $s['date'] ?? null,
                'description' => $s['description'] ?? null, 'series' => (int) ($s['series'] ?? 0), 'instances' => (int) ($s['instances'] ?? 0),
                'known' => $s['known'] ?? null, // pacs — уже есть в PACS (такое отправлять не нужно), upload — принято ранее; null — новое
            ];
        }
        $path = UploadIntake::localPath($u);

        return [
            'id' => (int) $u->id,
            'upload_uid' => (string) $u->upload_uid,
            'filename' => $u->fileName(),
            'size' => $path !== null ? (int) filesize($path) : (int) $u->size,
            'sha256' => $u->sha256,
            'password' => $u->plainPassword(),
            'uploaded_at' => $u->uploaded_at !== null ? (int) $u->uploaded_at : null,
            'accepted_at' => $u->decided_at !== null ? (int) $u->decided_at : null,
            'patient' => [
                'moid' => $moid,
                'target_patient_id' => $moid . $suffix, // Patient ID, под которым снимки кладут в PACS
                'fullname' => $patient !== null ? (string) $patient->fullname : null,
                'dob' => $patient !== null ? $patient->dob : null,
            ],
            'studies' => $studies,
            'warnings' => array_values((array) ($report['warnings'] ?? [])),
            'comment' => $u->comment,
            'clinic_name' => $u->clinic_name,
            'claimed' => self::claimed($u),
            'claimed_by' => self::claimed($u) ? $u->queue_client : null,
            'claimed_until' => self::claimed($u) ? (int) $u->queue_claimed_at + self::claimSeconds() : null,
            'last_error' => $u->queue_error === null ? null : \common\components\i18n\Tr::out($u->queue_error),
            'last_error_at' => $u->queue_error_at !== null ? (int) $u->queue_error_at : null,
        ];
    }

    public static function find(int $id): PatientUpload
    {
        $u = PatientUpload::findOne($id);
        if ($u === null || $u->kind !== UploadStatus::KIND_STUDY) {
            throw new ActionException('Нет такой отправки.', 404);
        }

        return $u;
    }

    /** Путь к архиву на сервере клиники. @throws ActionException */
    public static function file(PatientUpload $u): string
    {
        if ($u->status !== UploadStatus::ACCEPTED) {
            throw new ActionException('Отправка не в очереди (статус ' . $u->status . ').');
        }
        $p = UploadIntake::localPath($u);
        if ($p === null) {
            throw new ActionException('Файла нет на сервере клиники: возьмите его вручную в карточке отправки.', 410);
        }

        return $p;
    }

    public static function claim(PatientUpload $u, string $client): void
    {
        self::file($u);
        self::mine($u, $client);
        $u->queue_claimed_at = time();
        $u->queue_client = $client;
        $u->save(false);
        self::log($u, 'взята в работу программой «{client}»', $client);
    }

    public static function release(PatientUpload $u, string $client): void
    {
        self::mine($u, $client);
        $u->queue_claimed_at = null;
        $u->queue_client = null;
        $u->save(false);
    }

    /** Готово: отправлено в PACS. Эквивалент «Перенесено» (файл остаётся на срок buffer.keep_days, потом его убирает воркер). @param string[] $sentUids */
    public static function done(PatientUpload $u, string $client, array $sentUids = []): void
    {
        self::mine($u, $client);
        UploadActions::done($u, 0);
        $u->queue_claimed_at = null;
        $u->queue_client = null;
        $u->queue_error = null;
        $u->queue_error_at = null;
        $u->save(false);
        self::log($u, 'отправлена в PACS программой «{client}»' . ($sentUids !== [] ? ' (исследований: ' . count($sentUids) . ')' : ''), $client);
    }

    /** Ошибка программы: закрепление снимается, отправка остаётся в очереди, причина — в карточке мед.администратора. */
    public static function fail(PatientUpload $u, string $client, string $error): void
    {
        self::mine($u, $client);
        $u->queue_claimed_at = null;
        $u->queue_client = null;
        $u->queue_error = mb_substr(trim($error) !== '' ? trim($error) : \common\components\i18n\Tr::src('без пояснения'), 0, 500);
        $u->queue_error_at = time();
        $u->save(false);
        self::log($u, 'программа «{client}» не смогла отправить в PACS: ' . $u->queue_error, $client);
    }

    /** Действие допустимо, если отправка не закреплена за другой программой (свежее закрепление). @throws ActionException */
    private static function mine(PatientUpload $u, string $client): void
    {
        if (self::claimed($u) && (string) $u->queue_client !== $client) {
            throw new ActionException('Отправка уже взята другой программой («' . $u->queue_client . '»).');
        }
    }

    private static function log(PatientUpload $u, string $text, string $client): void
    {
        PatientEvent::log((int) $u->patient_id, 'upload', (string) $u->id, 'queue', str_replace('{client}', $client, $text));
    }

    /**
     * MOID и суффикс, под которыми принесённые исследования кладут в PACS: MOID карточки в подразделении, где задан суффикс других клиник
     * (главная клиника: 12345 + «-P»); у персоны без такой карточки — первичный MOID без суффикса (у филиалов суффикса нет).
     *
     * @return array{0:string,1:string}
     */
    private static function target(?Patient $patient, string $fallback): array
    {
        $moid = $patient !== null ? (string) $patient->moid : trim($fallback);
        $cards = $patient !== null ? \common\models\PatientMisCard::find()->select('moid')->where(['patient_id' => $patient->id])->orderBy(['id' => SORT_ASC])->column() : [];
        foreach (array_merge([$moid], $cards) as $m) {
            $ext = Moid::externalSuffix((string) $m);
            if ($ext !== '') {
                return [(string) $m, $ext];
            }
        }

        return [$moid, ''];
    }
}
