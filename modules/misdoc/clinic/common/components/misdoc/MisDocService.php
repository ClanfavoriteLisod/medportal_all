<?php

declare(strict_types=1);

namespace common\components\misdoc;

use common\components\document\DocumentFiles;
use common\components\document\DocumentService;
use common\components\i18n\Tr;
use common\models\Branch;
use common\models\MisdocItem;
use common\models\MisdocLog;
use common\models\MisdocRule;
use common\models\MisdocTemplate;
use common\models\Patient;
use common\models\PatientDocument;
use common\models\PatientDocumentVersion;
use common\models\PatientMisCard;
use Yii;

/**
 * Документы из МИС (spec/MIS-DOCS.md): сборка PDF «как на почту», взять в карточку, обновить при изменении в МИС, убрать при удалении/закрытии в МИС,
 * публикация по правилам. МИС только читается; колонтитулы и настройки — всегда из МИС (кеш MisDocCache).
 */
final class MisDocService
{
    /**
     * PDF документа МИС «как на почту».
     *
     * @return array{pdf: string, meta: array, layout: DocLayout, hash: string, warnings: string[]}
     */
    public static function render(Branch $branch, int $docId, ?string $misPatient = null): array
    {
        $src = MisDocSources::for($branch);
        $doc = $src->document($docId, $misPatient);
        if ($doc === null) {
            throw new \RuntimeException(Yii::t('medadmin', 'Документ МИС не найден у этого пациента.'));
        }
        $layout = $src->layout((int) $doc['version_id'])->apply(MisdocTemplate::findOne(['branch_id' => (int) $branch->id, 'template_id' => (int) $doc['template_id']]));
        $warnings = [];
        [$doc['html'], $pname] = self::presentation((string) $doc['html'], $layout->presentation);
        if ($layout->presentation !== null && $pname !== $layout->presentation) {
            $warnings[] = 'представления для отправки «' . $layout->presentation . '» в документе нет — взято «' . $pname . '»';
        }
        $doc['html'] = self::nodeImages((string) $doc['html'], $src, $warnings);
        $doc['html'] = MisDocMedia::images($doc['html'], $warnings);
        $parts = [];
        foreach (['header', 'footer'] as $k) {
            $parts[$k] = null;
            if ($layout->{$k} !== null) {
                $parts[$k] = $src->part($k, (int) $layout->{$k});
                if ($parts[$k] === null) {
                    $warnings[] = ($k === 'header' ? 'шапки' : 'подвала') . ' № ' . $layout->{$k} . ' (' . ($layout->{$k . 'Name'} ?: 'выбран у нас') . ') нет в МИС — документ без ' . ($k === 'header' ? 'шапки' : 'подвала');
                }
            }
        }
        foreach (MisDocPdf::missingFonts($doc['html'] . $parts['header'] . $parts['footer']) as $f) {
            $warnings[] = 'нет шрифта «' . $f . '» — заменён';
        }
        $hash = hash('sha256', $doc['html'] . "\0" . serialize($layout) . "\0" . $parts['header'] . "\0" . $parts['footer']);

        $pdf = null;
        if ((string) Yii::$app->settings->get('misdoc.pdf_engine') === 'chrome') {
            $bin = MisDocChrome::binary();
            if ($bin === null) {
                $warnings[] = 'Chromium не найден — PDF создан dompdf (настройка «Чем создавать PDF»)';
            } else {
                try {
                    $pdf = MisDocChrome::render($doc['html'], $layout, $parts['header'], $parts['footer'], $bin);
                } catch (\Throwable $e) {
                    Yii::warning('misdoc chrome: ' . $e->getMessage(), 'misdoc');
                    $warnings[] = 'Chromium: ' . $e->getMessage() . ' — PDF создан dompdf';
                }
            }
        }
        $hash = $pdf !== null ? hash('sha256', $hash . ':chrome') : $hash; // другой движок — другой PDF (src_hash — 64 знака)

        return ['pdf' => $pdf ?? MisDocPdf::render($doc['html'], $layout, $parts['header'], $parts['footer']), 'meta' => $doc, 'layout' => $layout, 'hash' => $hash, 'warnings' => $warnings];
    }

