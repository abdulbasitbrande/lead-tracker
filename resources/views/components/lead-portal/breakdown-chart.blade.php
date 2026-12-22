@props([
    'title',
    'help' => null,
    // [['label', 'total', 'mql', 'won', 'conversion', …], …], most leads first
    'rows',
    // fn (array $row): ?string, the leads sheet showing that row's leads
    'link' => null,
    'show' => 6,
])

@php
    /*
     * One card of the lead dashboard's "where leads come from" charts. Each name is a row: one bar for its leads on a
     * shared scale, with the MQL Qualified and Converted parts drawn over it from the left in their own colours, and
     * the figures in columns beside it: the rows double as the table.
     */
    $rows = collect($rows)->values();
    $max = max(1, (int) $rows->max('total'));
    $all = max(1, (int) $rows->sum('total'));
    // HUMYN colours as one funnel: Leads the light lavender, MQL Qualified the HUMYN purple, Converted green
    $steps = [['total', 'Leads', '#c4abf0'], ['mql', 'MQL Qualified', '#7835d5'], ['won', 'Converted', '#1baf7a']];
    $rate = fn ($part, $whole) => $whole ? round($part / $whole * 100) : 0;
    // "Not set", "Unknown"… are not a source to recommend
    $blankLabels = ['Not set', 'Unknown', 'No campaign', 'Not assigned', 'Added by hand / imported'];
    $isBlank = fn ($r) => $r['empty'] ?? in_array($r['label'], $blankLabels, true);
    $best = $rows->filter(fn ($r) => $r['won'] > 0 && ! $isBlank($r))->sortByDesc(fn ($r) => [$r['conversion'] ?? $rate($r['won'], $r['total']), $r['total']])->first();
    $cols = 'grid grid-cols-[minmax(0,1fr)_52px_52px_76px] sm:grid-cols-[minmax(0,1fr)_64px_72px_92px] items-center gap-x-3';
@endphp

<div {{ $attributes->merge(['class' => 'glass-card p-5 flex flex-col']) }} x-data="{ all: false }">
    <div class="flex flex-wrap items-start justify-between gap-x-4 gap-y-2">
        <div class="min-w-0">
            <h2 class="text-sm font-bold">{{ $title }}</h2>
            @if ($help)<p class="text-xs text-[#7C8FAC] mt-0.5">{{ $help }}</p>@endif
        </div>
        @if ($rows->isNotEmpty())
            <ul class="flex items-center gap-3 text-[11px] text-[#5A6A85]" aria-label="Bar colours">
                @foreach ($steps as [$key, $label, $colour])
                    <li class="flex items-center gap-1.5"><span class="w-2.5 h-2.5 rounded-[3px]" style="background: {{ $colour }}"></span>{{ $label }}</li>
                @endforeach
            </ul>
        @endif
    </div>

    @if ($rows->isEmpty())
        <p class="text-sm text-[#7C8FAC] py-6">No leads in this period.</p>
    @else
        <div class="mt-4" role="table" aria-label="{{ $title }}">
            <div class="{{ $cols }} pb-2 border-b border-[#EEF1F6] text-[10px] font-bold uppercase tracking-wider text-[#7C8FAC]" role="row">
                <span role="columnheader">Name</span>
                <span role="columnheader" class="text-right">Leads</span>
                <span role="columnheader" class="text-right">MQL</span>
                <span role="columnheader" class="text-right">Converted</span>
            </div>
            @foreach ($rows as $i => $row)
                @php
                    $url = $link ? $link($row) : null;
                    $conversion = $row['conversion'] ?? $rate($row['won'], $row['total']);
                    $tag = $url ? 'a' : 'div';
                @endphp
                <{{ $tag }} @if ($url) href="{{ $url }}" wire:navigate @endif role="row"
                    @if ($i >= $show) x-show="all" x-cloak @endif
                    class="{{ $cols }} py-2.5 -mx-2 px-2 rounded-lg border-b border-[#F4F6F9] last:border-0 {{ $url ? 'hover:bg-[#F6F9FF] group' : '' }}"
                    title="{{ $row['label'] }}: {{ $row['total'] }} {{ $row['total'] === 1 ? 'lead' : 'leads' }} ({{ $rate($row['total'], $all) }}% of all), {{ $row['mql'] }} MQL Qualified, {{ $row['sql'] ?? 0 }} SQL Qualified, {{ $row['won'] }} converted">
                    <div class="min-w-0" role="cell">
                        <p class="text-sm font-semibold truncate {{ $isBlank($row) ? 'text-[#7C8FAC] italic' : 'text-[#2A3547]' }} {{ $url ? 'group-hover:text-[#5D87FF]' : '' }}">{{ $row['label'] }}</p>
                        <div class="relative h-2.5 mt-1.5 rounded-[4px] bg-[#F1F4F8] overflow-hidden" aria-hidden="true">
                            @foreach ($steps as [$key, $label, $colour])
                                @if ($row[$key] > 0)
                                    <div class="absolute inset-y-0 left-0 rounded-[4px]" style="width: {{ max(2, $row[$key] / $max * 100) }}%; background: {{ $colour }};{{ $key !== 'total' ? ' box-shadow: 2px 0 0 #fff;' : '' }}"></div>
                                @endif
                            @endforeach
                        </div>
                    </div>
                    <div class="text-right leading-tight" role="cell" style="font-variant-numeric: tabular-nums">
                        <p class="text-sm font-bold text-[#2A3547]">{{ number_format($row['total']) }}</p>
                        <p class="text-[11px] text-[#7C8FAC]">{{ $rate($row['total'], $all) }}%</p>
                    </div>
                    <div class="text-right leading-tight" role="cell" style="font-variant-numeric: tabular-nums">
                        <p class="text-sm font-semibold text-[#2A3547]">{{ number_format($row['mql']) }}</p>
                        <p class="text-[11px] text-[#7C8FAC]">{{ $rate($row['mql'], $row['total']) }}%</p>
                    </div>
                    <div class="text-right leading-tight" role="cell" style="font-variant-numeric: tabular-nums">
                        <p class="text-sm font-semibold text-[#2A3547]">{{ number_format($row['won']) }}</p>
                        <span class="inline-block mt-0.5 text-[11px] font-bold px-1.5 rounded {{ $row['won'] ? 'bg-emerald-50 text-emerald-700' : 'text-[#7C8FAC]' }}">{{ $conversion }}%</span>
                    </div>
                </{{ $tag }}>
            @endforeach
        </div>

        <div class="mt-auto pt-4"><div class="flex flex-wrap items-center justify-between gap-2 pt-3 border-t border-[#EAEFF4]">
            <p class="text-xs text-[#5A6A85]">
                @if ($best)
                    <svg class="inline w-3.5 h-3.5 -mt-0.5 mr-0.5 text-emerald-600" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7"/></svg>
                    Best conversion: <strong class="text-[#2A3547]">{{ $best['label'] }}</strong>, {{ $best['won'] }} of {{ $best['total'] }} converted
                @elseif (! $rows->sum('won'))
                    No converted leads yet.
                @endif
            </p>
            @if ($rows->count() > $show)
                <button type="button" x-on:click="all = !all" class="text-xs font-semibold text-[#5D87FF] hover:underline" x-text="all ? 'Show fewer' : 'Show all {{ $rows->count() }}'">Show all {{ $rows->count() }}</button>
            @endif
        </div></div>
    @endif
</div>
