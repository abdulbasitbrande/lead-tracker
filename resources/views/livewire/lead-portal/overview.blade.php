<?php

use App\Livewire\LeadPortal\ResolvesLeadDashboard;
use App\Models\LeadDashboardLead;
use App\Services\LeadDashboard\LeadDateRange;
use App\Services\LeadDashboard\LeadStats;
use Livewire\Attributes\Layout;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/**
 * Client lead dashboard overview, from the Leads Tracking Sheet's columns: MQL, SQL, Converted, Followup Required,
 * leads over time, and which lead sources, services, sales people, channels and campaigns bring leads that convert.
 * A date range and filters as on Reports scope it all, and the leads they cover download as Excel, Word or CSV.
 */
new #[Layout('layouts.lead-portal')] class extends Component {
    use ResolvesLeadDashboard;

    // The same date range and filters as Reports (last 30 days to start with); the export takes them too
    #[Url(except: '30')] public string $range = '30';
    #[Url(except: '')] public string $from = '';
    #[Url(except: '')] public string $to = '';
    #[Url(except: '')] public string $urlsource = '';
    #[Url(except: '')] public string $channel = '';
    #[Url(except: '')] public string $assigned = '';

    public function mount(string $slug): void
    {
        $this->slug = $slug;
        $this->dashboard();
        if ($this->range !== 'custom' && ! array_key_exists($this->range, LeadDateRange::PRESETS)) {
            $this->range = '30';
        }
        if ($this->range === 'custom' && ! LeadDateRange::date($this->from)) {
            $this->range = '30';
        }
        if (! $this->leadUser()->seesAllLeads()) {
            $this->assigned = '';
        }
        $this->fillDates();
    }

    /** The From / To boxes always show the dates on screen */
    private function fillDates(): void
    {
        [$start, $end] = LeadDateRange::resolve($this->range, $this->from, $this->to, $this->dashboard()->id);
        [$this->from, $this->to] = [$start->toDateString(), $end->toDateString()];
    }

    public function updatedRange(): void
    {
        $this->fillDates();
    }

    public function updatedFrom(): void
    {
        $this->range = LeadDateRange::date($this->from) ? 'custom' : $this->range;
        $this->fillDates();
    }

    public function updatedTo(): void
    {
        $this->range = LeadDateRange::date($this->to) ? 'custom' : $this->range;
        $this->fillDates();
    }

    public function clearFilters(): void
    {
        $this->reset('urlsource', 'channel', 'assigned');
    }

    #[On('lead-received')]
    public function refreshStats(): void
    {
        // re-render with the new lead counted
    }

    public function with(): array
    {
        $dashboard = $this->dashboard();
        $user = $this->leadUser();
        [$from, $to] = LeadDateRange::resolve($this->range, $this->from, $this->to, $dashboard->id);
        $filters = ['urlsource' => $this->urlsource, 'channel' => $this->channel, 'assigned' => $user->seesAllLeads() ? $this->assigned : ''];
        $base = $this->visibleLeads();

        return [
            'dashboard' => $dashboard,
            'me' => $user,
            'stats' => LeadStats::for($dashboard->id, $this->range, $user, [$from, $to], $filters),
            // the same dates against the period before them, for the trends and changes
            'report' => \App\Services\LeadDashboard\LeadReport::build($dashboard->id, $from, $to, $user, $filters),
            'filters' => array_filter($filters),
            // The download: these dates and filters, as on the leads sheet
            'exportQuery' => array_filter(['from' => $from->toDateString(), 'to' => $to->toDateString(), ...$filters]),
            'urlSources' => (clone $base)->whereNotNull('url_lead_source')->where('url_lead_source', '!=', '')->distinct()->orderBy('url_lead_source')->pluck('url_lead_source'),
            'channels' => (clone $base)->whereNotNull('channel')->distinct()->orderBy('channel')->pluck('channel'),
            'team' => $user->seesAllLeads() ? $this->salesTeam() : collect(),
        ];
    }

    public function rendering($view): void
    {
        $view->title('Overview');
    }
}; ?>

