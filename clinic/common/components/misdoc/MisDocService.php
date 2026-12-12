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
        $layout = self::applyTemplate($src->layout((int) $doc['version_id']), MisdocTemplate::findOne(['branch_id' => (int) $branch->id, 'template_id' => (int) $doc['template_id']]));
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

    /** Ручное «Взять» разрешено для документа (misdoc.manual_take: любой / только по правилам автозабора; неподтверждённые — misdoc.manual_take_unapproved). */
    public static function canTakeManually(int $branchId, array $meta): bool
    {
        if (!empty($meta['forbidden'])) {
            return false;
        }
        if (!self::approved($meta) && !(bool) Yii::$app->settings->get('misdoc.manual_take_unapproved')) {
            return false;
        }
        if ((string) Yii::$app->settings->get('misdoc.manual_take') !== 'rules') {
            return true;
        }
        $r = MisdocRule::first(MisdocRule::TAKE, $branchId, $meta);

        return $r !== null && $r->action === 'yes';
    }

    /** Документ подтверждён в МИС (статус «затверджений», не закрыт). */
    public static function approved(array $meta): bool
    {
        return ($meta['status'] ?? '') === 'APR' && empty($meta['forbidden']);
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
     * Имя файла документа у нас — по шаблону настройки misdoc.file_name: {title} название (шаблон МИС), {date} дата документа (ДД.ММ.ГГГГ),
     * {doc_id} № документа в МИС, {patient} ФИО пациента, {patient_id} ИД пациента в МИС (PatientID), {card} № карты в МИС (номер истории),
     * {taken} дата взятия. Пусто после подстановки — «Документ <№>».
     */
    public static function docFileName(?Patient $patient, array $m, int $docId, int $branchId = 0): string
    {
        $misPt = (string) ($m['patient'] ?? '');
        $card = $misPt !== '' && $branchId > 0 ? (string) (PatientMisCard::find()->select('mis_moid')->where(['branch_id' => $branchId, 'mis_pt_id' => $misPt])->scalar() ?: '') : '';
        $tpl = trim((string) (Yii::$app->settings->get('misdoc.file_name') ?? '')) ?: '{title} {date}';
        $date = ($t = strtotime((string) ($m['date'] ?? ''))) !== false && ($m['date'] ?? '') !== '' ? date('d.m.Y', $t) : '';
        $name = strtr($tpl, ['{title}' => (string) ($m['title'] ?? ''), '{date}' => $date, '{doc_id}' => (string) $docId,
            '{patient}' => (string) ($patient?->fullname ?? ''), '{taken}' => date('d.m.Y'), '{patient_id}' => $misPt, '{card}' => $card]);
        $name = trim((string) preg_replace(['#[\x00-\x1F\x7F\\\\/:*?"<>|]+#u', '/\s{2,}/u'], [' ', ' '], $name), " .-_\t");
        $name = mb_substr($name !== '' ? $name : 'Документ ' . $docId, 0, 150);

        return $name . '.pdf';
    }

    /**
     * Взять документ МИС в карточку пациента: только запись (файла нет — собирается при открытии и публикации, spec/MIS-DOCS.md, раздел 10).
     * $userId = null — автоматически (воркер).
     *
     * @throws \RuntimeException
     */
    public static function take(Branch $branch, Patient $patient, int $docId, ?string $misPatient, ?string $type, ?string $date, ?int $userId): PatientDocument
    {
        $item = self::item((int) $branch->id, $docId);
        if ($item->state === MisdocItem::TAKEN && ($d = self::activeDoc($item)) !== null) {
            throw new \RuntimeException(Yii::t('medadmin', 'Этот документ МИС уже в карточке: {file}.', ['file' => $d->filename]));
        }
        $m = MisDocSources::for($branch)->meta([$docId])[$docId] ?? null;
        if ($m === null || ($misPatient !== null && ($m['patient'] ?? null) !== null && (string) $m['patient'] !== $misPatient)) {
            throw new \RuntimeException(Yii::t('medadmin', 'Документ МИС не найден у этого пациента.'));
        }
        $type = $type !== null && $type !== '' ? $type : self::typeFor((int) $branch->id, (int) $m['template_id']);
        $date = $date !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) ? $date : (substr((string) ($m['date'] ?? ''), 0, 10) ?: date('Y-m-d'));
        $doc = (new DocumentService())->createExternal($patient, ['doc_type' => $type, 'doc_date' => $date, 'comment' => mb_substr((string) $m['title'], 0, 300)],
            self::docFileName($patient, $m, $docId, (int) $branch->id), (int) ($userId ?? 0), ['source' => 'mis', 'source_ref' => $branch->id . ':' . $docId]);
        self::fill($item, $m);
        $item->patient_id = (int) $patient->id;
        $item->state = MisdocItem::TAKEN;
        $item->document_id = (int) $doc->id;
        $item->taken_by = $userId === null ? 'auto' : 'user';
        $item->published_by = null;
        $item->hidden_reason = null;
        $item->hidden_info = null;
        $item->hidden_at = null;
        $item->removed_at = null;
        $item->removed_by = null;
        $item->src_hash = null;
        $item->error = null;
        $item->save(false);
        MisdocLog::add((int) $branch->id, 'take', ($userId === null ? 'автоматически' : 'сотрудником') . ': ' . $m['title'] . ' → ' . $doc->filename, $item, $userId);
        if ($userId === null) {
            self::applyPublish($branch, $item, $m);
        }

        return $doc;
    }

    /**
     * PDF документа «как на почту» для открытия и публикации (кеш misdoc.cache_minutes). $fresh — собрать заново (изменён в МИС).
     *
     * @return array{0: string, 1: string, 2: string} PDF, имя файла, отпечаток источника
     */
    public static function pdf(Branch $branch, MisdocItem $item, bool $fresh = false): array
    {
        $key = $branch->id . ':' . MisDocCache::gen((int) $branch->id) . ':pdf:' . (int) $item->mis_doc_id;
        $build = static function () use ($branch, $item): array {
            $r = self::render($branch, (int) $item->mis_doc_id);
            $patient = $item->patient_id !== null ? Patient::findOne((int) $item->patient_id) : null;

            return [$r['pdf'], self::docFileName($patient, ['patient' => $r['meta']['patient'] ?? $item->mis_patient] + $r['meta'], (int) $item->mis_doc_id, (int) $item->branch_id), $r['hash']];
        };
        if ($fresh) {
            $v = $build();
            MisDocCache::set($key, $v);

            return $v;
        }

        return MisDocCache::get($key, $build);
    }

    /**
     * Документ изменился в МИС (событие журнала): учёт обновляется; опубликованный — собирается заново и, если изменился, новая версия
     * пациенту (тихо). Неопубликованный не собирается (файла нет). Затем — публикация по событию (applyPublish).
     *
     * @return bool опубликованный документ заменён
     */
    public static function refresh(Branch $branch, MisdocItem $item, array $meta): bool
    {
        $doc = self::activeDoc($item);
        if ($doc === null) {
            return false;
        }
        self::fill($item, $meta);
        $changed = false;
        if ((bool) $doc->published) {
            [, $name, $hash] = self::pdf($branch, $item, true);
            if ($hash !== $item->src_hash) {
                $err = (new DocumentService())->newExternalVersion($doc, $name, 0);
                $changed = true;
                MisdocLog::add((int) $branch->id, 'update', $item->title . ' — изменён в МИС: пациенту новая версия' . ($err !== null ? ' (облако: ' . $err . ')' : ''), $item);
            }
            $item->src_hash = $hash;
        } else {
            $item->src_hash = null;
        }
        $item->error = null;
        $item->save(false);
        self::applyPublish($branch, $item, $meta);

        return $changed;
    }

    /**
     * Удалён или закрыт в МИС: наш документ → «удалён из МИС» (облачная копия — сразу), запись остаётся.
     *
     * @param string $why deleted | forbidden
     */
    public static function removeFromMis(MisdocItem $item, string $why): void
    {
        $doc = self::activeDoc($item);
        if ($doc !== null) {
            (new DocumentService())->delete($doc, 0);
            foreach (PatientDocumentVersion::find()->where(['document_id' => $doc->id])->all() as $v) {
                @unlink(DocumentFiles::localPath($v, $doc)); // взятые до 2026-12-08 — с файлом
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
                ? ' — документ «' . $doc->filename . '» удалён из карточки' : ' — в карточку не брался'), $item);
        }
    }

    /**
     * Публикация по событию МИС (spec/MIS-DOCS.md, раздел 10):
     * снято подтверждение — публикация снимается (опубликованное сотрудником — по misdoc.unapprove_hide_manual), пометка «скрыт: снято подтверждение»;
     * снова подтверждён — по misdoc.reapprove (сразу / после новой отправки); взятые автоматически — по правилам публикации, правила только включают.
     */
    public static function applyPublish(Branch $branch, MisdocItem $item, array $meta): void
    {
        $doc = self::activeDoc($item);
        if ($doc === null) {
            return;
        }
        if (!self::approved($meta)) {
            if ((bool) $doc->published && ($item->published_by !== 'user' || (bool) Yii::$app->settings->get('misdoc.unapprove_hide_manual'))) {
                (new DocumentService())->setPublished($doc, false);
                $item->hidden_reason = 'unapproved';
                $item->hidden_info = self::lastEvent($branch, (int) $item->mis_doc_id);
                $item->hidden_at = time();
                $item->save(false);
                MisdocLog::add((int) $branch->id, 'hide', $item->title . ' — в МИС снято подтверждение' . ($item->hidden_info !== null ? ' (' . $item->hidden_info . ')' : '') . ': публикация снята', $item);
            }

            return;
        }
        if ($item->hidden_reason === 'unapproved') {
            if ((string) Yii::$app->settings->get('misdoc.reapprove') === 'send' && (int) $item->sent_seen_at <= (int) $item->hidden_at) {
                return; // ждём новую отправку на почту
            }
            $by = $item->published_by;
            $item->hidden_reason = null;
            $item->hidden_info = null;
            $item->hidden_at = null;
            $item->save(false);
            if ($by === 'user') {
                self::publish($branch, $item, $doc, 'user', 'снова подтверждён в МИС; публиковал сотрудник');

                return;
            }
        }
        if ((bool) $doc->published || $item->hidden_reason === 'staff' || ($item->taken_by !== 'auto' && $item->published_by !== 'auto')) {
            return; // правила только включают публикацию; скрытое сотрудником и взятое сотрудником — не трогаются
        }
        $rule = MisdocRule::first(MisdocRule::PUBLISH, (int) $branch->id, $meta);
        $want = match ($rule?->action) {
            'show' => true,
            'mis' => MisDocSources::for($branch)->layout((int) ($meta['version_id'] ?? 0))->sendAfterApproved !== false,
            default => false,
        };
        if ($want) {
            if ($item->hidden_reason === 'no_rule') {
                $item->hidden_reason = null;
                $item->hidden_info = null;
                $item->save(false);
            }
            self::publish($branch, $item, $doc, 'auto', 'правило «' . ($rule->title ?: '№ ' . $rule->id) . '»');

            return;
        }
        // не публикуется по правилам — пометка в карточке почему (проверяется снова при каждом событии МИС)
        $info = match (true) {
            $rule === null => 'none',
            $rule->action === 'mis' => 'mis:' . ($rule->title ?: '№ ' . $rule->id),
            default => 'hide:' . ($rule->title ?: '№ ' . $rule->id),
        };
        if ($item->hidden_reason !== 'no_rule' || $item->hidden_info !== $info) {
            $item->hidden_reason = 'no_rule';
            $item->hidden_info = mb_substr($info, 0, 255);
            $item->save(false);
        }
    }

    private static function publish(Branch $branch, MisdocItem $item, PatientDocument $doc, string $by, string $why): void
    {
        $patient = Patient::findOne((int) $doc->patient_id);
        if ($patient !== null && ($blocked = \common\components\cabinet\CabinetAuto::blockedState($patient)) !== null) {
            MisdocLog::add((int) $branch->id, 'hide', $item->title . ' — не опубликован: ' . ($blocked === 'refused' ? 'пациент против портала' : 'кабинет пациента удалён'), $item);

            return;
        }
        if ($by === 'auto' && ($patient?->cabinet === null || !$patient->cabinet->isActive())) {
            // автоматически — только пациенту с кабинетом на портале (кабинет сам не создаётся); проверяется снова при следующем событии МИС
            if ($item->hidden_reason !== 'no_cabinet') {
                $item->hidden_reason = 'no_cabinet';
                $item->save(false);
                MisdocLog::add((int) $branch->id, 'hide', $item->title . ' — не опубликован автоматически: у пациента нет кабинета на портале', $item);
            }

            return;
        }
        $item->published_by = $by; // до публикации: от него зависит, уведомлять ли пациента (MisSource::notifyChannels)
        if ($item->hidden_reason === 'no_cabinet') {
            $item->hidden_reason = null;
        }
        $item->save(false);
        (new DocumentService())->setPublished($doc, true);
        $doc->refresh();
        if ($patient !== null && $by !== 'auto') {
            \common\components\cabinet\CabinetAuto::onPublish($patient, 0);
        }
        $cloud = $doc->cloudCurrent() || \common\models\PortalServer::current() === null ? '' : ' (файл в облако не выгружен — «Опубликовать» в карточке повторит)';
        MisdocLog::add((int) $branch->id, 'publish', $item->title . ' (' . $why . ')' . $cloud, $item);
    }

    /** «дата, кто» последнего события документа в истории МИС (снятие подтверждения); МИС не ответила — null. */
    private static function lastEvent(Branch $branch, int $docId): ?string
    {
        try {
            $h = MisDocSources::for($branch)->history($docId);
        } catch (\Throwable $e) {
            return null;
        }
        $last = end($h);
        if ($last === false) {
            return null;
        }
        $at = $last['at'] !== '' && ($t = strtotime($last['at'])) !== false ? date('d.m.Y H:i', $t) : $last['at'];

        return mb_substr(trim($at . ($last['user'] !== '' ? ', ' . $last['user'] : ''), ', '), 0, 255) ?: null;
    }

    /**
     * Переименовать взятые документы по текущему шаблону misdoc.file_name (после смены настройки). Опубликованным — новое имя и на портале.
     *
     * @return int сколько переименовано
     */
    public static function renameFiles(): int
    {
        $n = 0;
        foreach (MisdocItem::find()->where(['state' => MisdocItem::TAKEN])->each(100) as $item) {
            $doc = self::activeDoc($item);
            if ($doc === null) {
                continue;
            }
            $name = \common\components\document\DocumentFile::cleanName(self::docFileName(Patient::findOne((int) $doc->patient_id),
                ['title' => $item->title, 'date' => $item->doc_date, 'patient' => $item->mis_patient], (int) $item->mis_doc_id, (int) $item->branch_id), 'pdf');
            if ($name === $doc->filename) {
                continue;
            }
            $doc->filename = $name;
            $doc->updated_at = time();
            $doc->save(false);
            \common\models\PatientDocumentVersion::updateAll(['filename' => $name], ['document_id' => $doc->id, 'version' => $doc->version]);
            if ((bool) $doc->published) {
                try {
                    \common\components\sync\PortalPublisher::document($doc); // только новое имя порталу, без уведомлений
                } catch (\Throwable $e) {
                    Yii::warning('misdoc rename ' . $doc->uid . ': ' . $e->getMessage(), 'misdoc');
                }
            }
            $n++;
        }

        return $n;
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

    /** Переопределения шаблона в модуле (MisdocTemplate; по умолчанию — «как в МИС») поверх оформления из МИС. */
    public static function applyTemplate(DocLayout $l, ?MisdocTemplate $t): DocLayout
    {
        if ($t === null) {
            return $l;
        }
        foreach (['header', 'footer'] as $k) {
            $mode = (string) $t->{$k . '_mode'};
            if ($mode === 'none') {
                $l->{$k} = null;
            } elseif ($mode === 'part' && (int) $t->{$k . '_id'} > 0) {
                $l->{$k} = (int) $t->{$k . '_id'};
            }
        }
        if ($t->page_numbers === 'on' || $t->page_numbers === 'off') {
            $l->pageNumbers = $t->page_numbers === 'on';
        }
        if ($t->first_page === 'on' || $t->first_page === 'off') {
            $l->firstPage = $t->first_page === 'on';
        }

        return $l;
    }
}
