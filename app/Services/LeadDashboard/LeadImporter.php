<?php

namespace App\Services\LeadDashboard;

use App\Models\LeadDashboard;
use App\Models\LeadDashboardLead;
use Carbon\Carbon;
use RuntimeException;

/**
 * Imports leads from the "Leads Tracking Sheet" template (or this dashboard's own export) as .xlsx or
 * .csv. Columns are matched by heading, so their order does not matter. Rows with no name, phone or
 * email (the template's pre-filled dropdown rows) are skipped; importing the same file twice does not
 * duplicate leads.
 */
class LeadImporter
{
    public const MAX_ROWS = 5000;

    /** Normalised heading (letters and digits only) → lead column */
    private const HEADINGS = [
        'date' => 'lead_date', 'leaddate' => 'lead_date', 'dateofenquiry' => 'lead_date', 'enquirydate' => 'lead_date',
        'name' => 'name', 'fullname' => 'name', 'leadname' => 'name', 'customername' => 'name',
        'phone' => 'phone', 'phonenumber' => 'phone', 'mobile' => 'phone', 'mobilenumber' => 'phone', 'contactnumber' => 'phone',
        'emailid' => 'email', 'email' => 'email', 'emailaddress' => 'email',
        'leadsource' => 'lead_source', 'source' => 'lead_source',
        // "Lead Source (URL)": the landing page address; older sheets put the ?leadsource= tag there (see lead_source_url)
        'leadsourceurl' => 'lead_source_url', 'urlleadsource' => 'lead_source_url',
        'leadsourcechannel' => 'url_lead_source',
        'interestedinservicetype' => 'service_interest', 'interestedin' => 'service_interest', 'servicetype' => 'service_interest', 'service' => 'service_interest',
        'anyothercomments' => 'comments', 'comments' => 'comments', 'message' => 'comments',
        'assignedtosalesperson' => 'assigned_to', 'assignedto' => 'assigned_to', 'salesperson' => 'assigned_to',
        'leadsqualitymql' => 'quality', 'leadqualitymql' => 'quality', 'leadquality' => 'quality', 'leadsquality' => 'quality', 'mql' => 'quality', 'quality' => 'quality',
        'sql' => 'sql_status',
        'statusorcommentsfromsales' => 'sales_comments', 'commentsfromsales' => 'sales_comments', 'salescomments' => 'sales_comments',
        'convertedyesno' => 'converted', 'converted' => 'converted',
        'followuprequired' => 'followup_required',
        '1stfollowupdate' => 'followup1_date', 'firstfollowupdate' => 'followup1_date',
        '1stfollowupstatus' => 'followup1_status',
        '2ndfollowupdate' => 'followup2_date', 'secondfollowupdate' => 'followup2_date',
        '2ndfollowupstatus' => 'followup2_status',
        'pipelinestatus' => 'status',
        'channel' => 'channel',
        'dealvalue' => 'deal_value', 'value' => 'deal_value',
        'utmsource' => 'utm_source', 'utmmedium' => 'utm_medium', 'utmcampaign' => 'utm_campaign', 'utmterm' => 'utm_term', 'utmcontent' => 'utm_content',
        'gclid' => 'gclid', 'fbclid' => 'fbclid',
        'landingpage' => 'landing_page_url', 'landingpageurl' => 'landing_page_url',
        'referrer' => 'referrer',
    ];

    private const DATE_COLUMNS = ['lead_date', 'followup1_date', 'followup2_date'];

    private const ANSWER_COLUMNS = ['converted', 'followup_required'];

