<?php

namespace App\Services\LeadDashboard;

use RuntimeException;
use ZipArchive;

/**
 * Reads the first sheet of an .xlsx or a .csv into rows of cells, and writes a one-sheet .xlsx.
 * Small on purpose (no spreadsheet package in this project): no formulas evaluated, no styles read.
 */
class Spreadsheet
{
    /** @return array<int, array<int, string|float|null>> rows of cells, 0-indexed columns */
    public static function read(string $path, string $extension): array
    {
        return match (strtolower($extension)) {
            'xlsx' => self::readXlsx($path),
            'csv', 'txt' => self::readCsv($path),
            default => throw new RuntimeException('Upload an .xlsx or .csv file.'),
        };
    }

    public static function readCsv(string $path): array
    {
        $handle = fopen($path, 'r');
        if (! $handle) {
            throw new RuntimeException('Could not open the file.');
        }
        $first = fgets($handle) ?: '';
        rewind($handle);
        // Excel in some locales saves CSV with semicolons
        $delimiter = substr_count($first, ';') > substr_count($first, ',') ? ';' : ',';
        $rows = [];
        while (($row = fgetcsv($handle, 0, $delimiter, '"', '')) !== false) {
            if ($rows === [] && isset($row[0])) {
                $row[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $row[0]);
            }
            $rows[] = array_map(fn ($v) => $v === null ? null : self::utf8((string) $v), $row);
        }
        fclose($handle);

        return $rows;
    }

    private static function utf8(string $value): string
    {
        return mb_check_encoding($value, 'UTF-8') ? $value : mb_convert_encoding($value, 'UTF-8', 'Windows-1252');
    }

    public static function readXlsx(string $path): array
    {
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) {
            throw new RuntimeException('This is not a valid Excel (.xlsx) file.');
        }

