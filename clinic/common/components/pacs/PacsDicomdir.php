<?php

declare(strict_types=1);

namespace common\components\pacs;

use common\components\mis\CharsetFix;
use Medportal\Pacs\Models\PacsServer;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;
use Yii;
use Medportal\Pacs\PyDicom;
use Medportal\Pacs\PermanentFailure;

/**
 * DICOMDIR для шага задачи dicom.dicomdir (кадры браузерного просмотрщика — шаг dicom.viewer, ArchiveViewer).
 */
final class PacsDicomdir
{
    /** DICOMDIR средствами Python (dicomtools dicomdir), ссылки в нём относительные к папке задания. @return string журнал */
    public function make(string $jobDir): string
    {
        $root = PacsServer::projectRoot();
        $python = PyDicom::python((string) Yii::$app->settings->get('pacs.python_path'), $root);
        $argv = PyDicom::commandDicomdir($python, $jobDir . '/' . PacsDownload::DICOM_SUBDIR, $jobDir . '/DICOMDIR');
        $log = '$ ' . implode(' ', array_map('escapeshellarg', $argv)) . "\n";
        $p = new Process($argv, PyDicom::sourceDir($root), ['PYTHONPATH' => PyDicom::sourceDir($root), 'PYTHONUNBUFFERED' => '1'], null, 900);
        try {
            $p->run();
        } catch (ProcessTimedOutException $e) {
            throw new PermanentFailure('Создание DICOMDIR не уложилось в 900 с.');
        }
        $sum = PyDicom::summarize($p->getOutput());
        if (!$p->isSuccessful() || $sum['result'] === null || !is_file($jobDir . '/DICOMDIR') || filesize($jobDir . '/DICOMDIR') === 0) {
            throw new PermanentFailure('Не удалось создать DICOMDIR (код ' . $p->getExitCode() . '): ' . mb_strimwidth((string) ($sum['error'] ?? trim($p->getErrorOutput())), 0, 300, '…'));
        }
        $r = $sum['result'];
        $log .= sprintf("DICOMDIR (Python): пациентов %d, исследований %d, серий %d, файлов %d, пропущено %d\n", (int) $r['patients'], (int) $r['studies'], (int) $r['series'], (int) $r['files'], (int) $r['skipped']);

        return $log;
    }
}
