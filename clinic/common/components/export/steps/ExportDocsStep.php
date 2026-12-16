<?php

declare(strict_types=1);

namespace common\components\export\steps;

use Medportal\Documents\ActionException;
use Medportal\Documents\FileFetch;
use Medportal\Documents\Models\Document;
use Medportal\Tasks;
use common\models\StudyExportDocument;
use Yii;

/**
 * Шаг «Документы» выгрузки для описания (spec/DOCUMENTS.md, раздел 5а): кладёт отмеченные документы в папку `docs/` задачи —
 * документ из карточки (с сервера клиники или из облака), документ МИС не из карточки (собирается из МИС), свой файл выгрузки (уже лежит
 * в папке задачи). Архив берёт папку целиком. Документ из карточки удалили или документа больше нет в МИС — пропускается (строка в журнале
 * шага); облако или МИС не отвечает — повтор.
 */
final class ExportDocsStep implements Tasks\Step
{
    public function title(): string
    {
        return Yii::t('medadmin', 'Документы');
    }

    public function queue(): string
    {
        return 'archive';
    }

    public function run(Tasks\StepContext $ctx): void
    {
        $e = ExportStepSupport::export($ctx);
        $dir = $ctx->taskDir() . '/docs';
        Tasks\Files::remove($dir);
        Tasks\Files::ensure($dir);
        $rows = $e->documents;
        $n = 0;
        foreach ($rows as $i => $row) {
            $ctx->assertNotCancelled();
            $to = $dir . '/' . $row->name;
            if ($row->mis_doc_id !== null) {
                try {
                    $pdf = \Medportal\Mis\Document\Actions::exportPdf((int) $row->mis_branch_id, (int) $row->mis_doc_id);
                } catch (\Throwable $ex) {
                    throw new Tasks\StepRetry($row->name . ': МИС не отвечает — ' . $ex->getMessage(), 300);
                }
                if ($pdf === null) {
                    $ctx->log('Документа «' . $row->name . "» больше нет в МИС — пропущен.\n");
                    continue;
                }
                if (@file_put_contents($to, $pdf) === false) {
                    throw new Tasks\StepFailed('Не удалось положить документ «' . $row->name . '» в папку задачи.');
                }
            } elseif ($row->document_id === null) {
                if ($row->path === null || !is_file((string) $row->path) || !@copy((string) $row->path, $to)) {
                    throw new Tasks\StepFailed('Нет своего файла выгрузки «' . $row->name . '» в папке задачи: закажите выгрузку заново.');
                }
            } else {
                $doc = Document::alive()->andWhere(['id' => (int) $row->document_id])->with('current')->one();
                if ($doc === null) {
                    $ctx->log('Документ «' . $row->name . "» удалён из карточки — пропущен.\n");
                    continue;
                }
                try {
                    [$tmp] = FileFetch::toTemp($doc);
                } catch (ActionException $ex) {
                    throw new Tasks\StepRetry($row->name . ': ' . $ex->getMessage(), 300);
                }
                $ok = @rename($tmp, $to) || (@copy($tmp, $to) && @unlink($tmp));
                if (!$ok) {
                    @unlink($tmp);
                    throw new Tasks\StepFailed('Не удалось положить документ «' . $row->name . '» в папку задачи.');
                }
            }
            $n++;
            $ctx->progress($i + 1, count($rows));
        }
        $ctx->log(sprintf("Документов для врача: %d.\n", $n));
        $ctx->set('docs', $n > 0 ? $dir : null);
    }

    /** Имя файла в архиве, уникальное среди уже занятых: «Заключение от 01.12.2026.pdf», «… (2).pdf». */
    public static function uniqueName(string $name, array $taken): string
    {
        $base = pathinfo($name, PATHINFO_FILENAME);
        $ext = pathinfo($name, PATHINFO_EXTENSION);
        $out = $name;
        for ($k = 2; in_array(mb_strtolower($out), $taken, true); $k++) {
            $out = $base . ' (' . $k . ')' . ($ext !== '' ? '.' . $ext : '');
        }

        return $out;
    }
}