@php
    $k = $stats['kpis'];
    $rk = $report['kpis'];
    $rp = $report['prev'];
    $pct = fn ($v) => $k['total'] ? round($v / $k['total'] * 100) . '%' : '0%';
    // Links for these dates carry the filters too, so the sheet shows the same leads
    $leadsUrl = fn (array $extra = []) => route('lead-portal.leads.index', [$dashboard->slug, ...(isset($extra['from']) ? $filters : []), ...$extra]);
    $from = $stats['from']->toDateString();
    $to = $stats['to']->toDateString();
    $prevLabel = \App\Services\LeadDashboard\LeadDateRange::label($report['prevFrom'], $report['prevTo']);
    // Categorical slots in fixed order, as on Reports (one hue per series or option, never by rank); blank is gray
    $series = ['#2a78d6', '#7835d5', '#1baf7a', '#eda100', '#0b9bb5'];
    $blank = '#d6d5d0';
    $delta = function ($now, $before) {
        $c = \App\Services\LeadDashboard\LeadReport::change($now, $before);

        return $c === null ? null : ['value' => $c, 'text' => ($c > 0 ? '+' : '') . $c . '%'];
    };
    $ot = $report['overTime'];
    $buckets = $ot['buckets'];
    $spark = fn (string $key) => array_column($buckets, $key);
@endphp

