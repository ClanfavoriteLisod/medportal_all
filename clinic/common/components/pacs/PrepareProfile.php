<?php

declare(strict_types=1);

namespace common\components\pacs;

use common\models\PacsDownloadJob;
use Yii;

/**
 * Профиль подготовки исследования: для чего скачано задание PACS и с какими настройками его обрабатывают шаги
 * «скачивание → сжатие (pacs-compress) → подготовка (pacs-prepare) → упаковка».
 *
 *   portal — кабинет пациента: настройки archive.* (сжатие, DICOMDIR, браузерный просмотрщик); упаковывает archive-builder (7z с паролем, портал);
 *   export — выгрузка для описания (рентгенологи, spec/STUDY-EXPORT.md): настройки study_export.*; упаковывает study-export (один ZIP на выгрузку, FTP).
 *
 * Шаги одни и те же, каждый берёт настройки из профиля своего задания (PacsDownloadJob::$profile).
 */
final class PrepareProfile
{
    public const PORTAL = 'portal';
    public const EXPORT = 'export';

    private function __construct(
        public readonly string $id,
        /** формат сжатия снимков (archive.recompress: off | j2k_lossless | jpegls_lossless | rle_lossless) */
        public readonly string $recompress,
        public readonly bool $dicomdir,
        /** браузерный просмотрщик (VIEWER.html и кадры JPEG) */
        public readonly bool $viewer,
    ) {
    }

    public static function of(PacsDownloadJob $job): self
    {
        return self::byId((string) ($job->profile ?? self::PORTAL));
    }

    public static function byId(string $id): self
    {
        $s = Yii::$app->settings;
        if ($id === self::EXPORT) {
            return new self(self::EXPORT, (string) $s->get('study_export.recompress'), (bool) $s->get('study_export.dicomdir'), (bool) $s->get('study_export.viewer'));
        }

        return new self(self::PORTAL, (string) $s->get('archive.recompress'), (bool) $s->get('archive.make_dicomdir'), ArchiveViewer::needsBrowser());
    }

    /** Сжимать ли снимки (формат известен). */
    public function compress(): bool
    {
        return RecompressFormat::codec($this->recompress) !== null;
    }

    /** Кодек сжатия (j2k | jpegls | rle). */
    public function codec(): string
    {
        return RecompressFormat::codec($this->recompress) ?? 'j2k';
    }

    /** Есть ли всё для подготовки по профилю (просмотрщик — его программы); нет — PermanentFailure. Скачивание проверяет заранее, чтобы не качать зря. */
    public function assertTools(): void
    {
        if ($this->viewer) {
            ArchiveViewer::assertReady();
        }
    }

    /** Подпись для «Скачиваний». */
    public static function label(string $id): string
    {
        return $id === self::EXPORT ? Yii::t('medadmin', 'выгрузка для описания') : Yii::t('medadmin', 'кабинет пациента');
    }
}
