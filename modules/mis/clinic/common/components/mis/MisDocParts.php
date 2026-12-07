<?php

namespace common\components\mis;

use common\models\Branch;
use common\models\MisDocLayout;
use common\models\MisDocPart;
use Yii;

/**
 * Шапки и подвалы документов МИС (spec/MIS-DOCS.md): МИС не хранит, какие шапка и подвал у документа, поэтому все шапки и подвалы
 * загружаются к нам (mis_doc_part), а какие подставлять — выбирается у нас: по умолчанию для подразделения и по шаблону документа
 * (mis_doc_layout), при «Взять» — вручную. МИС только читается.
 */
final class MisDocParts
{
    /**
     * Загрузить из МИС подразделения все шапки, подвалы и список шаблонов документов. Убранные в МИС шапки и подвалы удаляются.
     *
     * @return array{header:int,footer:int,templates:int}
     */
    public static function sync(Branch $branch): array
    {
        $q = (new MisImportService())->queryFor($branch);
        try {
            $q('SET TEXTSIZE 2147483647', []); // FreeTDS иначе обрезает большие поля (64 КБ)
        } catch (\Throwable $e) {
        }
        $now = time();
        $out = ['header' => 0, 'footer' => 0, 'templates' => 0];
        foreach ([MisDocPart::HEADER => 'Header', MisDocPart::FOOTER => 'Footer'] as $kind => $table) {
            $seen = [];
            foreach ($q('SELECT * FROM dbo.Document' . $table . ' WITH (NOLOCK)', []) as $r) {
                $row = self::pick($r, $table);
                if ($row['id'] <= 0) {
                    continue;
                }
                $part = MisDocPart::findOne(['branch_id' => (int) $branch->id, 'kind' => $kind, 'mis_id' => $row['id']])
                    ?? new MisDocPart(['branch_id' => (int) $branch->id, 'kind' => $kind, 'mis_id' => $row['id']]);
                $part->name = mb_substr($row['name'] !== '' ? $row['name'] : '№ ' . $row['id'], 0, 255);
                $part->html = $row['bin'] !== '' ? MisDocuments::unpackPart($row['bin']) : '';
                $part->mis_dlc = $row['dlc'];
                $part->synced_at = $now;
                $part->save(false);
                $seen[] = $row['id'];
                $out[$kind]++;
            }
            MisDocPart::deleteAll(['and', ['branch_id' => (int) $branch->id, 'kind' => $kind], ['not in', 'mis_id', $seen ?: [0]]]);
        }
        $col = MisDocuments::tplColumn($q, $branch);
        if ($col !== null) {
            foreach ($q('SELECT DocumentTemplateID AS id, [' . $col . '] AS name FROM dbo.DocumentTemplate WITH (NOLOCK)', []) as $r) {
                $r = array_change_key_case($r, CASE_LOWER);
                $id = (int) ($r['id'] ?? 0);
                if ($id <= 0) {
                    continue;
                }
                $l = MisDocLayout::findOne(['branch_id' => (int) $branch->id, 'template_id' => $id]) ?? new MisDocLayout(['branch_id' => (int) $branch->id, 'template_id' => $id]);
                $l->template_name = mb_substr(trim(MisDocProbe::toUtf8((string) ($r['name'] ?? ''))), 0, 255);
                $l->updated_at = $l->updated_at ?: $now;
                $l->save(false);
                $out['templates']++;
            }
        }

        return $out;
    }

    /**
     * Строка dbo.DocumentHeader/Footer → ИД, название, архив HTML, дата изменения (поля ищутся по окончанию имени: …ID, …Name, …HTMLArchived, …DLC).
     *
     * @return array{id:int,name:string,bin:string,dlc:?string}
     */
    public static function pick(array $r, string $table): array
    {
        $out = ['id' => 0, 'name' => '', 'bin' => '', 'dlc' => null];
        foreach ($r as $k => $v) {
            $lk = strtolower((string) $k);
            if (is_resource($v)) {
                $v = stream_get_contents($v);
            }
            if ($lk === strtolower('Document' . $table . 'ID') || ($lk === 'id' && $out['id'] === 0)) {
                $out['id'] = (int) $v;
            } elseif (str_ends_with($lk, 'htmlarchived')) {
                $out['bin'] = is_string($v) ? $v : '';
            } elseif (str_ends_with($lk, 'name') && $out['name'] === '') {
                $out['name'] = trim(MisDocProbe::toUtf8((string) $v));
            } elseif (str_ends_with($lk, 'dlc')) {
                $out['dlc'] = $v === null ? null : mb_substr((string) $v, 0, 32);
            }
        }

        return $out;
    }

    /** @return array<int,string> ИД в МИС => название (шапки или подвалы подразделения) */
    public static function options(int $branchId, string $kind): array
    {
        return MisDocPart::find()->select(['name', 'mis_id'])->where(['branch_id' => $branchId, 'kind' => $kind])->orderBy(['name' => SORT_ASC, 'mis_id' => SORT_ASC])->indexBy('mis_id')->column();
    }

    /** @var array<int, array<int, array>> подразделение => выборы по шаблонам */
    private static array $layouts = [];

    /** Сбросить запомненные выборы (после сохранения). */
    public static function reset(): void
    {
        self::$layouts = [];
    }

    /**
     * Какие шапку и подвал подставлять в документ шаблона (0 — без).
     *
     * @return array{0:int,1:int}
     */
    public static function chosen(int $branchId, ?int $templateId): array
    {
        // все выборы подразделения — одним запросом на запрос веб-сервера (список документов спрашивает по каждой строке)
        self::$layouts[$branchId] ??= MisDocLayout::find()->select(['template_id', 'header_id', 'footer_id'])->where(['branch_id' => $branchId])
            ->andWhere(['or', ['template_id' => 0], ['not', ['header_id' => null]], ['not', ['footer_id' => null]]])->indexBy('template_id')->asArray()->all();
        $rows = self::$layouts[$branchId];
        $def = $rows[0] ?? [];
        $tpl = $templateId ? ($rows[(int) $templateId] ?? []) : [];

        return [(int) ($tpl['header_id'] ?? $def['header_id'] ?? 0), (int) ($tpl['footer_id'] ?? $def['footer_id'] ?? 0)];
    }

    /** HTML шапки или подвала (загруженной из МИС); нет или 0 — ''. */
    public static function html(int $branchId, string $kind, int $misId): string
    {
        if ($misId <= 0) {
            return '';
        }

        return (string) MisDocPart::find()->select('html')->where(['branch_id' => $branchId, 'kind' => $kind, 'mis_id' => $misId])->scalar();
    }

    /** Когда загружались последний раз; null — ни разу. */
    public static function syncedAt(int $branchId): ?int
    {
        $t = MisDocPart::find()->where(['branch_id' => $branchId])->max('synced_at');

        return $t ? (int) $t : null;
    }
}