    /**
     * @return array{imported: int, duplicates: int, skipped: int, errors: array<int, string>}
     */
    public static function import(LeadDashboard $dashboard, string $path, string $originalName): array
    {
        $rows = Spreadsheet::read($path, pathinfo($originalName, PATHINFO_EXTENSION));
        [$headerIndex, $map] = self::header($rows);
        if ($headerIndex === null) {
            throw new RuntimeException('No heading row found. The first row should have headings like Date, Name, Phone, Email ID, Lead Source.');
        }

        $result = ['imported' => 0, 'duplicates' => 0, 'skipped' => 0, 'errors' => []];
        $dataRows = array_slice($rows, $headerIndex + 1, null, true);
        if (count($dataRows) > self::MAX_ROWS) {
            throw new RuntimeException('The file has more than ' . number_format(self::MAX_ROWS) . ' rows. Split it into smaller files.');
        }

        $file = mb_substr(basename($originalName), 0, 120);
        foreach ($dataRows as $index => $row) {
            $values = [];
            foreach ($map as $col => $column) {
                $value = self::value($column, $row[$col] ?? null);
                if ($column === 'lead_source_url' && $value !== null) {
                    // A web address is the landing page; anything else (ChatGPT-Ads) is a ?leadsource= tag from an older sheet
                    [$column, $value] = preg_match('#^https?://#i', $value) ? ['landing_page_url', $value] : ['url_lead_source', mb_substr($value, 0, 100)];
                }
                if ($value !== null && $value !== '' && ! isset($values[$column])) {
                    $values[$column] = $value;
                }
            }
            if (blank($values['name'] ?? null) && blank($values['phone'] ?? null) && blank($values['email'] ?? null)) {
                $result['skipped']++;
                continue;
            }
            if (isset($values['email']) && ! filter_var($values['email'], FILTER_VALIDATE_EMAIL)) {
                // Keep the lead; a typo in the sheet is not a reason to lose it
                $values['comments'] = trim(($values['comments'] ?? '') . "\nEmail in sheet: " . $values['email']);
                unset($values['email']);
            }

            $hash = hash('sha256', implode('|', [
                'import', $dashboard->id,
                isset($values['lead_date']) ? $values['lead_date']->format('Y-m-d') : '',
                mb_strtolower($values['name'] ?? ''),
                mb_strtolower($values['email'] ?? ''),
                preg_replace('/\D/', '', $values['phone'] ?? ''),
            ]));
            if (LeadDashboardLead::where('lead_dashboard_id', $dashboard->id)->where('dedupe_hash', $hash)->exists()) {
                $result['duplicates']++;
                continue;
            }

            try {
                $lead = new LeadDashboardLead(['lead_dashboard_id' => $dashboard->id, 'origin' => 'import', 'dedupe_hash' => $hash]);
                $status = $values['status'] ?? null;
                unset($values['status']);
                $lead->fill($values);
                $lead->lead_date ??= today();
                $lead->save();
                // An explicit pipeline status from our own export wins over what the sheet columns imply
                if ($status && $status !== $lead->status) {
                    $lead->status = $status;
                    $lead->saveQuietly();
                }
                LeadHistory::record($dashboard, $lead, 'imported', 'Imported from ' . $file);
                $result['imported']++;
            } catch (\Throwable $e) {
                report($e);
                $result['errors'][] = 'Row ' . ($index + 1) . ': could not be saved.';
            }
        }

        if ($result['imported'] > 0) {
            LeadHistory::record($dashboard, null, 'imported', 'Imported ' . $result['imported'] . ' ' . str('lead')->plural($result['imported']) . ' from ' . $file, [
                'imported' => $result['imported'], 'duplicates' => $result['duplicates'], 'skipped' => $result['skipped'],
            ]);
        }

        return $result;
    }

    /** The first row (of the first 10) with at least two recognised headings */
    private static function header(array $rows): array
    {
        foreach (array_slice($rows, 0, 10, true) as $index => $row) {
            $map = [];
            $previous = null;
            foreach ($row as $col => $heading) {
                $key = preg_replace('/[^a-z0-9]/', '', mb_strtolower((string) $heading));
                if ($key === '') {
                    $previous = null;
                    continue;
                }
                $column = self::HEADINGS[$key] ?? null;
                // The sheet has two "Status" columns, each after a follow-up date
                if ($key === 'status') {
                    $column = match ($previous) {
                        'followup1_date' => 'followup1_status',
                        'followup2_date' => 'followup2_status',
                        default => 'status',
                    };
                }
                if ($column && ! in_array($column, $map, true)) {
                    $map[$col] = $column;
                }
                $previous = $column;
            }
            if (count($map) >= 2) {
                return [$index, $map];
            }
        }

        return [null, []];
    }