    /** Картинки узлов шаблона (`src="DefaultImages\\Template472\\DefaultDTNodeImage318532.jpg"`) — из МИС, data:. */
    public static function nodeImages(string $html, MisDocSource $src, array &$warnings): string
    {
        return (string) preg_replace_callback('#(\bsrc\s*=\s*")([^"]*DefaultDTNodeImage(\d+)\.\w+)"#i', static function ($m) use ($src, &$warnings) {
            $uri = $src->nodeImage((int) $m[3]);
            if ($uri === null) {
                $warnings[] = 'картинки узла шаблона № ' . $m[3] . ' в МИС нет';

                return $m[0];
            }

            return $m[1] . $uri . '"';
        }, $html);
    }

    /**
     * Документ с несколькими представлениями МИС хранит так: `<presentations><presentation name="Основне представлення" is-technical="0">HTML (экранирован)</presentation>…</presentations>`.
     * Берётся представление для отправки (по имени), иначе основное (первое не техническое).
     *
     * @return array{0: string, 1: string} HTML и имя взятого представления ('' — представлений нет)
     */
    public static function presentation(string $html, ?string $want): array
    {
        if (!preg_match('#^\s*<presentations\b#i', $html)
            || !preg_match_all('#<presentation\b([^>]*)>(.*?)</presentation>#is', $html, $m, PREG_SET_ORDER)) {
            return [$html, ''];
        }
        $list = [];
        foreach ($m as $p) {
            $name = preg_match('/\bname\s*=\s*"([^"]*)"/i', $p[1], $nm) ? html_entity_decode($nm[1], ENT_QUOTES | ENT_XML1, 'UTF-8') : '';
            $tech = preg_match('/\bis-technical\s*=\s*"1"/i', $p[1]) === 1;
            $list[] = [$name, $tech, html_entity_decode($p[2], ENT_QUOTES | ENT_XML1 | ENT_HTML5, 'UTF-8')];
        }
        foreach ($list as [$name, , $body]) {
            if ($want !== null && mb_strtolower(trim($name)) === mb_strtolower(trim($want))) {
                return [$body, $name];
            }
        }
        foreach ($list as [$name, $tech, $body]) {
            if (!$tech) {
                return [$body, $name];
            }
        }

        return [$list[0][2], $list[0][0]];
    }

    /** Наш пациент по ключу пациента МИС подразделения. */
    public static function patientFor(int $branchId, ?string $misPatient): ?Patient
    {
        if ($misPatient === null || $misPatient === '') {
            return null;
        }
        $card = PatientMisCard::find()->where(['branch_id' => $branchId, 'mis_pt_id' => $misPatient])->one();
        if ($card === null) {
            return null;
        }
        $p = Patient::findOne((int) $card->patient_id);
        while ($p !== null && $p->merged_into_id !== null) {
            $p = Patient::findOne((int) $p->merged_into_id);
        }

        return $p;
    }

    /** Ручное «Взять» разрешено для документа (настройка misdoc.manual_take: любой / только по правилам автозабора). */
    public static function canTakeManually(int $branchId, array $meta): bool
    {
        if (!empty($meta['forbidden'])) {
            return false;
        }
        if ((string) Yii::$app->settings->get('misdoc.manual_take') !== 'rules') {
            return true;
        }
        $r = MisdocRule::first(MisdocRule::TAKE, $branchId, $meta);

        return $r !== null && $r->action === 'yes';
    }

    /** Тип документа у нас: переопределение шаблона → «Другое» → первый тип списка. */
    public static function typeFor(int $branchId, int $templateId): string
    {
        $types = PatientDocument::typeLabels();
        $t = MisdocTemplate::findOne(['branch_id' => $branchId, 'template_id' => $templateId]);
        if ($t !== null && $t->doc_type !== null && isset($types[$t->doc_type])) {
            return $t->doc_type;
        }

        return isset($types['other']) ? 'other' : (string) array_key_first($types);
    }

