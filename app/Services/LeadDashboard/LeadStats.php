<?php

namespace App\Services\LeadDashboard;

use App\Models\LeadDashboardLead;
use App\Models\LeadDashboardUser;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Support\Collection;

/**
 * KPIs for a lead dashboard's overview, from the Leads Tracking Sheet's columns: Leads Quality (MQL), SQL,
 * Converted (Yes No), Followup Required; breakdowns by Lead Source, service, sales person, channel, campaign and
 * landing page ("won" = Converted Yes); and leads over time.
 */
class LeadStats
{
    public const RANGES = ['7' => 'Last 7 days', '30' => 'Last 30 days', '90' => 'Last 90 days', '365' => 'Last 12 months', 'all' => 'All time'];

    /**
     * $viewer: a client login (a sales manager's numbers cover only their own leads); null for all.
     * $dates: [from, to] picked on the page, instead of the range. $filters: LeadReport::FILTERS (URL source, channel,
     * sales person), as on the leads sheet.
     */
    public static function for(int $dashboardId, string $range, ?LeadDashboardUser $viewer = null, ?array $dates = null, array $filters = []): array
    {
        [$from, $to] = $dates ?? self::bounds($dashboardId, $range);
        $filters = array_intersect_key($filters, array_flip(LeadReport::FILTERS));
        $leads = fn () => $filters
            ? LeadFilters::query($dashboardId, $filters, 'newest', $viewer)->reorder()
            : LeadDashboardLead::where('lead_dashboard_id', $dashboardId)
                ->when($viewer && ! $viewer->seesAllLeads(), fn ($q) => $q->where('owner_id', $viewer->id));
        $base = fn () => $leads()
            ->when($from, fn ($q) => $q->where('lead_date', '>=', $from->toDateString()))
            ->where('lead_date', '<', $to->copy()->addDay()->toDateString());

        $count = fn (string $column) => $base()->selectRaw("$column as v, count(*) as total")->groupBy($column)->pluck('total', 'v');
        $quality = $count('quality');
        $sql = $count('sql_status');
        $converted = $count('converted');
        $followup = $count('followup_required');
        $total = $base()->count();
        $yes = (int) ($converted['yes'] ?? 0);

        // Named after the sheet's columns and dropdown options
        $kpis = [
            'total' => $total,
            'mql' => (int) ($quality['qualified'] ?? 0),
            'non_qualified' => (int) ($quality['non_qualified'] ?? 0),
            'quality_blank' => $total - (int) ($quality['qualified'] ?? 0) - (int) ($quality['non_qualified'] ?? 0),
            'sql' => (int) ($sql['qualified'] ?? 0),
            'sql_non_qualified' => (int) ($sql['non_qualified'] ?? 0),
            'converted' => $yes,
            'converted_no' => (int) ($converted['no'] ?? 0),
            'in_progress' => (int) ($converted['in_progress'] ?? 0),
            'future_prospect' => (int) ($converted['future_prospect'] ?? 0),
            'conversion' => $total ? round($yes / $total * 100, 1) : 0,
            'followup_required' => (int) ($followup['yes'] ?? 0),
            'followups_due' => $leads()->followupDue()->count(),
            'unassigned' => $base()->whereNull('owner_id')->where(fn ($q) => $q->whereNull('assigned_to')->orWhere('assigned_to', ''))->count(),
            'today' => $leads()->whereDate('created_at', today())->count(),
        ];

        return [
            'from' => $from,
            'to' => $to,
            'kpis' => $kpis,
            'bySource' => self::breakdown($base(), 'lead_source', 'Not set'),
            'byUrlSource' => self::breakdown($base(), 'url_lead_source', 'No leadsource tag'),
            'byService' => self::breakdown($base(), 'service_interest', 'Not set'),
            'byAssigned' => self::breakdown($base(), 'assigned_to', 'Not assigned'),
            'byChannel' => self::breakdown($base(), 'channel', 'Added by hand / imported'),
            'byCampaign' => self::breakdown($base(), 'utm_campaign', 'No campaign'),
            'byLandingPage' => self::landingPages($base()),
            'overTime' => self::overTime($base(), $from, $to),
        ];
    }

