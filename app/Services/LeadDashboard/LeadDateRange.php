<?php

namespace App\Services\LeadDashboard;

use App\Models\LeadDashboardLead;
use Carbon\Carbon;

/**
 * The date ranges offered on the leads sheet and the reports ("Last 7 days", "This month"…), as from / to dates
 * of the sheet's Date column. Ends are inclusive.
 */
class LeadDateRange
{
    public const PRESETS = [
        'today' => 'Today',
        'yesterday' => 'Yesterday',
        '7' => 'Last 7 days',
        '14' => 'Last 14 days',
        '30' => 'Last 30 days',
        'this_month' => 'This month',
        'last_month' => 'Last month',
        '90' => 'Last 90 days',
        'this_year' => 'This year',
        'all' => 'All time',
    ];

    /** @return array{0: Carbon, 1: Carbon} */
    public static function preset(string $preset, ?int $dashboardId = null): array
    {
        $today = today();

        return match ($preset) {
            'today' => [$today, $today],
            'yesterday' => [$today->copy()->subDay(), $today->copy()->subDay()],
            'this_month' => [$today->copy()->startOfMonth(), $today],
            'last_month' => [$today->copy()->subMonthNoOverflow()->startOfMonth(), $today->copy()->subMonthNoOverflow()->endOfMonth()->startOfDay()],
            'this_year' => [$today->copy()->startOfYear(), $today],
            'all' => [self::first($dashboardId) ?? $today->copy()->subDays(29), $today],
            default => [$today->copy()->subDays(max(1, (int) $preset ?: 7) - 1), $today],
        };
    }

    /**
     * A preset, or the dates picked by hand ("custom"); dates the wrong way round are swapped.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    public static function resolve(string $preset, ?string $from, ?string $to, ?int $dashboardId = null): array
    {
        if ($preset === 'custom' && ($start = self::date($from)) && ($end = self::date($to) ?? today())) {
            return $start->lte($end) ? [$start, $end] : [$end, $start];
        }

        return self::preset(array_key_exists($preset, self::PRESETS) ? $preset : '7', $dashboardId);
    }

    /** The preset that gives exactly these dates, "custom" when none does, "" when there are no dates */
    public static function match(string $from, string $to, ?int $dashboardId = null): string
    {
        if ($from === '' && $to === '') {
            return '';
        }
        foreach (array_keys(self::PRESETS) as $preset) {
            [$start, $end] = self::preset($preset, $dashboardId);
            if ($start->toDateString() === $from && $end->toDateString() === $to) {
                return $preset;
            }
        }

        return 'custom';
    }

    /** The same number of days just before: "vs previous 7 days" */
    public static function previous(Carbon $from, Carbon $to): array
    {
        $days = $from->diffInDays($to) + 1;

        return [$from->copy()->subDays($days), $from->copy()->subDay()];
    }

    public static function label(Carbon $from, Carbon $to): string
    {
        if ($from->isSameDay($to)) {
            return $from->format('d M Y');
        }

        return $from->format($from->year === $to->year ? 'd M' : 'd M Y') . ' – ' . $to->format('d M Y');
    }

    public static function date(?string $value): ?Carbon
    {
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }
        try {
            $date = Carbon::createFromFormat('!Y-m-d', $value);
        } catch (\Throwable) {
            return null;
        }

        return $date && $date->format('Y-m-d') === $value && $date->year > 1990 && $date->year < 2100 ? $date : null;
    }

    private static function first(?int $dashboardId): ?Carbon
    {
        $first = $dashboardId ? LeadDashboardLead::where('lead_dashboard_id', $dashboardId)->min('lead_date') : null;

        return $first ? Carbon::parse($first)->startOfDay() : null;
    }
}
