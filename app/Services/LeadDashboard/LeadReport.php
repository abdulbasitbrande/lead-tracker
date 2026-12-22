<?php

namespace App\Services\LeadDashboard;

use App\Models\LeadDashboardLead;
use App\Models\LeadDashboardUser;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Support\Collection;

/**
 * The Reports page of a client lead dashboard: everything about the leads of a date range (the sheet's Date
 * column), compared with the same number of days before it. Worked out in PHP from one read of the range's leads,
 * so it runs the same on MySQL and SQLite.
 *
 * "Qualified" / "MQL" = Leads Quality (MQL) Qualified, "SQL" = SQL Qualified, "Converted" = Converted (Yes No) Yes.
 * "Worked" = updated by someone on the sheet (the NEW tag gone) or moved on from New; response time = from the lead
 * arriving to its first update (landing page leads only).
 */
class LeadReport
{
    /** Report filters besides the dates */
    public const FILTERS = ['urlsource', 'channel', 'assigned'];

    private const COLUMNS = [
        'id', 'lead_date', 'created_at', 'first_viewed_at', 'origin', 'status', 'quality', 'sql_status', 'converted',
        'followup_required', 'followup1_date', 'followup1_status', 'followup2_date', 'followup2_status',
        'lead_source', 'url_lead_source', 'channel', 'utm_campaign', 'service_interest', 'landing_page_url', 'form_name', 'owner_id', 'assigned_to',
    ];