        try {
            $shared = [];
            if (($xml = $zip->getFromName('xl/sharedStrings.xml')) !== false) {
                $doc = self::xml($xml);
                foreach ($doc->si as $si) {
                    $text = '';
                    if (isset($si->t)) {
                        $text = (string) $si->t;
                    }
                    foreach ($si->r as $run) {
                        $text .= (string) $run->t;
                    }
                    $shared[] = $text;
                }
            }

            $sheetPath = self::firstSheetPath($zip);
            $sheetXml = $zip->getFromName($sheetPath);
            if ($sheetXml === false) {
                throw new RuntimeException('The Excel file has no worksheet.');
            }
            $sheet = self::xml($sheetXml);

            $rows = [];
            foreach ($sheet->sheetData->row as $row) {
                $cells = [];
                $next = 0;
                foreach ($row->c as $c) {
                    $ref = (string) $c['r'];
                    $col = $ref !== '' ? self::columnIndex($ref) : $next;
                    $next = $col + 1;
                    $type = (string) $c['t'];
                    $raw = isset($c->v) ? (string) $c->v : null;
                    $cells[$col] = match ($type) {
                        's' => $raw === null ? null : ($shared[(int) $raw] ?? null),
                        'inlineStr' => isset($c->is) ? trim((string) $c->is->t . implode('', array_map(fn ($r) => (string) $r->t, iterator_to_array($c->is->r ?? [], false)))) : null,
                        'b' => $raw === null ? null : ($raw === '1' ? 'TRUE' : 'FALSE'),
                        'str', 'e' => $raw,
                        default => $raw === null || $raw === '' ? null : (is_numeric($raw) ? (float) $raw : $raw),
                    };
                }
                if ($cells) {
                    $filled = array_replace(array_fill(0, max(array_keys($cells)) + 1, null), $cells);
                    $rows[((int) $row['r'] ?: count($rows) + 1) - 1] = $filled;
                }
            }
            ksort($rows);

            return array_values($rows);
        } finally {
            $zip->close();
        }
    }

    private static function xml(string $xml): \SimpleXMLElement
    {
        $doc = simplexml_load_string($xml, \SimpleXMLElement::class, LIBXML_NONET | LIBXML_COMPACT);
        if ($doc === false) {
            throw new RuntimeException('The Excel file could not be read.');
        }

        return $doc;
    }

    private static function firstSheetPath(ZipArchive $zip): string
    {
        $workbook = $zip->getFromName('xl/workbook.xml');
        $rels = $zip->getFromName('xl/_rels/workbook.xml.rels');
        if ($workbook !== false && $rels !== false) {
            $wb = self::xml($workbook);
            $wb->registerXPathNamespace('m', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
            $first = $wb->xpath('//m:sheets/m:sheet')[0] ?? null;
            if ($first) {
                $rid = (string) $first->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];
                foreach (self::xml($rels)->Relationship as $rel) {
                    if ((string) $rel['Id'] === $rid) {
                        $target = ltrim((string) $rel['Target'], '/');

                        return str_starts_with($target, 'xl/') ? $target : 'xl/' . $target;
                    }
                }
            }
        }

        return 'xl/worksheets/sheet1.xml';
    }

    /** "C12" → 2 */
    private static function columnIndex(string $ref): int
    {
        $letters = preg_replace('/\d+/', '', strtoupper($ref));
        $index = 0;
        foreach (str_split($letters) as $letter) {
            $index = $index * 26 + (ord($letter) - 64);
        }

        return $index - 1;
    }

    private static function columnLetter(int $index): string
    {
        $letters = '';
        for ($n = $index + 1; $n > 0; $n = intdiv($n - 1, 26)) {
            $letters = chr(65 + (($n - 1) % 26)) . $letters;
        }

        return $letters;
    }

    /**
     * A one-sheet .xlsx: bold header row, frozen, filterable. Values: strings, numbers, or
     * DateTimeInterface (written as real Excel dates).
     *
     * @param  array<int, string>  $headers
     * @param  iterable<array<int, mixed>>  $rows
     */
    public static function writeXlsx(string $path, array $headers, iterable $rows, string $sheetName = 'Leads'): void
    {
        $esc = fn ($v) => htmlspecialchars((string) $v, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $cell = function (int $col, int $row, $value, bool $header = false) use ($esc) {
            $ref = self::columnLetter($col) . $row;
            if ($value === null || $value === '') {
                return '';
            }
            if ($value instanceof \DateTimeInterface) {
                $serial = ($value->getTimestamp() + $value->getOffset()) / 86400 + 25569;
                $hasTime = $value->format('H:i:s') !== '00:00:00';

                return '<c r="' . $ref . '" s="' . ($hasTime ? 3 : 2) . '"><v>' . ($hasTime ? round($serial, 6) : floor($serial)) . '</v></c>';
            }
            if (! $header && (is_int($value) || is_float($value))) {
                return '<c r="' . $ref . '"><v>' . $value . '</v></c>';
            }
            // Inline text is never evaluated as a formula; drop characters XML does not allow
            $text = preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}]/u', '', (string) $value);

            return '<c r="' . $ref . '" t="inlineStr"' . ($header ? ' s="1"' : '') . '><is><t xml:space="preserve">' . $esc($text) . '</t></is></c>';
        };

        $sheet = fopen('php://temp', 'w+');
        $lastCol = self::columnLetter(max(count($headers) - 1, 0));
        fwrite($sheet, '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
            . '<cols>' . implode('', array_map(fn ($i) => '<col min="' . ($i + 1) . '" max="' . ($i + 1) . '" width="22" customWidth="1"/>', array_keys($headers))) . '</cols>'
            . '<sheetData>');
        fwrite($sheet, '<row r="1">' . implode('', array_map(fn ($h, $i) => $cell($i, 1, $h, true), $headers, array_keys($headers))) . '</row>');
        $r = 1;
        foreach ($rows as $row) {
            $r++;
            $xml = '';
            foreach (array_values($row) as $i => $value) {
                $xml .= $cell($i, $r, $value);
            }
            fwrite($sheet, '<row r="' . $r . '">' . $xml . '</row>');
        }
        fwrite($sheet, '</sheetData><autoFilter ref="A1:' . $lastCol . max($r, 1) . '"/></worksheet>');
        rewind($sheet);

        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Could not create the Excel file.');
        }
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/></Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="' . $esc(mb_substr($sheetName, 0, 31)) . '" sheetId="1" r:id="rId1"/></sheets><definedNames><definedName name="_xlnm._FilterDatabase" localSheetId="0" hidden="1">\'' . $esc(mb_substr($sheetName, 0, 31)) . '\'!$A$1:$' . $lastCol . '$' . max($r, 1) . '</definedName></definedNames></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>');
        $zip->addFromString('xl/styles.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><numFmts count="2"><numFmt numFmtId="164" formatCode="dd/mm/yyyy"/><numFmt numFmtId="165" formatCode="dd/mm/yyyy hh:mm"/></numFmts><fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts><fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills><borders count="1"><border/></borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs><cellXfs count="4"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/><xf numFmtId="164" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/><xf numFmtId="165" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/></cellXfs></styleSheet>');
        $zip->addFromString('xl/worksheets/sheet1.xml', stream_get_contents($sheet));
        fclose($sheet);
        $zip->close();
    }
}
