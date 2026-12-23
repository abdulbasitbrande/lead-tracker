<?php

use App\Livewire\LeadPortal\ResolvesLeadDashboard;
use App\Models\LeadDashboardLead;
use App\Services\LeadDashboard\LeadDateRange;
use App\Services\LeadDashboard\LeadReport;
use Livewire\Attributes\Layout;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/**
 * Client lead dashboard Reports: charts and insights for a date range (last 7 days to start with), compared with
 * the same number of days before it. Numbers come from App\Services\LeadDashboard\LeadReport; every chart has its
 * figures in a table or list beside it, and names link to those leads on the sheet.
 */
new #[Layout('layouts.lead-portal')] class extends Component {
    use ResolvesLeadDashboard;

    #[Url(except: '7')] public string $range = '7';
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
            $this->range = '7';
        }
        if ($this->range === 'custom' && ! LeadDateRange::date($this->from)) {
            $this->range = '7';
        }
        if (! $this->leadUser()->seesAllLeads()) {
            $this->assigned = '';
        }
        $this->fillDates();
    }

    /** The From / To boxes always show the dates being reported on */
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
    public function refreshReport(): void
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
            'report' => LeadReport::build($dashboard->id, $from, $to, $user, $filters),
            'filters' => array_filter($filters),
            'urlSources' => (clone $base)->whereNotNull('url_lead_source')->where('url_lead_source', '!=', '')->distinct()->orderBy('url_lead_source')->pluck('url_lead_source'),
            'channels' => (clone $base)->whereNotNull('channel')->distinct()->orderBy('channel')->pluck('channel'),
            'team' => $user->seesAllLeads() ? $this->salesTeam() : collect(),
        ];
    }

    public function rendering($view): void
    {
        $view->title('Reports');
    }
}; ?>

@php
    $k = $report['kpis'];
    $p = $report['prev'];
    $from = $report['from']->toDateString();
    $to = $report['to']->toDateString();
    $days = $report['from']->diffInDays($report['to']) + 1;
    // The sheet, showing these dates and the report's filters plus $extra
    $leadsUrl = fn (array $extra = []) => route('lead-portal.leads.index', [$dashboard->slug, 'from' => $from, 'to' => $to, ...$filters, ...$extra]);
    // Categorical slots in fixed order (one hue per option, never by rank); blank is the neutral gray
    $series = ['#2a78d6', '#7835d5', '#1baf7a', '#eda100', '#e87ba4', '#008300', '#0b9bb5', '#e34948'];
    $blank = '#d6d5d0';
    $ramp = ['#cde2fb', '#9ec5f4', '#6da7ec', '#3987e5', '#256abf', '#184f95'];
    $delta = function ($now, $before, bool $points = false) {
        if ($points) {
            $d = round($now - $before, 1);

            return $before == 0 && $now == 0 ? null : ['value' => $d, 'text' => ($d > 0 ? '+' : '') . $d . ' pts'];
        }
        $c = LeadReport::change($now, $before);

        return $c === null ? null : ['value' => $c, 'text' => ($c > 0 ? '+' : '') . $c . '%'];
    };
    $breakdownTitles = [
        'url_source' => [LeadDashboardLead::EXTRA_COLUMNS['url_lead_source'], 'The ?leadsource= tag of the landing page link. "No leadsource tag": sent from a link without one (or added by hand, imported, a test lead)', 'urlsource', 'No leadsource tag', 'none'],
        'channel' => ['Channel', 'Worked out from ad click IDs, UTM tags and the referrer', 'channel', 'Added by hand / imported', 'none'],
        'lead_source' => [LeadDashboardLead::SHEET_COLUMNS['lead_source'], 'The sheet\'s Lead Source column', 'source', 'Not set', null],
        'service' => [LeadDashboardLead::SHEET_COLUMNS['service_interest'], null, 'search', 'Not set', null],
        'campaign' => ['Campaign (utm_campaign)', null, 'campaign', 'No campaign', 'none'],
        'landing_page' => [LeadDashboardLead::EXTRA_COLUMNS['landing_page_url'], 'The landing page the lead was sent from', 'landing', 'Unknown', null],
        'form' => ['Form', 'Which form on the landing page it was sent from (popup, footer…)', 'formname', 'Not known', 'none'],
    ];
@endphp

