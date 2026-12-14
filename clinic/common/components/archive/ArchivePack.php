<?php

declare(strict_types=1);

namespace common\components\archive;

use common\components\i18n\Tr;
use common\components\pacs\ArchiveNamer;
use common\components\pacs\ArchivePacker;
use common\components\pacs\PacsDownload;
use common\components\pacs\PermanentFailure;
use common\components\pacs\SevenZip;
use common\models\PacsServer;
use common\models\PatientStudyApproval;
use common\models\StudyArchive;
use Yii;

/**
 * Упаковка папки исследования в защищённый ZIP (ТЗ Ар-1…Ар-4) для шага задачи archive.pack: содержимое (DICOM, DICOMDIR, VIEWER.html …) →
 * <каталог архивов>/<имя>.zip с паролем архива (6–8 цифр), проверка `7z t`, после успеха папка исследования удаляется. Команда в журнале без пароля.
 */
final class ArchivePack
{
    /**
     * Упаковать папку исследования (DICOM, DICOMDIR, VIEWER.html …) в <каталог архивов>/<имя>.zip с паролем архива, проверить и удалить папку.
     * Папка — study_<n> задачи. Архив после успеха — «готов» (не сохраняется
     * здесь только ход: его пишет $onProgress). Сбой — исключение (PermanentFailure — не повторять); неполный архив удаляет вызывающий по $file.
     *
     * @param array<string,mixed> $study данные исследования для имени архива (studyInfo)
     * @param callable(int):void $onProgress процент упаковки
     * @param string|null $file сюда — путь создаваемого архива (чтобы вызывающий убрал неполный при сбое)
     * @return string журнал
     */
    public function pack(StudyArchive $a, string $srcDir, array $study, callable $onProgress, ?string &$file = null): string
    {
        $settings = Yii::$app->settings;
        $bin = SevenZip::binary((string) $settings->get('archive.7z_path'))
            ?? throw new PermanentFailure('Не найден 7-Zip (7zz, 7z или 7za): установите пакет 7zip (apt install 7zip или p7zip-full) либо укажите путь в настройке archive.7z_path.');
        $password = $a->plainPassword() ?? throw new PermanentFailure('У архива нет пароля.');
        $enc = (string) $settings->get('archive.encryption') === 'zipcrypto' ? 'zipcrypto' : 'aes256';
        $level = (int) $settings->get('archive.compression_level');
        $threads = (int) $settings->get('archive.threads');
        $template = (string) $settings->get('archive.name_template');
        $timeout = max(60, 60 * (int) $settings->get('archive.timeout_min'));

        $dir = PacsServer::archiveDir();
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new PermanentFailure("Не удалось создать каталог архивов $dir: проверьте путь и права.");
        }
        if ($a->name === null || $a->name === '') {
            $a->name = $this->uniqueName($study, $dir, $template);
            $a->save(false);
        }
        $file = $dir . '/' . $a->name . '.zip';
        $packer = new ArchivePacker($bin, $timeout);
        StudyArchive::updateAll(['progress' => 0], ['id' => $a->id]);
        $log = $packer->pack($srcDir, $file, $password, $enc, $level, $threads, $onProgress);
        $log .= (bool) $settings->get('archive.verify') ? $packer->verify($file, $password) : "Проверка архива отключена (archive.verify).\n";

        if (!StudyArchive::find()->where(['id' => $a->id])->exists()) { // публикацию отменили, пока шла упаковка: запись убрана, результат не нужен
            throw new PermanentFailure(Tr::src('Публикация отменена: архив не нужен.'));
        }
        $a->progress = 100;
        $a->path = $file;
        $a->size = (int) filesize($file);
        $a->encryption = $enc;
        $a->status = StudyArchive::READY;
        $a->error = null;
        \common\components\files\Dirs::remove($srcDir); // как прежний delTree: скачанные файлы больше не нужны
        $log .= 'Папка исследования удалена: ' . $srcDir . "\n";

        return $log;
    }

    /** Данные исследования для имени: из PACS, а если он недоступен — снимок решения администратора. @return array<string,mixed> */
    public function studyInfo(int $serverId, string $iuid, ?int $patientId): array
    {
        try {
            $s = ($srv = PacsServer::findOne($serverId)) !== null ? PacsDownload::study($iuid, $srv) : null;
            if ($s !== null) {
                return $s;
            }
        } catch (\Throwable $e) {
            Yii::warning('PACS недоступен при выборе имени архива: ' . $e->getMessage(), 'pacs');
        }
        $snap = $patientId ? PatientStudyApproval::findOne(['patient_id' => $patientId, 'study_iuid' => $iuid]) : null;

        return $snap === null ? [] : ['mods_in_study' => $snap->modality, 'study_datetime' => $snap->study_datetime, 'study_desc' => $snap->description];
    }

    private function uniqueName(array $study, string $dir, string $template): string
    {
        for ($i = 0; $i < 10; $i++) {
            $name = ArchiveNamer::name($study, null, $template);
            if (!is_file($dir . '/' . $name . '.zip') && !StudyArchive::find()->where(['name' => $name])->exists()) {
                return $name;
            }
        }
        throw new \RuntimeException('Не удалось подобрать уникальное имя архива.');
    }
}