    /** @return array{0: ?Carbon, 1: Carbon} */
    public static function bounds(int $dashboardId, string $range): array
    {
        $to = today();
        if ($range === 'all') {
            $first = LeadDashboardLead::where('lead_dashboard_id', $dashboardId)->min('lead_date');

            return [$first ? Carbon::parse($first)->startOfDay() : today()->subDays(29), $to];
        }
        $days = max(1, (int) ($range ?: 30));

        return [today()->subDays($days - 1), $to];
    }

    private static function breakdown($query, string $column, string $emptyLabel): Collection
    {
        return $query->selectRaw("$column as label, count(*) as total, sum(case when quality = 'qualified' then 1 else 0 end) as mql, sum(case when sql_status = 'qualified' then 1 else 0 end) as sqls, sum(case when converted = 'yes' then 1 else 0 end) as won")
            ->groupBy($column)
            ->orderByDesc('total')
            ->limit(25)
            ->get()
            ->groupBy(fn ($row) => filled($row->label) ? $row->label : $emptyLabel)
            ->map(fn ($rows, $label) => self::row($label, $rows))
            ->sortByDesc('total')
            ->values()
            ->take(10);
    }

    /** Landing pages without their query strings, so ?utm_… variants count as one page */
    private static function landingPages($query): Collection
    {
        return $query->selectRaw("landing_page_url as label, count(*) as total, sum(case when quality = 'qualified' then 1 else 0 end) as mql, sum(case when sql_status = 'qualified' then 1 else 0 end) as sqls, sum(case when converted = 'yes' then 1 else 0 end) as won")
            ->groupBy('landing_page_url')
            ->get()
            ->groupBy(function ($row) {
                if (blank($row->label)) {
                    return 'Unknown';
                }
                $parts = parse_url($row->label);

                return isset($parts['host']) ? preg_replace('/^www\./', '', $parts['host']) . rtrim($parts['path'] ?? '', '/') : $row->label;
            })
            ->map(fn ($rows, $label) => self::row($label, $rows))
            ->sortByDesc('total')
            ->values()
            ->take(10);
    }

    private static function row(string $label, Collection $rows): array
    {
        $total = (int) $rows->sum('total');
        $won = (int) $rows->sum('won');

        return [
            'label' => $label,
            'total' => $total,
            'mql' => (int) $rows->sum('mql'),
            'sql' => (int) $rows->sum('sqls'),
            'won' => $won,
            'conversion' => $total ? round($won / $total * 100, 1) : 0,
        ];
    }

    /** Daily buckets up to ~2 months, weekly up to ~6 months, then monthly */
    private static function overTime($query, Carbon $from, Carbon $to): array
    {
        $days = $from->diffInDays($to) + 1;
        $unit = $days <= 62 ? 'day' : ($days <= 190 ? 'week' : 'month');
        $key = fn (Carbon $d) => match ($unit) {
            'day' => $d->format('Y-m-d'),
            'week' => $d->copy()->startOfWeek()->format('Y-m-d'),
            'month' => $d->format('Y-m'),
        };

        $buckets = [];
        foreach (CarbonPeriod::create($from, '1 ' . $unit, $to) as $date) {
            $date = Carbon::instance($date);
            $buckets[$key($date)] = [
                'label' => match ($unit) {
                    'day' => $date->format('d M'),
                    'week' => 'w/c ' . $date->copy()->startOfWeek()->format('d M'),
                    'month' => $date->format('M Y'),
                },
                'total' => 0,
                'won' => 0,
            ];
        }

        $rows = $query->selectRaw("lead_date, count(*) as total, sum(case when converted = 'yes' then 1 else 0 end) as won")
            ->groupBy('lead_date')
            ->get();
        foreach ($rows as $row) {
            $k = $key(Carbon::parse($row->lead_date));
            if (! isset($buckets[$k])) {
                $date = Carbon::parse($row->lead_date);
                $buckets[$k] = ['label' => $unit === 'month' ? $date->format('M Y') : 'w/c ' . $date->copy()->startOfWeek()->format('d M'), 'total' => 0, 'won' => 0];
            }
            $buckets[$k]['total'] += (int) $row->total;
            $buckets[$k]['won'] += (int) $row->won;
        }
        ksort($buckets);

        return ['unit' => $unit, 'buckets' => array_values($buckets), 'max' => max([1, ...array_column($buckets, 'total')])];
    }
}
