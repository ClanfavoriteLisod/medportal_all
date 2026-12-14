<?php

declare(strict_types=1);

namespace common\components\hold;

use common\components\pacs\NameTranslit;
use common\models\Patient;
use common\models\StudyHold;
use common\models\StudyHoldSheet;
use Medportal\GoogleSheets\ServiceAccount;
use Medportal\GoogleSheets\SheetException;
use Medportal\GoogleSheets\SheetReader;
use Yii;

/**
 * Таблица врачей Google Sheets → ожидания разрешения (spec/STUDY-HOLD.md, раздел 6): строка по MOID пациента, проверка ФИО (фамилия
 * и первая буква имени), галочка → разрешение (`allowed_via = sheet`). Таблицу читает только пока есть задачи на шаге «Ожидание
 * разрешения» (run(); иначе к Google ни одного запроса). Галочку сняли у разрешённого — отметка unchecked_at (только пока таблица читается).
 * Итог чтения (время, ошибка, сколько строк) — в study_hold_sheet: страница «Ожидают разрешения» и backend.
 */
final class StudyHoldSheetCheck
{
    /** Настроено ли чтение: адрес, ключ, колонки MOID и галочки. */
    public static function configured(): bool
    {
        $s = Yii::$app->settings;

        return trim((string) $s->get('study_hold.sheet_url')) !== '' && trim((string) $s->get('study_hold.sheet_key')) !== ''
            && trim((string) $s->get('study_hold.col_moid')) !== '' && trim((string) $s->get('study_hold.col_ok')) !== '';
    }

    /**
     * Проход воркера: есть ждущие задачи — прочитать таблицу и разобрать; нет — ничего (таблицу не трогаем).
     *
     * @return array{read:bool, rows:int, allowed:int, mismatch:int, unchecked:int, error:?string}
     */
    public static function run(): array
    {
        $none = ['read' => false, 'rows' => 0, 'allowed' => 0, 'mismatch' => 0, 'unchecked' => 0, 'error' => null];
        if (!\common\modules\ModuleRegistry::isEnabled('study_hold') || !self::configured() || !StudyHoldActions::anyWaitingStep()) {
            return $none;
        }
        try {
            $sheet = self::read();
        } catch (SheetException $e) {
            StudyHoldSheet::saveRead(false, $e->getMessage(), 0);

            return ['read' => true, 'error' => $e->getMessage()] + $none;
        }
        $r = self::apply($sheet['rows']);
        StudyHoldSheet::saveRead(true, null, count($sheet['rows']));

        return ['read' => true, 'rows' => count($sheet['rows']), 'error' => null] + $r;
    }

    /**
     * Прочитать таблицу по настройкам.
     *
     * @return array{header: array<int,mixed>, columns: array<string,string>, rows: array<int,array<string,mixed>>}
     */
    public static function read(): array
    {
        $s = Yii::$app->settings;
        $cols = ['moid' => trim((string) $s->get('study_hold.col_moid')), 'ok' => trim((string) $s->get('study_hold.col_ok'))];
        if (trim((string) $s->get('study_hold.col_name')) !== '') {
            $cols['name'] = trim((string) $s->get('study_hold.col_name'));
        }
        $reader = new SheetReader(ServiceAccount::fromJson((string) $s->get('study_hold.sheet_key')), (string) $s->get('study_hold.sheet_url'));

        return $reader->read(trim((string) $s->get('study_hold.sheet_name')), max(1, (int) $s->get('study_hold.sheet_header_row')), $cols);
    }