    private static function value(string $column, $raw)
    {
        if ($raw === null) {
            return null;
        }
        if (is_string($raw)) {
            $raw = trim($raw);
            if ($raw === '') {
                return null;
            }
        }

        if (in_array($column, self::DATE_COLUMNS, true)) {
            return self::date($raw);
        }
        if (in_array($column, self::ANSWER_COLUMNS, true)) {
            return self::answer((string) $raw);
        }

        return match ($column) {
            'phone' => self::phone($raw),
            'email' => mb_strtolower(mb_substr((string) $raw, 0, 190)),
            'quality' => self::quality((string) $raw),
            'sql_status' => self::sql((string) $raw),
            'lead_source' => LeadIntake::source((string) $raw),
            'url_lead_source' => mb_substr((string) $raw, 0, 100),
            'lead_source_url' => mb_substr((string) $raw, 0, 500),
            'status' => self::status((string) $raw),
            'deal_value' => is_numeric($clean = preg_replace('/[^0-9.\-]/', '', (string) $raw)) ? round((float) $clean, 2) : null,
            'comments', 'sales_comments' => mb_substr((string) $raw, 0, 5000),
            'landing_page_url', 'referrer' => preg_match('#^https?://#i', (string) $raw) ? mb_substr((string) $raw, 0, 500) : null,
            default => mb_substr(is_float($raw) && floor($raw) == $raw ? (string) (int) $raw : (string) $raw, 0, 190),
        };
    }

    /** Excel date numbers, or text dates (day first, as in the UAE) */
    public static function date($raw): ?Carbon
    {
        if (is_float($raw) || is_int($raw) || (is_string($raw) && preg_match('/^\d{4,5}(\.\d+)?$/', $raw))) {
            $serial = (float) $raw;

            return $serial > 0 && $serial < 2958466 ? Carbon::create(1899, 12, 30)->addDays((int) floor($serial))->startOfDay() : null;
        }
        $raw = trim((string) $raw);
        foreach (['d/m/Y', 'd-m-Y', 'd.m.Y', 'Y-m-d', 'd/m/y', 'd-m-y', 'Y/m/d', 'd M Y', 'd F Y', 'j/n/Y', 'Y-m-d H:i:s', 'd/m/Y H:i'] as $format) {
            try {
                $date = \DateTime::createFromFormat('!' . $format, $raw);
                $errors = \DateTime::getLastErrors();
                // Rejects overflowing dates like 31/02/2025 instead of rolling them into March
                if ($date && ! ($errors && ($errors['warning_count'] || $errors['error_count'])) && (int) $date->format('Y') > 1990 && (int) $date->format('Y') < 2100) {
                    return Carbon::instance($date)->startOfDay();
                }
            } catch (\Throwable) {
                // try the next format
            }
        }
        try {
            $date = Carbon::parse($raw);

            return $date->year > 1990 && $date->year < 2100 ? $date->startOfDay() : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /** Excel turns 0529999999 into 5.29999999E8; write it back as digits */
    private static function phone($raw): string
    {
        if (is_float($raw) || is_int($raw) || (is_string($raw) && preg_match('/^\d+(\.\d+)?E\+?\d+$/i', $raw))) {
            return number_format((float) $raw, 0, '', '');
        }

        return mb_substr((string) $raw, 0, 64);
    }

    private static function answer(string $raw): ?string
    {
        return match (preg_replace('/[^a-z]/', '', mb_strtolower($raw))) {
            'yes', 'y', 'true' => 'yes',
            'no', 'n', 'false' => 'no',
            'inprogress', 'progress' => 'in_progress',
            'futureprospect', 'future' => 'future_prospect',
            default => null,
        };
    }

    private static function quality(string $raw): ?string
    {
        return match (preg_replace('/[^a-z]/', '', mb_strtolower($raw))) {
            'qualified', 'yes', 'mql', 'salesqualified', 'sql' => 'qualified',
            'nonqualified', 'notqualified', 'unqualified', 'no', 'junk' => 'non_qualified',
            default => null,
        };
    }

    /** SQL: Qualified / Non Qualified as in the sheet; older sheets said Yes / No */
    private static function sql(string $raw): ?string
    {
        return match (preg_replace('/[^a-z]/', '', mb_strtolower($raw))) {
            'qualified', 'yes', 'y', 'sql', 'salesqualified' => 'qualified',
            'nonqualified', 'notqualified', 'unqualified', 'no', 'n' => 'non_qualified',
            default => self::answer($raw),
        };
    }

    private static function status(string $raw): ?string
    {
        $key = mb_strtolower(trim($raw));
        foreach (LeadDashboardLead::STATUSES as $status => $label) {
            if ($key === $status || $key === mb_strtolower($label)) {
                return $status;
            }
        }

        return null;
    }
}