    private const DAYS = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];

    public static function build(int $dashboardId, Carbon $from, Carbon $to, ?LeadDashboardUser $viewer = null, array $filters = []): array
    {
        [$prevFrom, $prevTo] = LeadDateRange::previous($from, $to);
        $rows = self::rows($dashboardId, $from, $to, $viewer, $filters);
        $prev = self::rows($dashboardId, $prevFrom, $prevTo, $viewer, $filters);
        $names = LeadDashboardUser::where('lead_dashboard_id', $dashboardId)->pluck('name', 'id');

        $kpis = self::kpis($rows, $from, $to);
        $prevKpis = self::kpis($prev, $prevFrom, $prevTo);
        $speed = self::speed($rows);
        $breakdowns = [
            'url_source' => self::breakdown($rows, fn ($r) => $r->url_lead_source, 'No leadsource tag'),
            'channel' => self::breakdown($rows, fn ($r) => $r->channel, 'Added by hand / imported'),
            'lead_source' => self::breakdown($rows, fn ($r) => $r->lead_source, 'Not set'),
            'service' => self::breakdown($rows, fn ($r) => $r->service_interest, 'Not set'),
            'campaign' => self::breakdown($rows, fn ($r) => $r->utm_campaign, 'No campaign'),
            'landing_page' => self::breakdown($rows, fn ($r) => self::page($r->landing_page_url), 'Unknown'),
            'form' => self::breakdown($rows, fn ($r) => $r->form_name, 'Not known'),
        ];
        $team = self::team($rows, $names);
        $arrivals = self::arrivals($rows);
        $followups = self::followups($rows);

        return [
            'from' => $from,
            'to' => $to,
            'prevFrom' => $prevFrom,
            'prevTo' => $prevTo,
            'kpis' => $kpis,
            'prev' => $prevKpis,
            'speed' => $speed,
            'overTime' => self::overTime($rows, $prev, $from, $to, $prevFrom),
            'funnel' => [
                ['label' => 'Leads', 'value' => $kpis['total']],
                ['label' => 'MQL Qualified', 'value' => $kpis['mql']],
                ['label' => 'SQL Qualified', 'value' => $kpis['sql']],
                ['label' => 'Converted', 'value' => $kpis['won']],
            ],
            'quality' => self::mix($rows, 'quality', LeadDashboardLead::QUALITIES),
            'sql' => self::mix($rows, 'sql_status', LeadDashboardLead::SQL_OPTIONS),
            'converted' => self::mix($rows, 'converted', LeadDashboardLead::ANSWERS),
            'breakdowns' => $breakdowns,
            'team' => $team,
            'arrivals' => $arrivals,
            'followups' => $followups,
            'insights' => self::insights($kpis, $prevKpis, $speed, $breakdowns, $team, $arrivals, $followups, $from, $to),
        ];
    }

    private static function rows(int $dashboardId, Carbon $from, Carbon $to, ?LeadDashboardUser $viewer, array $filters): Collection
    {
        $f = fn (string $key) => is_string($filters[$key] ?? null) ? trim($filters[$key]) : '';

        return LeadDashboardLead::where('lead_dashboard_id', $dashboardId)
            ->when($viewer && ! $viewer->seesAllLeads(), fn ($q) => $q->where('owner_id', $viewer->id))
            ->where('lead_date', '>=', $from->toDateString())
            // "< next day": SQLite keeps "Y-m-d 00:00:00" in date columns
            ->where('lead_date', '<', $to->copy()->addDay()->toDateString())
            ->when($f('urlsource') === 'none', fn ($q) => $q->where(fn ($q) => $q->whereNull('url_lead_source')->orWhere('url_lead_source', '')))
            ->when(! in_array($f('urlsource'), ['', 'none'], true), fn ($q) => $q->where('url_lead_source', $f('urlsource')))
            ->when($f('channel') === 'none', fn ($q) => $q->whereNull('channel'))
            ->when(! in_array($f('channel'), ['', 'none'], true), fn ($q) => $q->where('channel', $f('channel')))
            ->when($f('assigned') === 'none', fn ($q) => $q->whereNull('owner_id')->where(fn ($q) => $q->whereNull('assigned_to')->orWhere('assigned_to', '')))
            ->when(ctype_digit($f('assigned')), fn ($q) => $q->where('owner_id', (int) $f('assigned')))
            ->toBase()
            ->get(self::COLUMNS);
    }

    private static function kpis(Collection $rows, Carbon $from, Carbon $to): array
    {
        $total = $rows->count();
        $mql = $rows->where('quality', 'qualified')->count();
        $sql = $rows->where('sql_status', 'qualified')->count();
        $won = $rows->where('converted', 'yes')->count();
        $days = $from->diffInDays($to) + 1;

        return [
            'total' => $total,
            'mql' => $mql,
            'non_qualified' => $rows->where('quality', 'non_qualified')->count(),
            'sql' => $sql,
            'won' => $won,
            'mql_rate' => self::rate($mql, $total),
            'sql_rate' => self::rate($sql, $total),
            'conversion' => self::rate($won, $total),
            'per_day' => round($total / max(1, $days), 1),
            'unassigned' => $rows->filter(fn ($r) => ! $r->owner_id && blank($r->assigned_to))->count(),
            'unseen' => $rows->filter(fn ($r) => $r->origin === 'form' && ! $r->first_viewed_at)->count(),
        ];
    }

    /** From arriving to the first update on the sheet, landing page leads only */
    private static function speed(Collection $rows): array
    {
        $form = $rows->where('origin', 'form');
        $minutes = $form->filter(fn ($r) => $r->first_viewed_at && $r->created_at)
            ->map(fn ($r) => max(0, Carbon::parse($r->created_at)->diffInMinutes(Carbon::parse($r->first_viewed_at))))
            ->sort()->values();
        $waiting = $form->filter(fn ($r) => ! $r->first_viewed_at && $r->created_at);

        return [
            'form_leads' => $form->count(),
            'worked' => $minutes->count(),
            'median_minutes' => $minutes->isEmpty() ? null : (int) round($minutes->median()),
            'within_hour' => $minutes->filter(fn ($m) => $m <= 60)->count(),
            'within_hour_rate' => self::rate($minutes->filter(fn ($m) => $m <= 60)->count(), $minutes->count()),
            'waiting' => $waiting->count(),
            'oldest_waiting' => $waiting->isEmpty() ? null : Carbon::parse($waiting->min('created_at')),
        ];
    }

    /** Daily buckets up to ~2 months, weekly up to ~6 months, then monthly; the previous period lined up day by day */
    private static function overTime(Collection $rows, Collection $prev, Carbon $from, Carbon $to, Carbon $prevFrom): array
    {
        $days = $from->diffInDays($to) + 1;
        $unit = $days <= 62 ? 'day' : ($days <= 190 ? 'week' : 'month');
        $offset = $from->diffInDays($prevFrom, true);
        $key = fn (Carbon $d) => match ($unit) {
            'day' => $d->format('Y-m-d'),
            'week' => $d->copy()->startOfWeek()->format('Y-m-d'),
            'month' => $d->format('Y-m'),
        };

        $buckets = [];
        foreach (CarbonPeriod::create($unit === 'day' ? $from : ($unit === 'week' ? $from->copy()->startOfWeek() : $from->copy()->startOfMonth()), '1 ' . $unit, $to) as $date) {
            $date = Carbon::instance($date);
            $buckets[$key($date)] = [
                'label' => match ($unit) {
                    'day' => $date->format('d M'),
                    'week' => 'w/c ' . $date->format('d M'),
                    'month' => $date->format('M Y'),
                },
                'long' => match ($unit) {
                    'day' => $date->format('D d M Y'),
                    'week' => 'Week of ' . $date->format('d M Y'),
                    'month' => $date->format('F Y'),
                },
                'total' => 0, 'mql' => 0, 'non_qualified' => 0, 'sql' => 0, 'won' => 0, 'prev' => 0,
            ];
        }
        foreach ($rows as $r) {
            $k = $key(Carbon::parse($r->lead_date));
            if (isset($buckets[$k])) {
                $buckets[$k]['total']++;
                $buckets[$k]['mql'] += $r->quality === 'qualified' ? 1 : 0;
                $buckets[$k]['non_qualified'] += $r->quality === 'non_qualified' ? 1 : 0;
                $buckets[$k]['sql'] += $r->sql_status === 'qualified' ? 1 : 0;
                $buckets[$k]['won'] += $r->converted === 'yes' ? 1 : 0;
            }
        }
        foreach ($prev as $r) {
            $k = $key(Carbon::parse($r->lead_date)->addDays($offset));
            if (isset($buckets[$k])) {
                $buckets[$k]['prev']++;
            }
        }

        $buckets = array_values($buckets);

        return ['unit' => $unit, 'buckets' => $buckets, 'max' => max([1, ...array_column($buckets, 'total'), ...array_column($buckets, 'prev')])];
    }

    /** How the leads split over a dropdown column's options, blanks last */
    private static function mix(Collection $rows, string $column, array $options): array
    {
        $parts = [];
        foreach ($options as $value => $label) {
            $parts[] = ['key' => $value, 'label' => $label, 'value' => $rows->where($column, $value)->count()];
        }
        $known = array_sum(array_column($parts, 'value'));
        $parts[] = ['key' => 'blank', 'label' => 'Blank', 'value' => $rows->count() - $known];

        return ['total' => $rows->count(), 'parts' => $parts];
    }

    private static function breakdown(Collection $rows, callable $by, string $empty): Collection
    {
        $total = max(1, $rows->count());

        return $rows->groupBy(fn ($r) => filled($v = $by($r)) ? (string) $v : $empty)
            ->map(function (Collection $group, string $label) use ($total, $empty) {
                $n = $group->count();
                $won = $group->where('converted', 'yes')->count();

                return [
                    'label' => $label,
                    'empty' => $label === $empty,
                    'total' => $n,
                    'share' => self::rate($n, $total),
                    'mql' => $group->where('quality', 'qualified')->count(),
                    'sql' => $group->where('sql_status', 'qualified')->count(),
                    'won' => $won,
                    'mql_rate' => self::rate($group->where('quality', 'qualified')->count(), $n),
                    'sql_rate' => self::rate($group->where('sql_status', 'qualified')->count(), $n),
                    'conversion' => self::rate($won, $n),
                ];
            })
            ->sortByDesc('total')
            ->values();
    }

    /** One row per sales person (the lead's owner, or the name typed in Assigned To) */
    private static function team(Collection $rows, Collection $names): Collection
    {
        $today = today()->toDateString();

        return $rows->groupBy(fn ($r) => $r->owner_id ? ($names[$r->owner_id] ?? 'Former team member') : (filled($r->assigned_to) ? $r->assigned_to : 'Not assigned'))
            ->map(function (Collection $group, string $name) use ($today) {
                $n = $group->count();
                $worked = $group->filter(fn ($r) => $r->first_viewed_at || $r->status !== 'new' || $r->origin !== 'form')->count();
                $minutes = $group->filter(fn ($r) => $r->origin === 'form' && $r->first_viewed_at && $r->created_at)
                    ->map(fn ($r) => max(0, Carbon::parse($r->created_at)->diffInMinutes(Carbon::parse($r->first_viewed_at))));
                $overdue = $group->filter(fn ($r) => ! in_array($r->status, ['won', 'lost'], true) && (
                    ($r->followup1_date && substr((string) $r->followup1_date, 0, 10) <= $today && blank($r->followup1_status))
                    || ($r->followup2_date && substr((string) $r->followup2_date, 0, 10) <= $today && blank($r->followup2_status))
                ))->count();
                $won = $group->where('converted', 'yes')->count();

                return [
                    'name' => $name,
                    'unassigned' => $name === 'Not assigned',
                    'total' => $n,
                    'worked' => $worked,
                    'worked_rate' => self::rate($worked, $n),
                    'mql' => $group->where('quality', 'qualified')->count(),
                    'sql' => $group->where('sql_status', 'qualified')->count(),
                    'won' => $won,
                    'conversion' => self::rate($won, $n),
                    'median_minutes' => $minutes->isEmpty() ? null : (int) round($minutes->median()),
                    'overdue' => $overdue,
                ];
            })
            ->sortBy([['unassigned', 'asc'], ['total', 'desc']])
            ->values();
    }

    /** When landing page leads arrive: day of the week × hour (the time they were received) */
    private static function arrivals(Collection $rows): array
    {
        $grid = array_fill(0, 7, array_fill(0, 24, 0));
        $count = 0;
        foreach ($rows as $r) {
            if ($r->origin !== 'form' || ! $r->created_at) {
                continue;
            }
            $at = Carbon::parse($r->created_at);
            $grid[$at->dayOfWeekIso - 1][$at->hour]++;
            $count++;
        }
        $byDay = array_map('array_sum', $grid);
        $byHour = array_map(fn ($h) => array_sum(array_column($grid, $h)), range(0, 23));

        return [
            'days' => self::DAYS,
            'grid' => $grid,
            'max' => max(1, ...array_map('max', $grid)),
            'byDay' => $byDay,
            'byHour' => $byHour,
            'count' => $count,
        ];
    }

    private static function followups(Collection $rows): array
    {
        $today = today()->toDateString();
        $date = fn ($v) => $v ? substr((string) $v, 0, 10) : null;
        $first = $rows->filter(fn ($r) => $r->followup1_date);
        $second = $rows->filter(fn ($r) => $r->followup2_date);
        $open = fn ($r) => ! in_array($r->status, ['won', 'lost'], true);

        return [
            'required' => $rows->where('followup_required', 'yes')->count(),
            'first_planned' => $first->count(),
            'first_done' => $first->filter(fn ($r) => filled($r->followup1_status))->count(),
            'second_planned' => $second->count(),
            'second_done' => $second->filter(fn ($r) => filled($r->followup2_status))->count(),
            'overdue' => $rows->filter(fn ($r) => $open($r) && (
                ($date($r->followup1_date) && $date($r->followup1_date) <= $today && blank($r->followup1_status))
                || ($date($r->followup2_date) && $date($r->followup2_date) <= $today && blank($r->followup2_status))
            ))->count(),
            'required_no_date' => $rows->filter(fn ($r) => $r->followup_required === 'yes' && ! $r->followup1_date && $open($r))->count(),
        ];
    }

    /**
     * What a manager should notice, in plain sentences: change on the previous period, the sources that convert
     * best and the busy ones that do not, leads nobody has picked up, response time, busy times, follow-ups.
     *
     * @return list<array{tone: 'good'|'warning'|'info', text: string, filter?: array}>
     */
    private static function insights(array $k, array $p, array $speed, array $b, Collection $team, array $arrivals, array $followups, Carbon $from, Carbon $to): array
    {
        $out = [];
        $days = $from->diffInDays($to) + 1;
        $period = $days === 1 ? 'the day before' : 'the previous ' . $days . ' days';

        if ($k['total'] === 0) {
            return [['tone' => 'info', 'text' => 'No leads in these dates' . ($p['total'] ? ' (' . $p['total'] . ' in ' . $period . ').' : '.')]];
        }

        if ($p['total'] > 0) {
            $change = round(($k['total'] - $p['total']) / $p['total'] * 100);
            $out[] = ['tone' => $change >= 0 ? 'good' : 'warning', 'text' => ($change === 0.0 ? 'Leads held steady' : 'Leads ' . ($change > 0 ? 'up ' : 'down ') . abs($change) . '%') . ': ' . $k['total'] . ' against ' . $p['total'] . ' in ' . $period . '.'];
        } else {
            $out[] = ['tone' => 'info', 'text' => $k['total'] . ' ' . str('lead')->plural($k['total']) . ', none in ' . $period . '.'];
        }

        // Sources with enough leads to judge (at least 3, and 10% of the period's leads)
        foreach (['url_source' => LeadDashboardLead::EXTRA_COLUMNS['url_lead_source'], 'channel' => 'Channel'] as $key => $title) {
            $judged = $b[$key]->filter(fn ($row) => ! $row['empty'] && $row['total'] >= max(3, $k['total'] * 0.1));
            if ($judged->count() < 2) {
                continue;
            }
            $best = $judged->sortByDesc('conversion')->first();
            if ($best['won'] > 0 && $best['conversion'] > $k['conversion']) {
                $out[] = ['tone' => 'good', 'text' => $best['label'] . ' converts best (' . $title . '): ' . $best['won'] . ' of ' . $best['total'] . ' leads (' . $best['conversion'] . '%), against ' . $k['conversion'] . '% overall.', 'filter' => [$key === 'url_source' ? 'urlsource' : 'channel' => $best['label']]];
            }
            // A big source (a quarter of the leads or more) whose leads are rarely qualified
            $busiest = $judged->first(fn ($row) => $row['share'] >= 25 && $row['mql_rate'] < $k['mql_rate'] * 0.6);
            if ($k['mql'] > 0 && $busiest) {
                $out[] = ['tone' => 'warning', 'text' => $busiest['label'] . ' brings ' . $busiest['share'] . '% of the leads but only ' . $busiest['mql_rate'] . '% are qualified (MQL), against ' . $k['mql_rate'] . '% overall.', 'filter' => [$key === 'url_source' ? 'urlsource' : 'channel' => $busiest['label']]];
            }
            break;
        }

        if ($speed['waiting'] > 0) {
            $out[] = ['tone' => 'warning', 'text' => $speed['waiting'] . ' landing page ' . str('lead')->plural($speed['waiting']) . ' not updated yet; the oldest arrived ' . $speed['oldest_waiting']->diffForHumans() . '.', 'filter' => ['status' => 'unseen']];
        }
        if ($speed['median_minutes'] !== null && $speed['worked'] >= 3) {
            $slow = $speed['median_minutes'] > 24 * 60;
            $out[] = ['tone' => $slow ? 'warning' : ($speed['median_minutes'] <= 60 ? 'good' : 'info'), 'text' => 'Half of the landing page leads were first updated within ' . self::duration($speed['median_minutes']) . '; ' . $speed['within_hour_rate'] . '% within an hour.'];
        }

        $blank = $k['total'] - $k['mql'] - $k['non_qualified'];
        if ($blank > 0 && $blank >= $k['total'] * 0.25) {
            $out[] = ['tone' => 'info', 'text' => $blank . ' ' . str('lead')->plural($blank) . ' (' . self::rate($blank, $k['total']) . '%) have no Leads Quality (MQL) yet, so the qualified figures may be low.', 'filter' => ['quality' => 'none']];
        }

        if ($k['unassigned'] > 0) {
            $out[] = ['tone' => 'warning', 'text' => $k['unassigned'] . ' ' . str('lead')->plural($k['unassigned']) . ' not assigned to anyone.', 'filter' => ['assigned' => 'none']];
        }
        if ($followups['overdue'] > 0) {
            $out[] = ['tone' => 'warning', 'text' => $followups['overdue'] . ' ' . str('lead')->plural($followups['overdue']) . ' with a follow-up due (today or earlier) and no status yet.', 'filter' => ['followup' => 'due']];
        }

        $people = $team->filter(fn ($row) => ! $row['unassigned'] && $row['total'] >= 3);
        if ($people->count() >= 2 && ($top = $people->sortByDesc('conversion')->first()) && $top['won'] > 0) {
            $out[] = ['tone' => 'good', 'text' => $top['name'] . ' has the best conversion: ' . $top['won'] . ' of ' . $top['total'] . ' leads (' . $top['conversion'] . '%).'];
        }

        if ($arrivals['count'] >= 10) {
            $day = array_search(max($arrivals['byDay']), $arrivals['byDay'], true);
            $pairs = array_map(fn ($h) => $arrivals['byHour'][$h] + $arrivals['byHour'][($h + 1) % 24], range(0, 23));
            $hour = array_search(max($pairs), $pairs, true);
            $out[] = ['tone' => 'info', 'text' => 'Most landing page leads arrive on ' . Carbon::now()->startOfWeek()->addDays($day)->format('l') . 's; the busiest two hours are ' . sprintf('%02d:00–%02d:00', $hour, ($hour + 2) % 24) . '.'];
        }

        return $out;
    }

    /** Landing pages without their query strings, so ?utm_… variants count as one page */
    private static function page(?string $url): ?string
    {
        if (blank($url)) {
            return null;
        }
        $parts = parse_url($url);

        return isset($parts['host']) ? preg_replace('/^www\./', '', $parts['host']) . rtrim($parts['path'] ?? '', '/') : $url;
    }

    public static function duration(?int $minutes): string
    {
        return match (true) {
            $minutes === null => '–',
            $minutes < 60 => $minutes . ' min',
            $minutes < 24 * 60 => intdiv($minutes, 60) . 'h' . ($minutes % 60 ? ' ' . ($minutes % 60) . 'm' : ''),
            default => round($minutes / 1440, 1) . ' days',
        };
    }

    /** Percent change on the previous period; null when there was nothing to compare with */
    public static function change(float|int $now, float|int $before): ?float
    {
        return $before ? round(($now - $before) / $before * 100) : null;
    }

    private static function rate(int $part, int $whole): float
    {
        return $whole ? round($part / $whole * 100, 1) : 0.0;
    }
}
