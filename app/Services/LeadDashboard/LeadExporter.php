<?php

namespace App\Services\LeadDashboard;

use App\Models\LeadDashboard;
use App\Models\LeadDashboardLead;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Downloads leads as CSV or Excel with the sheet's columns first (same headings, same order, same
 * dropdown values), then status, deal value and attribution. The file can be imported back. Word (LeadWordExport):
 * a summary and the lead list to read or send on.
 */
class LeadExporter
{
    public static function headers(): array
    {
        return [...array_values(LeadDashboardLead::SHEET_COLUMNS), ...array_values(LeadDashboardLead::EXTRA_COLUMNS)];
    }

    /** One lead as a row; dates stay dates for Excel and become dd/mm/yyyy text for CSV */
    public static function row(LeadDashboardLead $lead, bool $forCsv): array
    {
        $row = [];
        foreach ([...array_keys(LeadDashboardLead::SHEET_COLUMNS), ...array_keys(LeadDashboardLead::EXTRA_COLUMNS)] as $field) {
            $value = $lead->{$field};
            if ($value instanceof \DateTimeInterface) {
                $value = $forCsv ? $value->format($field === 'created_at' ? 'd/m/Y H:i' : 'd/m/Y') : ($field === 'created_at' ? $value : $value->copy()->startOfDay());
            } elseif ($field === 'deal_value') {
                $value = $value === null ? null : (float) $value;
            } else {
                $value = LeadDashboardLead::label($field, $value);
            }
            $row[] = $forCsv && is_string($value) ? self::csvSafe($value) : $value;
        }

        return $row;
    }

    /** Stops a cell like "=HYPERLINK(...)" from running as a formula when the CSV is opened in Excel */
    private static function csvSafe(string $value): string
    {
        return preg_match('/^[=@\t\r]|^[+\-][^\d\s]/', $value) ? "'" . $value : $value;
    }

    public static function filename(LeadDashboard $dashboard, string $extension): string
    {
        return Str::slug($dashboard->name) . '-leads-' . now()->format('Y-m-d') . '.' . $extension;
    }

    /** $filters: the list's filters, named in the Word file */
    public static function download(LeadDashboard $dashboard, Builder $query, string $format, array $filters = []): StreamedResponse|BinaryFileResponse
    {
        LeadHistory::record($dashboard, null, 'exported', 'Exported leads as ' . ($format === 'docx' ? 'Word' : strtoupper($format)));

        if ($format === 'docx') {
            $path = tempnam(sys_get_temp_dir(), 'leads');
            LeadWordExport::write($path, $dashboard, $query, $filters);

            return response()->download($path, self::filename($dashboard, 'docx'), [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            ])->deleteFileAfterSend();
        }

        if ($format === 'xlsx') {
            $path = tempnam(sys_get_temp_dir(), 'leads');
            Spreadsheet::writeXlsx($path, self::headers(), (function () use ($query) {
                foreach ($query->lazy(500) as $lead) {
                    yield self::row($lead, false);
                }
            })());

            return response()->download($path, self::filename($dashboard, 'xlsx'), [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            ])->deleteFileAfterSend();
        }

        return response()->streamDownload(function () use ($query) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // so Excel reads Arabic and accented names correctly
            fputcsv($out, self::headers(), ',', '"', '');
            foreach ($query->lazy(500) as $lead) {
                fputcsv($out, self::row($lead, true), ',', '"', '');
            }
            fclose($out);
        }, self::filename($dashboard, 'csv'), ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
