<?php

namespace App\Services\LeadDashboard;

use App\Models\LeadDashboard;
use App\Models\LeadDashboardLead;
use App\Models\LeadDashboardUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use RuntimeException;
use ZipArchive;

/**
 * The leads as a Word document (.docx) to read, print or send on: a landscape page with the dashboard's name, the
 * dates and filters, a summary (leads, MQL, SQL, converted, follow-ups) and the lead list with the sheet's main
 * columns. Written as plain Office XML, like Spreadsheet::writeXlsx. Very long lists stop at MAX_ROWS (Excel has all).
 */
class LeadWordExport
{
    public const MAX_ROWS = 1000;

    /** [field, heading, width in twentieths of a point]: fits a landscape A4 page with 1.27 cm margins */
    private const COLUMNS = [
        ['lead_date', 'Date', 1000],
        ['name', 'Name', 1650],
        ['phone', 'Phone', 1450],
        ['email', 'Email ID', 2000],
        ['lead_source', 'Lead Source', 1250],
        ['service_interest', 'Interested in', 1350],
        ['quality', 'MQL', 1100],
        ['sql_status', 'SQL', 1000],
        ['converted', 'Converted', 1050],
        ['assigned_to', 'Assigned To', 1300],
        ['comments', 'Comments', 2248],
    ];