    /**
     * Строки таблицы → ожидания. Отдельно от чтения — проверяется без Google.
     *
     * @param array<int,array<string,mixed>> $rows номер строки => [moid, ok, name?]
     * @return array{allowed:int, mismatch:int, unchecked:int}
     */
    public static function apply(array $rows): array
    {
        $byMoid = [];
        foreach ($rows as $n => $row) {
            $m = self::moid($row['moid'] ?? null);
            if ($m !== '') {
                $byMoid[$m][] = ['n' => (int) $n, 'ok' => SheetReader::checked($row['ok'] ?? null), 'name' => trim((string) ($row['name'] ?? ''))];
            }
        }
        $now = time();
        $out = ['allowed' => 0, 'mismatch' => 0, 'unchecked' => 0];
        $recent = StudyHold::find()->where(['allowed_at' => null, 'cancelled_at' => null])
            ->orWhere(['and', ['allowed_via' => StudyHold::VIA_SHEET, 'unchecked_at' => null], ['>=', 'allowed_at', $now - StudyHoldView::RECENT_DAYS * 86400]])->all();
        $patients = Patient::find()->where(['id' => array_unique(array_map(static fn (StudyHold $h): int => (int) $h->patient_id, $recent))])->with('cards')->indexBy('id')->all();
        foreach ($recent as $h) {
            $p = $patients[(int) $h->patient_id] ?? null;
            if ($p === null) {
                continue;
            }
            $found = [];
            foreach (array_unique(array_merge([(string) $p->moid], array_map(static fn ($c): string => (string) $c->moid, $p->cards))) as $m) {
                array_push($found, ...($byMoid[self::moid($m)] ?? []));
            }
            if ($h->allowed_at !== null) { // разрешено галочкой: сняли — только отметка
                if ($found !== [] && !in_array(true, array_column($found, 'ok'), true)) {
                    $h->updateAttributes(['unchecked_at' => $now, 'sheet_checked' => 0]);
                    $out['unchecked']++;
                }
                continue;
            }
            if ($found === []) {
                $h->updateAttributes(['sheet_row' => null, 'sheet_checked' => null, 'sheet_mismatch' => null, 'sheet_seen_at' => null]);
                continue;
            }
            usort($found, static fn (array $a, array $b): int => [(int) !$a['ok'], $a['n']] <=> [(int) !$b['ok'], $b['n']]); // сначала строка с галочкой
            $row = $found[0];
            $mismatch = $row['name'] !== '' && !self::sameName($row['name'], (string) $p->fullname) ? mb_substr($row['name'], 0, 255) : null;
            $h->updateAttributes(['sheet_row' => $row['n'], 'sheet_checked' => $row['ok'] ? 1 : 0, 'sheet_mismatch' => $mismatch, 'sheet_seen_at' => $now]);
            if ($mismatch !== null) {
                $out['mismatch']++;
                continue;
            }
            if ($row['ok']) {
                try {
                    StudyHoldActions::allow($p, (string) $h->study_iuid, StudyHold::VIA_SHEET, null, 'строка ' . $row['n']);
                    $out['allowed']++;
                } catch (\common\components\action\ActionException $e) {
                    // уже разрешено параллельно (кнопкой) — ничего
                }
            }
        }

        return $out;
    }

    /**
     * Строка таблицы того же человека: фамилия совпадает (кириллица/латиница, ru/uk написания), и если в таблице есть имя или инициал —
     * совпадает его первая буква. ФИО пациента пустое — не проверяем.
     */
    public static function sameName(string $sheet, string $patient): bool
    {
        $a = self::words($sheet);
        $b = self::words($patient);
        if ($b === []) {
            return true;
        }
        if ($a === [] || array_intersect(NameTranslit::variants($a[0]), NameTranslit::variants($b[0])) === []) {
            return false;
        }
        if (!isset($a[1]) || !isset($b[1])) {
            return true;
        }
        $first = static fn (string $w): array => array_unique(array_map(static fn (string $v): string => substr($v, 0, 1), NameTranslit::variants(mb_substr($w, 0, 1))));

        return array_intersect($first($a[1]), $first($b[1])) !== [];
    }

    /** «Чепка О.В.» → [чепка, о, в]. @return string[] */
    private static function words(string $s): array
    {
        $s = mb_strtolower(str_replace(['’', 'ʼ', "'", '`'], '', $s));

        return array_values(array_filter(preg_split('/[^\p{L}-]+/u', $s) ?: [], static fn ($w): bool => $w !== ''));
    }

    /** MOID без пробелов, ведущих нулей и регистра: «0113415» = «113415». */
    private static function moid(mixed $v): string
    {
        $s = strtoupper(preg_replace('/\s+/', '', is_float($v) ? (string) (int) $v : (string) $v) ?? '');

        return ltrim($s, '0') === '' ? $s : (ctype_digit($s) ? ltrim($s, '0') : $s);
    }
}
