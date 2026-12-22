@props([
    'title',
    'help' => null,
    // [['label' => 'Yes', 'value' => 3, 'colour' => '#2a78d6', 'url' => '…' or null], …] in the sheet's option order
    'parts' => [],
    // the word under the total in the middle
    'noun' => 'leads',
])

@php
    /*
     * How the leads split over one of the sheet's dropdown columns: a ring with a 2px gap between the parts, the
     * total in the middle (the hovered part's number and share while hovering), and the figures in the list beside it,
     * which is also the legend.
     */
    $parts = collect($parts)->values();
    $total = (int) $parts->sum('value');
    $shown = $parts->filter(fn ($p) => $p['value'] > 0)->count();
    $gap = $shown > 1 ? 1.2 : 0;   // in % of the ring
    $offset = 0;
    $arcs = [];
    foreach ($parts as $i => $p) {
        if ($p['value'] <= 0) {
            continue;
        }
        $length = $p['value'] / max(1, $total) * 100;
        $arcs[] = ['i' => $i, 'colour' => $p['colour'], 'dash' => max(0.01, $length - $gap), 'offset' => -$offset];
        $offset += $length;
    }
    $share = fn (int $v) => $total ? round($v / $total * 100) : 0;
    $tipData = $parts->map(fn ($p) => ['label' => $p['label'], 'value' => (int) $p['value'], 'share' => $share((int) $p['value'])])->all();
@endphp

<div {{ $attributes->merge(['class' => 'glass-card p-5']) }} x-data="{ h: null, parts: @js($tipData) }">
    <h2 class="text-sm font-bold">{{ $title }}</h2>
    @if ($help)<p class="text-xs text-[#7C8FAC] mt-0.5">{{ $help }}</p>@endif

    <div class="flex flex-col sm:flex-row xl:flex-col 2xl:flex-row items-center gap-5 mt-4 min-w-0">
        <div class="relative w-[148px] h-[148px] shrink-0" role="img"
             aria-label="{{ $title }}: {{ $parts->map(fn ($p) => $p['label'] . ' ' . $p['value'])->implode(', ') }}">
            <svg viewBox="0 0 42 42" class="w-full h-full -rotate-90">
                <circle cx="21" cy="21" r="15.9155" fill="none" stroke="#F1F4F8" stroke-width="5"/>
                @foreach ($arcs as $arc)
                    <circle cx="21" cy="21" r="15.9155" fill="none" stroke="{{ $arc['colour'] }}" stroke-width="5"
                            stroke-dasharray="{{ round($arc['dash'], 3) }} {{ round(100 - $arc['dash'], 3) }}" stroke-dashoffset="{{ round($arc['offset'], 3) }}"
                            class="transition-[stroke-width,opacity] duration-150 cursor-pointer"
                            :stroke-width="h === {{ $arc['i'] }} ? 6.5 : 5" :opacity="h === null || h === {{ $arc['i'] }} ? 1 : 0.35"
                            x-on:mouseenter="h = {{ $arc['i'] }}" x-on:mouseleave="h = null"/>
                @endforeach
            </svg>
            <div class="absolute inset-0 flex flex-col items-center justify-center text-center pointer-events-none">
                <template x-if="h === null">
                    <div>
                        <p class="text-[26px] leading-none font-extrabold text-[#2A3547]" style="font-variant-numeric: tabular-nums">{{ number_format($total) }}</p>
                        <p class="text-[11px] text-[#7C8FAC] mt-1">{{ $noun }}</p>
                    </div>
                </template>
                <template x-if="h !== null">
                    <div class="px-3">
                        <p class="text-[26px] leading-none font-extrabold text-[#2A3547]" style="font-variant-numeric: tabular-nums" x-text="parts[h].value"></p>
                        <p class="text-[11px] text-[#5A6A85] mt-1 leading-tight"><span x-text="parts[h].label"></span> · <span x-text="parts[h].share + '%'"></span></p>
                    </div>
                </template>
            </div>
        </div>

        <ul class="flex-1 min-w-0 w-full sm:w-auto xl:w-full 2xl:w-auto space-y-1">
            @foreach ($parts as $i => $p)
                @php $tag = ! empty($p['url']) && $p['value'] ? 'a' : 'div'; @endphp
                <li>
                    <{{ $tag }} @if ($tag === 'a') href="{{ $p['url'] }}" wire:navigate @endif
                        class="flex items-center gap-2.5 rounded-lg px-2 py-1.5 text-sm transition {{ $tag === 'a' ? 'hover:bg-[#F6F9FF]' : '' }}"
                        x-on:mouseenter="h = {{ $i }}" x-on:mouseleave="h = null" :class="h === {{ $i }} && 'bg-[#F6F9FF]'">
                        <span class="w-2.5 h-2.5 rounded-[3px] shrink-0" style="background: {{ $p['colour'] }}"></span>
                        <span class="flex-1 min-w-0 truncate {{ $p['value'] ? 'text-[#2A3547]' : 'text-[#7C8FAC]' }}">{{ $p['label'] }}</span>
                        <span class="font-bold text-[#2A3547]" style="font-variant-numeric: tabular-nums">{{ number_format($p['value']) }}</span>
                        <span class="w-9 shrink-0 text-right text-xs text-[#7C8FAC]" style="font-variant-numeric: tabular-nums">{{ $share((int) $p['value']) }}%</span>
                    </{{ $tag }}>
                </li>
            @endforeach
        </ul>
    </div>
</div>