    /**
     * Взять документ МИС в карточку пациента. $userId = null — автоматически (воркер).
     *
     * @throws \RuntimeException
     */
    public static function take(Branch $branch, Patient $patient, int $docId, ?string $misPatient, ?string $type, ?string $date, ?int $userId): PatientDocument
    {
        $item = self::item((int) $branch->id, $docId);
        if ($item->state === MisdocItem::TAKEN && ($d = self::activeDoc($item)) !== null) {
            throw new \RuntimeException(Yii::t('medadmin', 'Этот документ МИС уже в карточке: {file}.', ['file' => $d->filename]));
        }
        $r = self::render($branch, $docId, $misPatient);
        $m = $r['meta'];
        $type = $type !== null && $type !== '' ? $type : self::typeFor((int) $branch->id, (int) $m['template_id']);
        $date = $date !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) ? $date : (substr((string) ($m['date'] ?? ''), 0, 10) ?: date('Y-m-d'));
        $tmp = tempnam(sys_get_temp_dir(), 'misdoc');
        file_put_contents($tmp, $r['pdf']);
        try {
            $doc = (new DocumentService())->create($patient, ['doc_type' => $type, 'doc_date' => $date, 'comment' => mb_substr((string) $m['title'], 0, 300)], $tmp,
                MisDocPdf::fileName((string) $patient->fullname, (string) $m['title'], $docId), (int) ($userId ?? 0), false,
                ['source' => 'mis', 'mis_ref' => $branch->id . ':' . $docId]);
        } finally {
            @unlink($tmp);
        }
        self::fill($item, $m);
        $item->patient_id = (int) $patient->id;
        $item->state = MisdocItem::TAKEN;
        $item->document_id = (int) $doc->id;
        $item->taken_by = $userId === null ? 'auto' : 'user';
        $item->src_hash = $r['hash'];
        $item->error = null;
        $item->save(false);
        MisdocLog::add((int) $branch->id, 'take', ($userId === null ? 'автоматически' : 'сотрудником') . ': ' . $m['title'] . ' → ' . $doc->filename
            . ($r['warnings'] !== [] ? '; ' . implode('; ', $r['warnings']) : ''), $item, $userId);
        if ($userId === null) {
            self::applyPublish($branch, $item, $m, $r['layout']);
        }