<div class="space-y-6">
    <div class="flex flex-col sm:flex-row sm:items-end justify-between gap-4">
        <div>
            <h1 class="text-3xl font-bold tracking-tight text-gray-900">Overview</h1>
            <p class="text-[15px] text-[var(--text-secondary)] mt-1 font-medium">
                {{ LeadDateRange::label($stats['from'], $stats['to']) }}
                <span class="text-[#7C8FAC]">· compared with {{ $prevLabel }}</span>
            </p>
        </div>
        <div class="flex items-center gap-2">
            {{-- Download the leads these dates and filters cover --}}
            <div x-data="{ open: false }" @click.outside="open = false" class="relative">
                <button type="button" @click="open = !open" class="lp-btn lp-btn-light" aria-haspopup="true" :aria-expanded="open">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4"/></svg>
                    Export
                </button>
                <div x-show="open" x-cloak x-transition class="absolute right-0 mt-2 w-64 bg-white rounded-2xl shadow-xl border border-gray-100 p-1.5 z-30">
                    <p class="px-3 pt-1.5 pb-1 text-[11px] text-[#7C8FAC]">{{ number_format($stats['kpis']['total']) }} {{ $stats['kpis']['total'] === 1 ? 'lead' : 'leads' }}, {{ LeadDateRange::label($stats['from'], $stats['to']) }}{{ $filters ? ', filtered' : '' }}</p>
                    @foreach (['xlsx' => ['Excel (.xlsx)', 'Every column, ready to filter'], 'docx' => ['Word (.docx)', 'A summary and the lead list'], 'csv' => ['CSV', 'For other tools']] as $format => [$label, $hint])
                        <a href="{{ route('lead-portal.export', [$dashboard->slug, $format, ...$exportQuery]) }}" @click="open = false" class="block px-3 py-2 rounded-lg hover:bg-blue-50">
                            <span class="block text-sm font-semibold">{{ $label }}</span><span class="block text-[11px] text-[#7C8FAC]">{{ $hint }}</span>
                        </a>
                    @endforeach
                </div>
            </div>
        </div>
    </div>

    {{-- The one filter row that scopes everything below, as on Reports --}}
    <div class="glass-card lp-filtercard p-3 sm:p-4">
        <div class="lp-filters grid-cols-2 md:grid-cols-3 xl:grid-cols-6">
            <div><label class="lp-label" for="ov-range">Date range</label>
                <select id="ov-range" wire:model.live="range" class="lp-input font-semibold">
                    @foreach (LeadDateRange::PRESETS as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach
                    <option value="custom">Custom dates</option>
                </select></div>
            <div><label class="lp-label" for="ov-from">From</label><input id="ov-from" type="date" wire:model.live="from" class="lp-input"></div>
            <div><label class="lp-label" for="ov-to">To</label><input id="ov-to" type="date" wire:model.live="to" class="lp-input"></div>
            <div><label class="lp-label" for="ov-urlsource">{{ LeadDashboardLead::EXTRA_COLUMNS['url_lead_source'] }}</label>
                <select id="ov-urlsource" wire:model.live="urlsource" class="lp-input"><option value="">All</option>@foreach ($urlSources as $s)<option value="{{ $s }}">{{ $s }}</option>@endforeach<option value="none">No leadsource tag</option></select></div>
            <div><label class="lp-label" for="ov-channel">Channel</label>
                <select id="ov-channel" wire:model.live="channel" class="lp-input"><option value="">All</option>@foreach ($channels as $c)<option value="{{ $c }}">{{ $c }}</option>@endforeach<option value="none">Added by hand / imported</option></select></div>
            @if ($me->seesAllLeads())
                <div><label class="lp-label" for="ov-assigned">Sales person</label>
                    <select id="ov-assigned" wire:model.live="assigned" class="lp-input"><option value="">Everyone</option>@foreach ($team as $member)<option value="{{ $member->id }}">{{ $member->name }}</option>@endforeach<option value="none">Not assigned</option></select></div>
            @endif
        </div>
        @if ($filters)
            <div class="flex items-center gap-2 mt-3 text-xs text-[#5A6A85]">
                <span>Showing only leads matching the filters above.</span>
                <button wire:click="clearFilters" class="font-semibold text-[#5D87FF] hover:underline">Clear filters</button>
            </div>
        @endif
    </div>

    <div wire:loading.class="opacity-60" class="space-y-6 transition-opacity">

    {{-- KPIs, named after the sheet's columns and options: the number, its change on the period before, its trend --}}
    <div class="grid grid-cols-2 sm:grid-cols-3 xl:grid-cols-5 gap-3">
        @foreach ([
            ['Total leads', $k['total'], $delta($rk['total'], $rp['total']), $k['today'] ? $k['today'] . ' today' : 'in this period', [], 'total', $series[0]],
            ['Leads Quality (MQL): Qualified', $k['mql'], $delta($rk['mql'], $rp['mql']), $pct($k['mql']) . ' of leads', ['quality' => 'qualified'], 'mql', $series[1]],
            ['SQL: Qualified', $k['sql'], $delta($rk['sql'], $rp['sql']), $pct($k['sql']) . ' of leads', ['sql' => 'qualified'], 'sql', $series[4]],
            ['Converted: Yes', $k['converted'], $delta($rk['won'], $rp['won']), $k['conversion'] . '% conversion', ['converted' => 'yes'], 'won', $series[2]],
            ['Followup Required: Yes', $k['followup_required'], null, $k['followups_due'] . ' follow-up ' . ($k['followups_due'] === 1 ? 'date' : 'dates') . ' due', ['followup' => 'yes'], null, $series[3]],
        ] as [$label, $value, $change, $sub, $filter, $sparkKey, $colour])
            <a href="{{ $leadsUrl([...$filter, 'from' => $from, 'to' => $to]) }}" wire:navigate
               class="glass-card p-4 flex flex-col hover:border-[#5D87FF] hover:shadow-md transition group">
                <p class="flex items-start gap-1.5 text-[11px] font-bold uppercase tracking-wider text-[#7C8FAC] leading-4 min-h-[32px]">
                    <span class="w-2 h-2 rounded-full mt-[3px] shrink-0" style="background: {{ $colour }}"></span>{{ $label }}
                </p>
                <div class="flex items-baseline gap-2 mt-2">
                    <span class="text-[28px] leading-none font-extrabold text-[#2A3547]" style="font-variant-numeric: tabular-nums">{{ number_format($value) }}</span>
                    @if ($change)
                        <span class="inline-flex items-center gap-0.5 text-[11px] font-bold px-1.5 py-0.5 rounded-md {{ $change['value'] > 0 ? 'bg-emerald-50 text-emerald-700' : ($change['value'] < 0 ? 'bg-rose-50 text-rose-700' : 'bg-[#F2F5F9] text-[#5A6A85]') }}"
                              title="Against {{ $prevLabel }}">
                            @if ($change['value'] > 0)<svg class="w-2.5 h-2.5" fill="currentColor" viewBox="0 0 20 20" aria-label="up"><path d="M10 4l6 8H4z"/></svg>@elseif ($change['value'] < 0)<svg class="w-2.5 h-2.5" fill="currentColor" viewBox="0 0 20 20" aria-label="down"><path d="M10 16l6-8H4z"/></svg>@endif
                            {{ $change['text'] }}
                        </span>
                    @endif
                </div>
                <p class="text-xs text-[#7C8FAC] mt-1">{{ $sub }}</p>
                <div class="mt-auto pt-3">
                    @if ($sparkKey)
                        <x-lead-portal.sparkline :values="$spark($sparkKey)" :colour="$colour" />
                    @elseif ($k['followups_due'])
                        <span class="inline-flex items-center gap-1 text-[11px] font-bold text-amber-700 bg-amber-50 rounded-md px-2 py-1">
                            <svg class="w-3 h-3" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                            Due today or earlier
                        </span>
                    @endif
                </div>
            </a>
        @endforeach
    </div>

    {{-- Leads over time, the full width --}}
    @php
        $n = count($buckets);
        // A rounded top for the axis with four steps
        $step = 1;
        foreach ([1, 2, 5, 10, 20, 25, 50, 100, 200, 250, 500, 1000, 2000, 5000, 10000] as $s) { $step = $s; if ($s * 4 >= $ot['max']) { break; } }
        $top = $step * 4;
        $x = fn (int $i) => $n > 1 ? $i / ($n - 1) * 100 : 50;
        $y = fn ($v) => 100 - $v / $top * 100;
        $line = fn (string $key) => collect($buckets)->map(fn ($b, $i) => round($x($i) * 10, 2) . ',' . round($y($b[$key]) * 2.6, 2))->implode(' ');
        $lines = [['total', 'Leads', $series[0]], ['mql', 'MQL Qualified', $series[1]], ['sql', 'SQL Qualified', $series[4]], ['won', 'Converted', $series[2]]];
        $every = max(1, (int) ceil($n / 7));
        $unitWord = $ot['unit'];
        $leadChange = $delta($rk['total'], $rp['total']);
    @endphp
    <div>
        <div class="glass-card p-5" wire:key="trend-{{ $from }}-{{ $to }}" x-data="{ i: null, b: @js($buckets), top: {{ $top }}, n: {{ $n }} }">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <h2 class="text-sm font-bold">Leads over time</h2>
                    <p class="text-xs text-[#7C8FAC] mt-0.5">Per {{ $unitWord }}, by the sheet's Date</p>
                </div>
                <ul class="flex flex-wrap items-center gap-x-4 gap-y-1 text-xs text-[#2A3547]">
                    @foreach ($lines as [$key, $label, $colour])
                        <li class="flex items-center gap-1.5"><span class="w-3.5 h-[3px] rounded-full" style="background: {{ $colour }}"></span>{{ $label }}</li>
                    @endforeach
                    <li class="flex items-center gap-1.5"><span class="w-3.5 border-t-2 border-dashed border-[#B4B2A9]"></span>Previous period</li>
                </ul>
            </div>

            <div class="flex flex-wrap items-baseline gap-x-6 gap-y-1 mt-3 mb-4">
                <p class="flex items-baseline gap-2">
                    <span class="text-3xl font-extrabold text-[#2A3547]" style="font-variant-numeric: tabular-nums">{{ number_format($rk['total']) }}</span>
                    <span class="text-sm text-[#5A6A85]">{{ $rk['total'] === 1 ? 'lead' : 'leads' }}</span>
                    @if ($leadChange)
                        <span class="text-xs font-bold {{ $leadChange['value'] > 0 ? 'text-emerald-700' : ($leadChange['value'] < 0 ? 'text-rose-700' : 'text-[#5A6A85]') }}">{{ $leadChange['text'] }}</span>
                        <span class="text-xs text-[#7C8FAC]">vs {{ number_format($rp['total']) }} before</span>
                    @endif
                </p>
                <p class="text-sm text-[#5A6A85]"><strong class="text-[#2A3547]" style="font-variant-numeric: tabular-nums">{{ $rk['per_day'] }}</strong> a day on average</p>
                <p class="text-sm text-[#5A6A85]"><strong class="text-[#2A3547]" style="font-variant-numeric: tabular-nums">{{ $rk['conversion'] }}%</strong> converted</p>
            </div>

            <div class="flex gap-2">
                <div class="relative w-7 shrink-0 h-[260px] text-[11px] text-[#7C8FAC]" style="font-variant-numeric: tabular-nums" aria-hidden="true">
                    @foreach ([0, 1, 2, 3, 4] as $t)
                        <span class="absolute right-0 -translate-y-1/2" style="top: {{ 100 - $t * 25 }}%">{{ $step * $t }}</span>
                    @endforeach
                </div>
                <div class="flex-1 min-w-0">
                    <div class="relative h-[260px]" x-on:mouseleave="i = null" role="img"
                         aria-label="Leads over time: {{ $rk['total'] }} leads, {{ $rk['mql'] }} MQL Qualified, {{ $rk['sql'] }} SQL Qualified, {{ $rk['won'] }} converted. The figures per {{ $unitWord }} are in the table under the chart.">
                        @foreach ([0, 1, 2, 3, 4] as $t)
                            <div class="absolute inset-x-0 h-px {{ $t === 0 ? 'bg-[#C9D3E3]' : 'bg-[#EEF1F6]' }}" style="top: {{ 100 - $t * 25 }}%"></div>
                        @endforeach
                        <svg class="absolute inset-0 w-full h-full overflow-visible" viewBox="0 0 1000 260" preserveAspectRatio="none" aria-hidden="true">
                            <defs>
                                <linearGradient id="ov-leads-fill" x1="0" y1="0" x2="0" y2="1">
                                    <stop offset="0%" stop-color="{{ $series[0] }}" stop-opacity="0.20"/>
                                    <stop offset="100%" stop-color="{{ $series[0] }}" stop-opacity="0"/>
                                </linearGradient>
                            </defs>
                            @if ($n > 1)
                                <polygon points="0,260 {{ $line('total') }} 1000,260" fill="url(#ov-leads-fill)"/>
                            @endif
                            <polyline points="{{ $line('prev') }}" fill="none" stroke="#B4B2A9" stroke-width="1.5" stroke-dasharray="5 4" stroke-linejoin="round" vector-effect="non-scaling-stroke"/>
                            @foreach (array_reverse($lines) as [$key, $label, $colour])
                                <polyline points="{{ $line($key) }}" fill="none" stroke="{{ $colour }}" stroke-width="{{ $key === 'total' ? 2.5 : 2 }}" stroke-linejoin="round" stroke-linecap="round" vector-effect="non-scaling-stroke"/>
                            @endforeach
                        </svg>
                        {{-- Points: on every day when there are few; otherwise where leads came in --}}
                        @foreach ($buckets as $idx => $bucket)
                            @foreach ($lines as [$key, $label, $colour])
                                @if ($n <= 14 || $bucket[$key] > 0)
                                    <span class="absolute w-2 h-2 rounded-full -translate-x-1/2 -translate-y-1/2 ring-2 ring-white pointer-events-none" style="left: {{ $x($idx) }}%; top: {{ $y($bucket[$key]) }}%; background: {{ $colour }}"></span>
                                @endif
                            @endforeach
                        @endforeach
                        {{-- Crosshair and tooltip --}}
                        <template x-if="i !== null">
                            <div class="absolute inset-0 pointer-events-none">
                                <div class="absolute top-0 bottom-0 w-px bg-[#7C8FAC]/50" :style="`left: ${n > 1 ? i / (n - 1) * 100 : 50}%`"></div>
                                @foreach ($lines as [$key, $label, $colour])
                                    <span class="absolute w-3 h-3 rounded-full -translate-x-1/2 -translate-y-1/2 ring-2 ring-white shadow" :style="`left: ${n > 1 ? i / (n - 1) * 100 : 50}%; top: ${100 - b[i].{{ $key }} / top * 100}%; background: {{ $colour }}`"></span>
                                @endforeach
                                <div class="absolute top-1 z-10 min-w-[180px] bg-white border border-[#DFE5EF] shadow-lg rounded-xl px-3 py-2.5 text-xs"
                                     :style="(n > 1 ? i / (n - 1) : 0.5) > 0.6 ? `right: ${100 - (n > 1 ? i / (n - 1) * 100 : 50) + 2}%` : `left: ${(n > 1 ? i / (n - 1) * 100 : 50) + 2}%`">
                                    <p class="font-bold text-[#2A3547] mb-1.5" x-text="b[i].long"></p>
                                    @foreach ($lines as [$key, $label, $colour])
                                        <p class="flex items-center gap-2 text-[#5A6A85] py-0.5"><span class="w-2 h-2 rounded-full" style="background: {{ $colour }}"></span>{{ $label }}<span class="ml-auto font-bold text-[#2A3547]" style="font-variant-numeric: tabular-nums" x-text="b[i].{{ $key }}"></span></p>
                                    @endforeach
                                    <p class="flex items-center gap-2 text-[#5A6A85] py-0.5 border-t border-[#EEF1F6] mt-1 pt-1.5"><span class="w-2 h-2 rounded-full bg-[#B4B2A9]"></span>Previous period<span class="ml-auto font-bold text-[#2A3547]" style="font-variant-numeric: tabular-nums" x-text="b[i].prev"></span></p>
                                </div>
                            </div>
                        </template>
                        {{-- Hover targets, one per {{ $unitWord }}, centred on its point --}}
                        <div class="absolute inset-y-0 flex" style="left: {{ $n > 1 ? -50 / ($n - 1) : 0 }}%; right: {{ $n > 1 ? -50 / ($n - 1) : 0 }}%">
                            @foreach ($buckets as $idx => $bucket)
                                <div class="flex-1 h-full" x-on:mouseenter="i = {{ $idx }}" x-on:click="i = {{ $idx }}"></div>
                            @endforeach
                        </div>
                    </div>
                    <div class="relative h-6 mt-2 text-[11px] text-[#7C8FAC]">
                        @foreach ($buckets as $idx => $bucket)
                            @if ($idx % $every === 0 || $idx === $n - 1)
                                @if ($idx === $n - 1 || $n - 1 - $idx >= $every / 2)
                                    <span class="absolute whitespace-nowrap {{ $idx === 0 ? '' : ($idx === $n - 1 ? '-translate-x-full' : '-translate-x-1/2') }}" style="left: {{ $x($idx) }}%">{{ $bucket['label'] }}</span>
                                @endif
                            @endif
                        @endforeach
                    </div>
                </div>
            </div>
            <details class="mt-2">
                <summary class="text-xs font-semibold text-[#5D87FF] cursor-pointer">Show as a table</summary>
                <div class="overflow-x-auto mt-2 max-h-72 lp-scroll">
                    <table class="w-full text-sm" style="font-variant-numeric: tabular-nums">
                        <thead><tr class="border-b border-[#EAEFF4] text-[11px] uppercase tracking-wider text-[#7C8FAC]"><th class="text-left py-2 pr-3">{{ ucfirst($unitWord) }}</th><th class="text-right px-3">Leads</th><th class="text-right px-3">MQL Qualified</th><th class="text-right px-3">SQL Qualified</th><th class="text-right px-3">Converted</th><th class="text-right pl-3">Previous period</th></tr></thead>
                        <tbody class="divide-y divide-[#F1F4F8]">
                            @foreach ($buckets as $bucket)
                                <tr><td class="py-1.5 pr-3">{{ $bucket['long'] }}</td><td class="text-right px-3 font-semibold">{{ $bucket['total'] }}</td><td class="text-right px-3">{{ $bucket['mql'] }}</td><td class="text-right px-3">{{ $bucket['sql'] }}</td><td class="text-right px-3">{{ $bucket['won'] }}</td><td class="text-right pl-3 text-[#7C8FAC]">{{ $bucket['prev'] }}</td></tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </details>
        </div>

    </div>

    {{-- The sheet's three qualification columns, in the sheet's order: MQL, SQL, Converted --}}
        @php
            $mixParts = fn (array $mix, string $param, array $links) => collect($mix['parts'])->values()->map(fn ($part, $i) => [
                'label' => $part['label'],
                'value' => $part['value'],
                'colour' => $part['key'] === 'blank' ? $blank : $series[$i],
                'url' => isset($links[$part['key']]) ? $leadsUrl([$param => $links[$part['key']], 'from' => $from, 'to' => $to]) : null,
            ])->all();
        @endphp
    <div class="grid grid-cols-1 xl:grid-cols-3 gap-4">
        <x-lead-portal.donut-chart title="Leads Quality (MQL)" help="Marketing qualified or not, for the leads in these dates" :parts="$mixParts($report['quality'], 'quality', ['qualified' => 'qualified', 'non_qualified' => 'non_qualified', 'blank' => 'none'])" />
        <x-lead-portal.donut-chart title="SQL" help="Sales qualified or not, for the leads in these dates" :parts="$mixParts($report['sql'], 'sql', ['qualified' => 'qualified', 'non_qualified' => 'non_qualified'])" />
        <x-lead-portal.donut-chart title="Converted (Yes No)" help="Where the leads in these dates stand" :parts="$mixParts($report['converted'], 'converted', ['yes' => 'yes', 'no' => 'no', 'in_progress' => 'in_progress', 'future_prospect' => 'future_prospect'])" />
    </div>

    {{-- Where leads come from and which ones convert: one chart per sheet column --}}
    @php
        // A name links to its leads on the sheet; the "not set" rows link to the blanks where the sheet can filter them
        $to_link = fn (string $param, array $blanks) => fn (array $row) => array_key_exists($row['label'], $blanks)
            ? ($blanks[$row['label']] === null ? null : $leadsUrl([$param => $blanks[$row['label']], 'from' => $from, 'to' => $to]))
            : $leadsUrl([$param => $row['label'], 'from' => $from, 'to' => $to]);
    @endphp
    <div class="grid grid-cols-1 xl:grid-cols-2 gap-4">
        {{-- From lead to customer --}}
        <div class="glass-card p-5">
            <h2 class="text-sm font-bold">Funnel</h2>
            <p class="text-xs text-[#7C8FAC] mt-0.5 mb-5">From lead to customer, and how many moved on at each step</p>
            @php $funnel = [['Leads', $k['total'], '#86b6ef', []], ['Qualified (MQL)', $k['mql'], '#3987e5', ['quality' => 'qualified']], ['SQL Qualified', $k['sql'], '#256abf', ['sql' => 'qualified']], ['Converted', $k['converted'], '#184f95', ['converted' => 'yes']]]; @endphp
            <div>
                @foreach ($funnel as $i => [$label, $value, $colour, $filter])
                    @if ($i)
                        @php $before = $funnel[$i - 1][1]; @endphp
                        <p class="flex items-center justify-center gap-1 text-[11px] text-[#7C8FAC] py-1" style="font-variant-numeric: tabular-nums">
                            <svg class="w-3 h-3" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M12 5v14m0 0l-5-5m5 5l5-5"/></svg>
                            {{ $before ? round($value / $before * 100) : 0 }}% moved on
                        </p>
                    @endif
                    <a href="{{ $leadsUrl([...$filter, 'from' => $from, 'to' => $to]) }}" wire:navigate class="block group" title="{{ $label }}: {{ $value }} ({{ $pct($value) }} of leads)">
                        <div class="flex items-center justify-between text-xs mb-1">
                            <span class="font-semibold text-[#2A3547] group-hover:text-[#5D87FF]">{{ $label }}</span>
                            <span class="text-[#5A6A85]" style="font-variant-numeric: tabular-nums"><b class="text-[#2A3547]">{{ number_format($value) }}</b> · {{ $pct($value) }}</span>
                        </div>
                        <div class="flex h-8 rounded-[6px] bg-[#F5F7FA]">
                            @if ($value > 0)
                                <div class="h-full rounded-[6px] transition group-hover:brightness-110" style="background: {{ $colour }}; width: {{ max(3, $value / max(1, $k['total']) * 100) }}%"></div>
                            @endif
                        </div>
                    </a>
                @endforeach
            </div>
        </div>
        @foreach ([
            ['By ' . LeadDashboardLead::EXTRA_COLUMNS['url_lead_source'], 'The ?leadsource= tag of the landing page link. "No leadsource tag": sent from a link without one (or added by hand, imported, a test lead)', $stats['byUrlSource'], $to_link('urlsource', ['No leadsource tag' => 'none'])],
            ['By channel', 'Google Ads, Meta Ads, organic search, direct…: worked out from the visit', $stats['byChannel'], $to_link('channel', ['Added by hand / imported' => 'none'])],
            ['By Lead Source', 'The sheet\'s Lead Source column', $stats['bySource'], $to_link('source', ['Not set' => null])],
            ['By Assigned To (Sales Person)', null, $stats['byAssigned'], $to_link('assigned', ['Not assigned' => 'none'])],
            ['By campaign (utm_campaign)', null, $stats['byCampaign'], $to_link('campaign', ['No campaign' => 'none'])],
            ['By landing page', 'Without the ?… part of the link', $stats['byLandingPage'], $to_link('landing', ['Unknown' => null])],
        ] as [$title, $help, $rows, $link])
            <x-lead-portal.breakdown-chart :title="$title" :help="$help" :rows="$rows" :link="$link" />
        @endforeach
    </div>

    </div>
</div>