<div class="space-y-5">
    <style>
        .rp-num { font-variant-numeric: tabular-nums; }
        .rp-th { font-size: 11px; font-weight: 700; color: #7C8FAC; text-transform: uppercase; letter-spacing: .05em; }
        .rp-row:hover { background: #FAFBFF; }
    </style>

    {{-- Header and the one filter row that scopes every chart --}}
    <div class="flex flex-col lg:flex-row lg:items-end justify-between gap-4">
        <div>
            <h1 class="text-3xl font-bold tracking-tight text-gray-900">Reports</h1>
            <p class="text-[15px] text-[var(--text-secondary)] mt-1 font-medium">
                {{ LeadDateRange::label($report['from'], $report['to']) }}
                <span class="text-[#7C8FAC]">· compared with {{ LeadDateRange::label($report['prevFrom'], $report['prevTo']) }}</span>
            </p>
        </div>
        <a href="{{ $leadsUrl() }}" wire:navigate class="lp-btn lp-btn-light self-start lg:self-auto">See these leads on the sheet</a>
    </div>

    <div class="glass-card lp-filtercard p-3 sm:p-4">
        <div class="lp-filters grid-cols-2 md:grid-cols-3 xl:grid-cols-6">
            <div><label class="lp-label" for="rp-range">Date range</label>
                <select id="rp-range" wire:model.live="range" class="lp-input font-semibold">
                    @foreach (LeadDateRange::PRESETS as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach
                    <option value="custom">Custom dates</option>
                </select></div>
            <div><label class="lp-label" for="rp-from">From</label><input id="rp-from" type="date" wire:model.live="from" class="lp-input"></div>
            <div><label class="lp-label" for="rp-to">To</label><input id="rp-to" type="date" wire:model.live="to" class="lp-input"></div>
            <div><label class="lp-label">{{ LeadDashboardLead::EXTRA_COLUMNS['url_lead_source'] }}</label>
                <select wire:model.live="urlsource" class="lp-input"><option value="">All</option>@foreach ($urlSources as $s)<option value="{{ $s }}">{{ $s }}</option>@endforeach<option value="none">No leadsource tag</option></select></div>
            <div><label class="lp-label">Channel</label>
                <select wire:model.live="channel" class="lp-input"><option value="">All</option>@foreach ($channels as $c)<option value="{{ $c }}">{{ $c }}</option>@endforeach<option value="none">Added by hand / imported</option></select></div>
            @if ($me->seesAllLeads())
                <div><label class="lp-label">Sales person</label>
                    <select wire:model.live="assigned" class="lp-input"><option value="">Everyone</option>@foreach ($team as $member)<option value="{{ $member->id }}">{{ $member->name }}</option>@endforeach<option value="none">Not assigned</option></select></div>
            @endif
        </div>
        @if ($filters)
            <div class="flex items-center gap-2 mt-3 text-xs text-[#5A6A85]">
                <span>Showing only leads matching the filters above.</span>
                <button wire:click="clearFilters" class="font-semibold text-[#5D87FF] hover:underline">Clear filters</button>
            </div>
        @endif
    </div>

    <div wire:loading.class="opacity-60" class="space-y-5 transition-opacity">

    {{-- What stands out --}}
    <div class="glass-card p-5">
        <h2 class="text-sm font-bold mb-3">What stands out</h2>
        <ul class="space-y-2">
            @foreach ($report['insights'] as $insight)
                <li class="flex items-start gap-2.5 text-sm">
                    @if ($insight['tone'] === 'good')
                        <svg class="w-4 h-4 mt-0.5 shrink-0 text-emerald-600" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-label="Good"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7"/></svg>
                    @elseif ($insight['tone'] === 'warning')
                        <svg class="w-4 h-4 mt-0.5 shrink-0 text-amber-600" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-label="Needs attention"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M12 9v4m0 4h.01M10.3 3.9L1.8 18a2 2 0 001.7 3h17a2 2 0 001.7-3L13.7 3.9a2 2 0 00-3.4 0z"/></svg>
                    @else
                        <svg class="w-4 h-4 mt-0.5 shrink-0 text-[#5D87FF]" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-label="Note"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                    @endif
                    <span class="text-[#2A3547]">{{ $insight['text'] }}
                        @isset($insight['filter'])<a href="{{ $leadsUrl($insight['filter']) }}" wire:navigate class="font-semibold text-[#5D87FF] hover:underline whitespace-nowrap ml-1">See leads</a>@endisset
                    </span>
                </li>
            @endforeach
        </ul>
    </div>

    {{-- Headline numbers, against the previous period --}}
    <div class="grid grid-cols-2 md:grid-cols-3 xl:grid-cols-6 gap-3">
        @foreach ([
            ['Leads', number_format($k['total']), $delta($k['total'], $p['total']), 'previous: ' . $p['total'], $leadsUrl()],
            ['MQL Qualified', number_format($k['mql']), $delta($k['mql'], $p['mql']), $k['mql_rate'] . '% of leads', $leadsUrl(['quality' => 'qualified'])],
            ['SQL Qualified', number_format($k['sql']), $delta($k['sql'], $p['sql']), $k['sql_rate'] . '% of leads', $leadsUrl(['sql' => 'qualified'])],
            ['Converted', number_format($k['won']), $delta($k['won'], $p['won']), 'previous: ' . $p['won'], $leadsUrl(['converted' => 'yes'])],
            ['Conversion rate', $k['conversion'] . '%', $delta($k['conversion'], $p['conversion'], true), 'previous: ' . $p['conversion'] . '%', null],
            ['First update (median)', LeadReport::duration($report['speed']['median_minutes']), null, $report['speed']['worked'] ? $report['speed']['within_hour_rate'] . '% within an hour' : 'no landing page leads updated yet', null],
        ] as [$label, $value, $change, $sub, $url])
            @php $tag = $url ? 'a' : 'div'; @endphp
            <{{ $tag }} @if ($url) href="{{ $url }}" wire:navigate @endif class="glass-card p-4 block {{ $url ? 'hover:border-[#5D87FF] transition' : '' }}">
                <p class="text-xs font-semibold text-[#5A6A85]">{{ $label }}</p>
                <p class="text-[28px] leading-tight font-bold text-[#2A3547] mt-1">{{ $value }}</p>
                <p class="text-xs mt-1 flex flex-wrap items-center gap-x-2">
                    @if ($change)
                        <span class="inline-flex items-center gap-0.5 font-bold {{ $change['value'] > 0 ? 'text-emerald-700' : ($change['value'] < 0 ? 'text-rose-700' : 'text-[#5A6A85]') }}">
                            @if ($change['value'] > 0)<svg class="w-3 h-3" fill="currentColor" viewBox="0 0 20 20" aria-label="up"><path d="M10 4l6 8H4z"/></svg>@elseif ($change['value'] < 0)<svg class="w-3 h-3" fill="currentColor" viewBox="0 0 20 20" aria-label="down"><path d="M10 16l6-8H4z"/></svg>@endif
                            {{ $change['text'] }}
                        </span>
                    @endif
                    <span class="text-[#7C8FAC]">{{ $sub }}</span>
                </p>
            </{{ $tag }}>
        @endforeach
    </div>

    {{-- Leads over time --}}
    @php
        $ot = $report['overTime'];
        $buckets = $ot['buckets'];
        $n = count($buckets);
        // A rounded top for the axis: 1, 2, 5 × 10^n, with four steps
        $raw = $ot['max'];
        $step = 1;
        foreach ([1, 2, 5, 10, 20, 25, 50, 100, 200, 250, 500, 1000, 2000, 5000, 10000] as $s) { if ($s * 4 >= $raw) { $step = $s; break; } $step = $s; }
        $top = max(4, $step * 4);
        $x = fn (int $i) => $n ? ($i + 0.5) / $n * 100 : 50;
        $y = fn ($v) => 100 - $v / $top * 100;
        $line = fn (string $key) => collect($buckets)->map(fn ($b, $i) => round($x($i) * 10, 2) . ',' . round($y($b[$key]) * 2.4, 2))->implode(' ');
        $lines = [['total', 'Leads', $series[0]], ['mql', 'MQL Qualified', $series[1]], ['won', 'Converted', $series[2]]];
        $every = max(1, (int) ceil($n / 8));
        $unitWord = ['day' => 'day', 'week' => 'week', 'month' => 'month'][$ot['unit']];
    @endphp
    <div class="glass-card p-5" wire:key="over-time-{{ $from }}-{{ $to }}-{{ md5(json_encode($filters)) }}"
         x-data="{ i: null, b: @js($buckets), top: {{ $top }} }">
        <div class="flex flex-wrap items-start justify-between gap-3 mb-4">
            <div>
                <h2 class="text-sm font-bold">Leads over time</h2>
                <p class="text-xs text-[#7C8FAC] mt-0.5">Per {{ $unitWord }}, by the sheet's Date. The gray line is {{ LeadDateRange::label($report['prevFrom'], $report['prevTo']) }}, lined up day by day.</p>
            </div>
            <ul class="flex flex-wrap items-center gap-x-4 gap-y-1 text-xs text-[#2A3547]">
                @foreach ($lines as [$key, $label, $colour])
                    <li class="flex items-center gap-1.5"><span class="w-3 h-[3px] rounded-full" style="background: {{ $colour }}"></span>{{ $label }}</li>
                @endforeach
                <li class="flex items-center gap-1.5"><span class="w-3 h-[3px] rounded-full bg-[#B4B2A9]"></span>Leads, previous period</li>
            </ul>
        </div>
        <div class="flex gap-2">
            {{-- y axis --}}
            <div class="relative w-8 shrink-0 h-[240px] text-[11px] text-[#7C8FAC] rp-num">
                @foreach ([0, 1, 2, 3, 4] as $t)
                    <span class="absolute right-0 -translate-y-1/2" style="top: {{ 100 - $t * 25 }}%">{{ $step * $t }}</span>
                @endforeach
            </div>
            <div class="flex-1 min-w-0">
                <div class="relative h-[240px]" x-on:mouseleave="i = null">
                    {{-- grid --}}
                    @foreach ([0, 1, 2, 3, 4] as $t)
                        <div class="absolute inset-x-0 h-px {{ $t === 0 ? 'bg-[#C9D3E3]' : 'bg-[#EEF1F6]' }}" style="top: {{ 100 - $t * 25 }}%"></div>
                    @endforeach
                    <svg class="absolute inset-0 w-full h-full overflow-visible" viewBox="0 0 1000 240" preserveAspectRatio="none" aria-hidden="true">
                        <polyline points="{{ $line('prev') }}" fill="none" stroke="#B4B2A9" stroke-width="1.5" stroke-linejoin="round" stroke-linecap="round" vector-effect="non-scaling-stroke"/>
                        @foreach (array_reverse($lines) as [$key, $label, $colour])
                            <polyline points="{{ $line($key) }}" fill="none" stroke="{{ $colour }}" stroke-width="2" stroke-linejoin="round" stroke-linecap="round" vector-effect="non-scaling-stroke"/>
                        @endforeach
                    </svg>
                    {{-- Points: always when there are few, otherwise on hover --}}
                    @if ($n <= 14)
                        @foreach ($buckets as $idx => $bucket)
                            @foreach ($lines as [$key, $label, $colour])
                                <span class="absolute w-2 h-2 rounded-full -translate-x-1/2 -translate-y-1/2 ring-2 ring-white pointer-events-none" style="left: {{ $x($idx) }}%; top: {{ $y($bucket[$key]) }}%; background: {{ $colour }}"></span>
                            @endforeach
                        @endforeach
                    @endif
                    {{-- Crosshair and tooltip --}}
                    <template x-if="i !== null">
                        <div class="absolute inset-0 pointer-events-none">
                            <div class="absolute top-0 bottom-0 w-px bg-[#7C8FAC]/50" :style="`left: ${(i + 0.5) / b.length * 100}%`"></div>
                            @foreach ($lines as [$key, $label, $colour])
                                <span class="absolute w-2.5 h-2.5 rounded-full -translate-x-1/2 -translate-y-1/2 ring-2 ring-white" style="background: {{ $colour }}" :style="`left: ${(i + 0.5) / b.length * 100}%; top: ${100 - b[i].{{ $key }} / top * 100}%; background: {{ $colour }}`"></span>
                            @endforeach
                            <div class="absolute top-2 z-10 min-w-[170px] bg-white border border-[#DFE5EF] shadow-lg rounded-lg px-3 py-2 text-xs"
                                 :style="(i + 0.5) / b.length > 0.6 ? `right: ${100 - (i + 0.5) / b.length * 100 + 1.5}%` : `left: ${(i + 0.5) / b.length * 100 + 1.5}%`">
                                <p class="font-bold text-[#2A3547] mb-1" x-text="b[i].long"></p>
                                @foreach ($lines as [$key, $label, $colour])
                                    <p class="flex items-center gap-2 text-[#5A6A85]"><span class="w-2 h-2 rounded-full" style="background: {{ $colour }}"></span>{{ $label }}<span class="ml-auto font-bold text-[#2A3547] rp-num" x-text="b[i].{{ $key }}"></span></p>
                                @endforeach
                                <p class="flex items-center gap-2 text-[#5A6A85]"><span class="w-2 h-2 rounded-full bg-[#B4B2A9]"></span>Previous period<span class="ml-auto font-bold text-[#2A3547] rp-num" x-text="b[i].prev"></span></p>
                            </div>
                        </div>
                    </template>
                    {{-- Hover targets: one column per {{ $unitWord }} --}}
                    <div class="absolute inset-0 flex">
                        @foreach ($buckets as $idx => $bucket)
                            <div class="flex-1 h-full" x-on:mouseenter="i = {{ $idx }}" x-on:click="i = {{ $idx }}"></div>
                        @endforeach
                    </div>
                </div>
                {{-- x axis --}}
                <div class="relative h-6 mt-1 text-[11px] text-[#7C8FAC]">
                    @foreach ($buckets as $idx => $bucket)
                        @if ($idx % $every === 0)
                            <span class="absolute -translate-x-1/2 whitespace-nowrap" style="left: {{ $x($idx) }}%">{{ $bucket['label'] }}</span>
                        @endif
                    @endforeach
                </div>
            </div>
        </div>
        <details class="mt-3">
            <summary class="text-xs font-semibold text-[#5D87FF] cursor-pointer">Show as a table</summary>
            <div class="overflow-x-auto mt-2 max-h-72 lp-scroll">
                <table class="w-full text-sm rp-num">
                    <thead><tr class="border-b border-[#EAEFF4]"><th class="rp-th text-left py-2 pr-3">{{ ucfirst($unitWord) }}</th><th class="rp-th text-right px-3">Leads</th><th class="rp-th text-right px-3">MQL Qualified</th><th class="rp-th text-right px-3">Converted</th><th class="rp-th text-right pl-3">Previous period</th></tr></thead>
                    <tbody class="divide-y divide-[#F1F4F8]">
                        @foreach ($buckets as $bucket)
                            <tr><td class="py-1.5 pr-3">{{ $bucket['long'] }}</td><td class="text-right px-3 font-semibold">{{ $bucket['total'] }}</td><td class="text-right px-3">{{ $bucket['mql'] }}</td><td class="text-right px-3">{{ $bucket['won'] }}</td><td class="text-right pl-3 text-[#7C8FAC]">{{ $bucket['prev'] }}</td></tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </details>
    </div>

    <div class="grid grid-cols-1 xl:grid-cols-2 gap-5">
        {{-- Funnel --}}
        <div class="glass-card p-5">
            <h2 class="text-sm font-bold">From lead to customer</h2>
            <p class="text-xs text-[#7C8FAC] mt-0.5 mb-4">How many of the leads reached each step on the sheet.</p>
            @php $funnelTop = max(1, $report['funnel'][0]['value']); $funnelColours = ['#6da7ec', '#3987e5', '#256abf', '#184f95']; @endphp
            <div class="space-y-3">
                @foreach ($report['funnel'] as $i => $stage)
                    @php $prevStage = $i ? $report['funnel'][$i - 1]['value'] : null; @endphp
                    {{-- Phones: the step's name above its bar, and the figures wrap under the bar when they do not fit beside it --}}
                    <div class="grid grid-cols-1 sm:grid-cols-[110px_1fr] items-center gap-1 sm:gap-3">
                        <span class="text-sm font-semibold text-[#2A3547]">{{ $stage['label'] }}</span>
                        <div class="flex flex-wrap sm:flex-nowrap items-center gap-x-3 gap-y-1 min-w-0">
                            <div class="h-7 rounded-r-[4px] shrink-0" style="width: {{ max(0.5, $stage['value'] / $funnelTop * 75) }}%; background: {{ $funnelColours[$i] }}" title="{{ $stage['label'] }}: {{ $stage['value'] }}"></div>
                            <span class="text-sm sm:whitespace-nowrap rp-num"><strong>{{ number_format($stage['value']) }}</strong>
                                @if ($i)<span class="text-[#7C8FAC] text-xs">{{ $k['total'] ? round($stage['value'] / $k['total'] * 100, 1) : 0 }}% of leads{{ $prevStage ? ' · ' . round($stage['value'] / $prevStage * 100) . '% of ' . $report['funnel'][$i - 1]['label'] : '' }}</span>@endif
                            </span>
                        </div>
                    </div>
                @endforeach
            </div>
        </div>

        {{-- How the leads split over the sheet's dropdowns --}}
        <div class="glass-card p-5">
            <h2 class="text-sm font-bold">Where the leads stand</h2>
            <p class="text-xs text-[#7C8FAC] mt-0.5 mb-4">The sheet's dropdown columns, for the leads in these dates.</p>
            <div class="space-y-5">
                @foreach ([
                    [LeadDashboardLead::SHEET_COLUMNS['quality'], $report['quality'], 'quality', ['qualified' => 'qualified', 'non_qualified' => 'non_qualified', 'blank' => 'none']],
                    [LeadDashboardLead::SHEET_COLUMNS['sql_status'], $report['sql'], 'sql', ['qualified' => 'qualified', 'non_qualified' => 'non_qualified']],
                    [LeadDashboardLead::SHEET_COLUMNS['converted'], $report['converted'], 'converted', ['yes' => 'yes', 'no' => 'no', 'in_progress' => 'in_progress', 'future_prospect' => 'future_prospect']],
                ] as [$title, $mix, $param, $links])
                    <div>
                        <p class="text-xs font-bold text-[#2A3547] mb-2">{{ $title }}</p>
                        @if ($mix['total'])
                            <div class="flex h-3 gap-[2px]" role="img" aria-label="{{ $title }}: {{ collect($mix['parts'])->map(fn ($part) => $part['label'] . ' ' . $part['value'])->implode(', ') }}">
                                @foreach ($mix['parts'] as $i => $part)
                                    @if ($part['value'])
                                        <div class="h-full first:rounded-l-[4px] last:rounded-r-[4px]" style="flex: {{ $part['value'] }} 1 0; background: {{ $part['key'] === 'blank' ? $blank : $series[$i] }}" title="{{ $part['label'] }}: {{ $part['value'] }} ({{ round($part['value'] / $mix['total'] * 100) }}%)"></div>
                                    @endif
                                @endforeach
                            </div>
                        @else
                            <div class="h-3 rounded-[4px] bg-[#F1F4F8]"></div>
                        @endif
                        <ul class="flex flex-wrap gap-x-4 gap-y-1 mt-2 text-xs">
                            @foreach ($mix['parts'] as $i => $part)
                                <li class="flex items-center gap-1.5 text-[#5A6A85]">
                                    <span class="w-2.5 h-2.5 rounded-sm" style="background: {{ $part['key'] === 'blank' ? $blank : $series[$i] }}"></span>
                                    @if (isset($links[$part['key']]) && $part['value'])
                                        <a href="{{ $leadsUrl([$param => $links[$part['key']]]) }}" wire:navigate class="hover:text-[#5D87FF] hover:underline">{{ $part['label'] }}</a>
                                    @else
                                        {{ $part['label'] }}
                                    @endif
                                    <strong class="text-[#2A3547] rp-num">{{ $part['value'] }}</strong>
                                    <span class="rp-num">{{ $mix['total'] ? round($part['value'] / $mix['total'] * 100) : 0 }}%</span>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endforeach
            </div>
        </div>
    </div>

    {{-- Breakdowns: where the leads come from and which ones turn into customers --}}
    <div class="grid grid-cols-1 xl:grid-cols-2 gap-5">
        @foreach ($breakdownTitles as $key => [$title, $help, $param, $emptyLabel, $emptyValue])
            <x-lead-portal.breakdown-chart :title="'By ' . $title" :help="$help" :rows="$report['breakdowns'][$key]" :show="8"
                :link="fn (array $row) => $row['empty'] ? ($emptyValue === null ? null : $leadsUrl([$param => $emptyValue])) : $leadsUrl([$param => $row['label']])" />
        @endforeach
    </div>

    {{-- Sales team --}}
    @if ($me->seesAllLeads())
        <div class="glass-card overflow-hidden">
            <div class="px-5 pt-4 pb-3">
                <h2 class="text-sm font-bold">Sales team</h2>
                <p class="text-xs text-[#7C8FAC] mt-0.5">By Assigned To (Sales Person). Worked = updated on the sheet. First update = from a landing page lead arriving to its first update (median).</p>
            </div>
            @if ($report['team']->isEmpty())
                <p class="px-5 pb-5 text-sm text-[#7C8FAC]">No leads in these dates.</p>
            @else
                <div class="overflow-x-auto">
                    <table class="w-full text-sm rp-num">
                        <thead>
                            <tr class="border-y border-[#EAEFF4] bg-[#F9FAFC]">
                                <th class="rp-th text-left px-5 py-2">Sales person</th>
                                <th class="rp-th text-right px-3 py-2">Leads</th>
                                <th class="rp-th text-left px-3 py-2 min-w-[150px]">Worked</th>
                                <th class="rp-th text-right px-3 py-2">MQL</th>
                                <th class="rp-th text-right px-3 py-2">SQL</th>
                                <th class="rp-th text-right px-3 py-2">Converted</th>
                                <th class="rp-th text-right px-3 py-2">Conv. rate</th>
                                <th class="rp-th text-right px-3 py-2">First update</th>
                                <th class="rp-th text-right px-5 py-2">Follow-ups due</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-[#F1F4F8]">
                            @foreach ($report['team'] as $row)
                                @php $member = $team->firstWhere('name', $row['name']); @endphp
                                <tr class="rp-row">
                                    <td class="px-5 py-2.5">
                                        <a href="{{ $leadsUrl(['assigned' => $row['unassigned'] ? 'none' : ($member ? $member->id : $row['name'])]) }}" wire:navigate class="font-semibold whitespace-nowrap {{ $row['unassigned'] ? 'text-[#7C8FAC]' : 'text-[#2A3547]' }} hover:text-[#5D87FF]">{{ $row['name'] }}</a>
                                    </td>
                                    <td class="text-right px-3 py-2.5 font-bold">{{ $row['total'] }}</td>
                                    <td class="px-3 py-2.5">
                                        <div class="flex items-center gap-2" title="{{ $row['worked'] }} of {{ $row['total'] }} updated">
                                            <div class="flex-1 max-w-[90px] h-2 rounded-[4px] bg-[#EEF1F6]"><div class="h-2 rounded-[4px]" style="width: {{ $row['worked_rate'] }}%; background: {{ $series[0] }}"></div></div>
                                            <span class="text-xs">{{ round($row['worked_rate']) }}%</span>
                                        </div>
                                    </td>
                                    <td class="text-right px-3 py-2.5">{{ $row['mql'] }}</td>
                                    <td class="text-right px-3 py-2.5">{{ $row['sql'] }}</td>
                                    <td class="text-right px-3 py-2.5">{{ $row['won'] }}</td>
                                    <td class="text-right px-3 py-2.5 font-bold">{{ $row['conversion'] }}%</td>
                                    <td class="text-right px-3 py-2.5">{{ LeadReport::duration($row['median_minutes']) }}</td>
                                    <td class="text-right px-5 py-2.5 {{ $row['overdue'] ? 'text-rose-700 font-bold' : 'text-[#7C8FAC]' }}">{{ $row['overdue'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    @endif

    <div class="grid grid-cols-1 xl:grid-cols-3 gap-5">
        {{-- When leads arrive --}}
        @php $a = $report['arrivals']; @endphp
        <div class="glass-card p-5 xl:col-span-2">
            <h2 class="text-sm font-bold">When landing page leads arrive</h2>
            <p class="text-xs text-[#7C8FAC] mt-0.5 mb-4">Day and hour each form was sent ({{ config('app.timezone') }} time); darker = more leads. {{ $a['count'] }} {{ $a['count'] === 1 ? 'lead' : 'leads' }}.</p>
            @if ($a['count'])
                <div class="overflow-x-auto">
                    <div class="min-w-[560px]">
                        <div class="grid gap-[2px] items-center" style="grid-template-columns: 36px repeat(24, minmax(0, 1fr)) 36px">
                            @foreach ($a['grid'] as $d => $hours)
                                <span class="text-[11px] font-semibold text-[#5A6A85]">{{ $a['days'][$d] }}</span>
                                @foreach ($hours as $h => $count)
                                    @php $level = $count ? min(5, (int) floor($count / $a['max'] * 5.999)) : null; @endphp
                                    <span class="h-6 rounded-[3px]" style="background: {{ $level === null ? '#F1F3F7' : $ramp[$level] }}" title="{{ $a['days'][$d] }} {{ sprintf('%02d:00–%02d:00', $h, ($h + 1) % 24) }}: {{ $count }} {{ $count === 1 ? 'lead' : 'leads' }}" aria-label="{{ $a['days'][$d] }} {{ sprintf('%02d:00', $h) }}: {{ $count }}"></span>
                                @endforeach
                                <span class="text-[11px] font-bold text-[#2A3547] text-right rp-num">{{ $a['byDay'][$d] }}</span>
                            @endforeach
                            <span></span>
                            @foreach (range(0, 23) as $h)
                                <span class="text-[10px] text-[#7C8FAC] text-center rp-num">{{ $h % 3 === 0 ? sprintf('%02d', $h) : '' }}</span>
                            @endforeach
                            <span></span>
                        </div>
                    </div>
                </div>
                <div class="flex items-center gap-1.5 mt-3 text-[11px] text-[#7C8FAC]">
                    <span>Fewer</span>
                    @foreach ($ramp as $c)<span class="w-4 h-3 rounded-[2px]" style="background: {{ $c }}"></span>@endforeach
                    <span>More</span>
                </div>
            @else
                <p class="text-sm text-[#7C8FAC]">No landing page leads in these dates.</p>
            @endif
        </div>

        {{-- Follow-ups --}}
        @php $f = $report['followups']; @endphp
        <div class="glass-card p-5">
            <h2 class="text-sm font-bold">Follow-ups</h2>
            <p class="text-xs text-[#7C8FAC] mt-0.5 mb-4">For the leads in these dates.</p>
            <dl class="space-y-4 text-sm">
                <div class="flex justify-between"><dt class="text-[#5A6A85]">Followup Required: Yes</dt><dd class="font-bold rp-num"><a href="{{ $leadsUrl(['followup' => 'yes']) }}" wire:navigate class="hover:text-[#5D87FF]">{{ $f['required'] }}</a></dd></div>
                @foreach ([['1st follow-ups done', $f['first_done'], $f['first_planned']], ['2nd follow-ups done', $f['second_done'], $f['second_planned']]] as [$label, $done, $planned])
                    <div>
                        <div class="flex justify-between"><dt class="text-[#5A6A85]">{{ $label }}</dt><dd class="font-bold rp-num">{{ $done }} <span class="font-normal text-[#7C8FAC]">of {{ $planned }}</span></dd></div>
                        <div class="h-2 rounded-[4px] bg-[#EEF1F6] mt-1.5"><div class="h-2 rounded-[4px]" style="width: {{ $planned ? $done / $planned * 100 : 0 }}%; background: {{ $series[0] }}"></div></div>
                    </div>
                @endforeach
                <div class="flex justify-between"><dt class="text-[#5A6A85]">Due, no status yet</dt><dd class="font-bold rp-num {{ $f['overdue'] ? 'text-rose-700' : '' }}"><a href="{{ $leadsUrl(['followup' => 'due']) }}" wire:navigate class="hover:underline">{{ $f['overdue'] }}</a></dd></div>
                <div class="flex justify-between"><dt class="text-[#5A6A85]">Required, no follow-up date</dt><dd class="font-bold rp-num">{{ $f['required_no_date'] }}</dd></div>
                <div class="flex justify-between"><dt class="text-[#5A6A85]">Not updated yet</dt><dd class="font-bold rp-num"><a href="{{ $leadsUrl(['status' => 'unseen']) }}" wire:navigate class="hover:text-[#5D87FF]">{{ $k['unseen'] }}</a></dd></div>
                <div class="flex justify-between"><dt class="text-[#5A6A85]">Not assigned</dt><dd class="font-bold rp-num"><a href="{{ $leadsUrl(['assigned' => 'none']) }}" wire:navigate class="hover:text-[#5D87FF]">{{ $k['unassigned'] }}</a></dd></div>
            </dl>
        </div>
    </div>

    </div>
</div>