        return $doc;
    }

    /** Документ изменён в МИС: собрать заново и тихо заменить файл (опубликованный — переопубликуется новой версией). @return bool заменён */
    public static function refresh(Branch $branch, MisdocItem $item, array $meta): bool
    {
        $doc = self::activeDoc($item);
        if ($doc === null) {
            return false;
        }
        $r = self::render($branch, (int) $item->mis_doc_id);
        self::fill($item, $r['meta']);
        $changed = $r['hash'] !== $item->src_hash;
        if ($changed) {
            $tmp = tempnam(sys_get_temp_dir(), 'misdoc');
            file_put_contents($tmp, $r['pdf']);
            try {
                (new DocumentService())->replace($doc, $tmp, MisDocPdf::fileName((string) (Patient::findOne((int) $doc->patient_id)?->fullname ?? ''), (string) $r['meta']['title'], (int) $item->mis_doc_id), 0);
            } finally {
                @unlink($tmp);
            }
            $item->src_hash = $r['hash'];
            MisdocLog::add((int) $branch->id, 'update', $r['meta']['title'] . ' — новая версия файла' . ((bool) $doc->published ? ', пациенту — новая версия' : '')
                . ($r['warnings'] !== [] ? '; ' . implode('; ', $r['warnings']) : ''), $item);
        }
        $item->error = null;
        $item->save(false);
        if ($item->taken_by === 'auto') {
            self::applyPublish($branch, $item, $r['meta'], $r['layout']);
        }

        return $changed;
    }

    /**
     * Удалён или закрыт в МИС: наш документ → «удалён из МИС», файлы сразу убираются из хранилища и с сервера, запись остаётся.
     *
     * @param string $why deleted | forbidden
     */
    public static function removeFromMis(MisdocItem $item, string $why): void
    {
        $doc = self::activeDoc($item);
        if ($doc !== null) {
            (new DocumentService())->delete($doc, 0);
            foreach (PatientDocumentVersion::find()->where(['document_id' => $doc->id])->all() as $v) {
                @unlink(DocumentFiles::localPath($v, $doc));
            }
            $doc->refresh();
            $doc->files_purged_at = time();
            $doc->save(false);
            \common\models\PatientEvent::document((int) $doc->patient_id, (int) $doc->id, 'delete', $why === 'forbidden' ? Tr::src('документ закрыт в МИС — удалён из карточки') : Tr::src('документ удалён в МИС — удалён из карточки'));
        }
        $was = $item->state;
        $item->state = MisdocItem::DELETED;
        $item->forbidden = $why === 'forbidden' ? 1 : $item->forbidden;
        $item->save(false);
        if ($doc !== null || $was !== MisdocItem::DELETED) {
            MisdocLog::add((int) $item->branch_id, $why === 'forbidden' ? 'forbidden' : 'deleted', $item->title . ($doc !== null
                ? ' — документ «' . $doc->filename . '» удалён из карточки, файлы убраны из хранилища и с сервера' : ' — в карточку не брался'), $item);
        }
    }

    /** Публикация по правилам (для взятых автоматически): первое подходящее правило публикации; нет правила — скрыт. */
    public static function applyPublish(Branch $branch, MisdocItem $item, array $meta, DocLayout $layout): void
    {
        $doc = self::activeDoc($item);
        if ($doc === null) {
            return;
        }
        $rule = MisdocRule::first(MisdocRule::PUBLISH, (int) $branch->id, $meta);
        $want = match ($rule?->action) {
            'show' => true,
            'mis' => $layout->sendAfterApproved !== false && ($meta['status'] ?? '') === 'APR',
            default => false,
        };
        if ($want === (bool) $doc->published) {
            return;
        }
        $patient = Patient::findOne((int) $doc->patient_id);
        if ($want && $patient !== null && ($blocked = \common\components\cabinet\CabinetAuto::blockedState($patient)) !== null) {
            MisdocLog::add((int) $branch->id, 'hide', $item->title . ' — не опубликован: ' . ($blocked === 'refused' ? 'пациент против портала' : 'кабинет пациента удалён'), $item);

            return;
        }
        (new DocumentService())->setPublished($doc, $want);
        if ($want && $patient !== null) {
            \common\components\cabinet\CabinetAuto::onPublish($patient, 0);
        }
        MisdocLog::add((int) $branch->id, $want ? 'publish' : 'hide', $item->title . ($rule !== null ? ' (правило «' . ($rule->title ?: '№ ' . $rule->id) . '»)' : ' (нет правила публикации)'), $item);
    }

    public static function item(int $branchId, int $docId): MisdocItem
    {
        return MisdocItem::findOne(['branch_id' => $branchId, 'mis_doc_id' => $docId])
            ?? new MisdocItem(['branch_id' => $branchId, 'mis_doc_id' => $docId, 'state' => MisdocItem::NEW]);
    }

    public static function activeDoc(MisdocItem $item): ?PatientDocument
    {
        if ($item->document_id === null) {
            return null;
        }
        $d = PatientDocument::findOne((int) $item->document_id);

        return $d !== null && $d->deleted_at === null ? $d : null;
    }

    public static function fill(MisdocItem $item, array $m): void
    {
        $item->mis_patient = $m['patient'] ?? $item->mis_patient;
        $item->template_id = (int) ($m['template_id'] ?? 0) ?: null;
        $item->version_id = (int) ($m['version_id'] ?? 0) ?: null;
        $item->title = mb_substr((string) ($m['title'] ?? ''), 0, 255);
        $item->kind = mb_substr((string) ($m['kind'] ?? ''), 0, 16);
        $item->status = mb_substr((string) ($m['status'] ?? ''), 0, 16);
        $item->forbidden = !empty($m['forbidden']) ? 1 : 0;
        $item->doc_date = $m['date'] ?? null;
    }
}
