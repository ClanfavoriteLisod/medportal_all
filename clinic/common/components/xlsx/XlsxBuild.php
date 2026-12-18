<?php

namespace common\components\xlsx;

/**
 * Файл Excel (.xlsx) из таблиц: лист на таблицу, первая строка — заголовок (жирный, закреплён, с фильтром), значения — текстом.
 * Без библиотек и расширения zip: zip собирается здесь (deflate — zlib, она есть в PHP всегда).
 *
 *   XlsxBuild::make(['Лист' => ['header' => [...], 'rows' => [[...], ...], 'widths' => [...]]])
 */
final class XlsxBuild
{
    /**
     * @param array<string, array{header:string[], rows:array[], widths?:int[]}> $sheets название листа => таблица
     */
    public static function make(array $sheets): string
    {
        $files = [];
        $names = [];
        $i = 0;
        foreach ($sheets as $name => $sheet) {
            $i++;
            $names[$i] = self::sheetName((string) $name, $names);
            $files["xl/worksheets/sheet$i.xml"] = self::sheet($sheet['header'], $sheet['rows'], $sheet['widths'] ?? []);
        }
        $overrides = '';
        $sheetsXml = '';
        $rels = '';
        foreach ($names as $n => $name) {
            $overrides .= '<Override PartName="/xl/worksheets/sheet' . $n . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
            $sheetsXml .= '<sheet name="' . self::esc($name) . '" sheetId="' . $n . '" r:id="rId' . $n . '"/>';
            $rels .= '<Relationship Id="rId' . $n . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $n . '.xml"/>';
        }
        $styles = count($names) + 1;
        $defined = '';
        foreach ($names as $n => $name) {
            $cols = count(array_values($sheets)[$n - 1]['header']);
            $defined .= '<definedName name="_xlnm._FilterDatabase" localSheetId="' . ($n - 1) . '" hidden="1">\'' . self::esc(str_replace("'", "''", $name)) . '\'!$A$1:$' . self::col($cols) . '$' . (count(array_values($sheets)[$n - 1]['rows']) + 1) . '</definedName>';
        }
        $files = [
            '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
                . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/>'
                . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
                . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>' . $overrides . '</Types>',
            '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>',
            'xl/workbook.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
                . '<sheets>' . $sheetsXml . '</sheets><definedNames>' . $defined . '</definedNames></workbook>',
            'xl/_rels/workbook.xml.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . $rels
                . '<Relationship Id="rId' . $styles . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>',
            'xl/styles.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
                . '<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts>'
                . '<fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FFE8EEF4"/></patternFill></fill></fills>'
                . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
                . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
                . '<cellXfs count="2"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1"/></cellXfs>'
                . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>',
        ] + $files;

        return self::zip($files);
    }

    private static function sheet(array $header, array $rows, array $widths): string
    {
        $cols = '';
        foreach ($header as $c => $h) {
            $w = $widths[$c] ?? max(10, min(50, mb_strlen((string) $h) + 2));
            $cols .= '<col min="' . ($c + 1) . '" max="' . ($c + 1) . '" width="' . (int) $w . '" customWidth="1"/>';
        }
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
            . '<cols>' . $cols . '</cols><sheetData>' . self::row(1, $header, 1);
        foreach (array_values($rows) as $n => $r) {
            $xml .= self::row($n + 2, array_values($r), 0);
        }

        return $xml . '</sheetData><autoFilter ref="A1:' . self::col(max(1, count($header))) . (count($rows) + 1) . '"/></worksheet>';
    }

    private static function row(int $n, array $cells, int $style): string
    {
        $xml = '<row r="' . $n . '">';
        foreach ($cells as $c => $v) {
            if ($v === null || $v === '') {
                continue;
            }
            $ref = self::col($c + 1) . $n;
            $s = $style ? ' s="' . $style . '"' : '';
            $xml .= is_int($v)
                ? '<c r="' . $ref . '"' . $s . '><v>' . $v . '</v></c>'
                : '<c r="' . $ref . '"' . $s . ' t="inlineStr"><is><t xml:space="preserve">' . self::esc((string) $v) . '</t></is></c>';
        }

        return $xml . '</row>';
    }

    /** Номер столбца → буквы (1 → A, 27 → AA). */
    private static function col(int $n): string
    {
        $s = '';
        for (; $n > 0; $n = intdiv($n - 1, 26)) {
            $s = chr(65 + ($n - 1) % 26) . $s;
        }

        return $s;
    }

    /** Текст для XML: без управляющих символов (Excel не откроет файл с ними). */
    private static function esc(string $s): string
    {
        $s = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', mb_scrub($s, 'UTF-8'));

        return htmlspecialchars(mb_substr($s, 0, 32000), ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    /** Имя листа Excel: до 31 знака, без []:*?/\ и без повторов. */
    private static function sheetName(string $name, array $used): string
    {
        $name = mb_substr(trim((string) preg_replace('/[\[\]:*?\/\\\\]/u', ' ', $name)) ?: 'Лист', 0, 31);
        for ($base = $name, $k = 2; in_array($name, $used, true); $k++) {
            $name = mb_substr($base, 0, 28) . ' ' . $k;
        }

        return $name;
    }

    /** @param array<string,string> $files путь в архиве => содержимое */
    private static function zip(array $files): string
    {
        $out = '';
        $dir = '';
        foreach ($files as $path => $data) {
            $crc = crc32($data);
            $packed = (string) gzdeflate($data, 6);
            $head = pack('vvvvvVVVvv', 20, 0x0800, 8, 0, 0x21, $crc, strlen($packed), strlen($data), strlen($path), 0);
            $dir .= "PK\x01\x02" . pack('vvvvvvVVVvvvvvVV', 20, 20, 0x0800, 8, 0, 0x21, $crc, strlen($packed), strlen($data), strlen($path), 0, 0, 0, 0, 0, strlen($out)) . $path;
            $out .= "PK\x03\x04" . $head . $path . $packed;
        }

        return $out . $dir . "PK\x05\x06" . pack('vvvvVVv', 0, 0, count($files), count($files), strlen($dir), strlen($out), 0);
    }
}