    /** $filters: the export's query (LeadFilters::KEYS), for the line saying what is in the file */
    public static function write(string $path, LeadDashboard $dashboard, Builder $query, array $filters = []): void
    {
        $total = (clone $query)->reorder()->count();
        $sums = (clone $query)->reorder()->toBase()->selectRaw("sum(case when quality = 'qualified' then 1 else 0 end) as mql, sum(case when sql_status = 'qualified' then 1 else 0 end) as sqls, sum(case when converted = 'yes' then 1 else 0 end) as won, sum(case when followup_required = 'yes' then 1 else 0 end) as followup")->first();
        $rate = fn ($n) => $total ? ' (' . round($n / $total * 100) . '%)' : '';

        $body = self::p($dashboard->name . ' – Leads', ['bold' => true, 'size' => 32, 'after' => 60])
            . self::p(self::scope($dashboard, $filters), ['size' => 20, 'color' => '5A6A85', 'after' => 40])
            . self::p('Downloaded ' . now()->format('j M Y, g:i a') . ' · USEO Lead Tracker', ['size' => 16, 'color' => '7C8FAC', 'after' => 240]);

        // Summary: one row of figures
        $summary = [
            ['Leads', number_format($total)],
            ['MQL Qualified', (int) $sums->mql . $rate((int) $sums->mql)],
            ['SQL Qualified', (int) $sums->sqls . $rate((int) $sums->sqls)],
            ['Converted', (int) $sums->won . $rate((int) $sums->won)],
            ['Followup Required', (int) $sums->followup],
        ];
        $w = (int) floor(array_sum(array_column(self::COLUMNS, 2)) / count($summary));
        $body .= self::table(array_fill(0, count($summary), $w),
            self::row(array_map(fn ($s) => self::cell($s[0], $w, ['size' => 16, 'color' => '7C8FAC', 'fill' => 'F6F8FB']), $summary))
            . self::row(array_map(fn ($s) => self::cell($s[1], $w, ['size' => 26, 'bold' => true, 'fill' => 'F6F8FB']), $summary)));
        $body .= self::p('', ['after' => 200]);

        // The lead list
        $widths = array_column(self::COLUMNS, 2);
        $rows = self::row(array_map(fn ($c) => self::cell($c[1], $c[2], ['bold' => true, 'size' => 16, 'color' => 'FFFFFF', 'fill' => '2A3547']), self::COLUMNS), true);
        $n = 0;
        foreach ((clone $query)->with('owner')->limit(self::MAX_ROWS)->lazy(500) as $lead) {
            $n++;
            $rows .= self::row(array_map(fn ($c) => self::cell(self::value($lead, $c[0]), $c[2], ['size' => 16, 'fill' => $n % 2 ? null : 'F8FAFD']), self::COLUMNS));
        }
        if ($n === 0) {
            $body .= self::p('No leads match these dates and filters.', ['color' => '7C8FAC']);
        } else {
            $body .= self::table($widths, $rows);
            if ($total > $n) {
                $body .= self::p('Showing the first ' . number_format($n) . ' of ' . number_format($total) . ' leads. Download Excel for all of them.', ['size' => 16, 'color' => '7C8FAC', 'before' => 120]);
            }
        }

        $document = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>' . $body
            . '<w:sectPr><w:pgSz w:w="16838" w:h="11906" w:orient="landscape"/><w:pgMar w:top="720" w:right="720" w:bottom="720" w:left="720" w:header="360" w:footer="360" w:gutter="0"/></w:sectPr>'
            . '</w:body></w:document>';

        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Could not create the Word file.');
        }
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/><Override PartName="/word/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.styles+xml"/></Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>');
        $zip->addFromString('word/_rels/document.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>');
        $zip->addFromString('word/styles.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:styles xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:docDefaults><w:rPrDefault><w:rPr><w:rFonts w:ascii="Calibri" w:hAnsi="Calibri" w:eastAsia="Calibri" w:cs="Arial"/><w:sz w:val="20"/><w:szCs w:val="20"/><w:color w:val="2A3547"/></w:rPr></w:rPrDefault><w:pPrDefault><w:pPr><w:spacing w:after="0" w:line="240" w:lineRule="auto"/></w:pPr></w:pPrDefault></w:docDefaults><w:style w:type="paragraph" w:default="1" w:styleId="Normal"><w:name w:val="Normal"/></w:style></w:styles>');
        $zip->addFromString('word/document.xml', $document);
        $zip->close();
    }

    /** "1 Nov – 17 Nov 2026 · Channel: Google Ads · Sales person: Sara" */
    private static function scope(LeadDashboard $dashboard, array $filters): string
    {
        $from = LeadDateRange::date($filters['from'] ?? null);
        $to = LeadDateRange::date($filters['to'] ?? null);
        $parts = [$from || $to ? LeadDateRange::label($from ?? $to, $to ?? today()) : 'All dates'];
        $labels = ['urlsource' => 'Lead Source Channel', 'channel' => 'Channel', 'source' => 'Lead Source', 'quality' => 'MQL', 'sql' => 'SQL', 'converted' => 'Converted',
            'followup' => 'Follow-up', 'campaign' => 'Campaign', 'landing' => 'Lead Source (URL)', 'formname' => 'Form', 'status' => 'Status', 'origin' => 'Added', 'search' => 'Search'];
        foreach ($labels as $key => $label) {
            $value = trim((string) ($filters[$key] ?? ''));
            if ($value !== '') {
                $parts[] = $label . ': ' . ($value === 'none' ? 'Not set' : LeadDashboardLead::label(['quality' => 'quality', 'sql' => 'sql_status', 'converted' => 'converted'][$key] ?? $key, $value));
            }
        }
        $assigned = trim((string) ($filters['assigned'] ?? ''));
        if ($assigned !== '') {
            $parts[] = 'Sales person: ' . match (true) {
                $assigned === 'none' => 'Not assigned',
                ctype_digit($assigned) => LeadDashboardUser::where('lead_dashboard_id', $dashboard->id)->whereKey((int) $assigned)->value('name') ?? 'Unknown',
                default => $assigned,
            };
        }

        return implode(' · ', $parts);
    }

    private static function value(LeadDashboardLead $lead, string $field): string
    {
        if ($field === 'assigned_to') {
            return (string) ($lead->owner?->name ?? $lead->assigned_to);
        }
        $value = LeadDashboardLead::label($field, $lead->{$field});

        return $field === 'comments' ? Str::limit($value, 300) : $value;
    }

    private static function esc(string $text): string
    {
        $text = preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}]/u', '', $text) ?? '';

        return htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    private static function run(string $text, array $o): string
    {
        $rPr = (! empty($o['bold']) ? '<w:b/>' : '')
            . (isset($o['color']) ? '<w:color w:val="' . $o['color'] . '"/>' : '')
            . (isset($o['size']) ? '<w:sz w:val="' . $o['size'] . '"/><w:szCs w:val="' . $o['size'] . '"/>' : '');
        // Line breaks inside a value become Word line breaks
        $lines = array_map(fn ($l) => '<w:t xml:space="preserve">' . self::esc($l) . '</w:t>', preg_split('/\R/u', $text));

        return '<w:r>' . ($rPr ? '<w:rPr>' . $rPr . '</w:rPr>' : '') . implode('<w:br/>', $lines) . '</w:r>';
    }

    private static function p(string $text, array $o = []): string
    {
        $spacing = '<w:spacing w:before="' . ($o['before'] ?? 0) . '" w:after="' . ($o['after'] ?? 0) . '"/>';

        return '<w:p><w:pPr>' . $spacing . '</w:pPr>' . ($text === '' ? '' : self::run($text, $o)) . '</w:p>';
    }

    private static function cell(string $text, int $width, array $o = []): string
    {
        return '<w:tc><w:tcPr><w:tcW w:w="' . $width . '" w:type="dxa"/>'
            . (! empty($o['fill']) ? '<w:shd w:val="clear" w:color="auto" w:fill="' . $o['fill'] . '"/>' : '')
            . '<w:tcMar><w:top w:w="60" w:type="dxa"/><w:bottom w:w="60" w:type="dxa"/></w:tcMar></w:tcPr>'
            . '<w:p>' . ($text === '' ? '' : self::run($text, $o)) . '</w:p></w:tc>';
    }

    /** $header: repeated at the top of every page */
    private static function row(array $cells, bool $header = false): string
    {
        return '<w:tr><w:trPr><w:cantSplit/>' . ($header ? '<w:tblHeader/>' : '') . '</w:trPr>' . implode('', $cells) . '</w:tr>';
    }

    private static function table(array $widths, string $rows): string
    {
        $border = fn ($side) => '<w:' . $side . ' w:val="single" w:sz="4" w:space="0" w:color="E3E8F0"/>';

        return '<w:tbl><w:tblPr><w:tblW w:w="' . array_sum($widths) . '" w:type="dxa"/><w:tblLayout w:type="fixed"/>'
            . '<w:tblBorders>' . implode('', array_map($border, ['top', 'left', 'bottom', 'right', 'insideH', 'insideV'])) . '</w:tblBorders>'
            . '<w:tblCellMar><w:left w:w="90" w:type="dxa"/><w:right w:w="90" w:type="dxa"/></w:tblCellMar></w:tblPr>'
            . '<w:tblGrid>' . implode('', array_map(fn ($w) => '<w:gridCol w:w="' . $w . '"/>', $widths)) . '</w:tblGrid>'
            . $rows . '</w:tbl>';
    }
}
