@props([
    // one number per day / week / month, oldest first
    'values' => [],
    'colour' => '#2a78d6',
])

@php
    /*
     * A small trend line with a soft fill under it, for a KPI tile. Decorative: the tile states the number, so the
     * chart is hidden from screen readers. The last value gets a dot so a single new lead still shows.
     */
    $values = array_values(array_map('intval', $values));
    $n = count($values);
    $max = max(1, ...($values ?: [0]));
    $pt = fn (int $i, int $v) => [round($n > 1 ? $i / ($n - 1) * 100 : 50, 2), round(30 - $v / $max * 26, 2)];
    $points = collect($values)->map(fn ($v, $i) => implode(',', $pt($i, $v)))->implode(' ');
    $id = 'spark-' . substr(md5($colour . $points . uniqid()), 0, 8);
    [$lastX, $lastY] = $n ? $pt($n - 1, end($values)) : [100, 30];
@endphp

@if ($n > 1)
    <div {{ $attributes->merge(['class' => 'relative h-9']) }} aria-hidden="true">
        <svg class="absolute inset-0 w-full h-full overflow-visible" viewBox="0 0 100 32" preserveAspectRatio="none">
            <defs>
                <linearGradient id="{{ $id }}" x1="0" y1="0" x2="0" y2="1">
                    <stop offset="0%" stop-color="{{ $colour }}" stop-opacity="0.22"/>
                    <stop offset="100%" stop-color="{{ $colour }}" stop-opacity="0"/>
                </linearGradient>
            </defs>
            <polygon points="0,32 {{ $points }} 100,32" fill="url(#{{ $id }})"/>
            <polyline points="{{ $points }}" fill="none" stroke="{{ $colour }}" stroke-width="2" stroke-linejoin="round" stroke-linecap="round" vector-effect="non-scaling-stroke"/>
        </svg>
        <span class="absolute w-2 h-2 rounded-full ring-2 ring-white -translate-x-1/2 -translate-y-1/2" style="left: {{ $lastX }}%; top: {{ $lastY / 32 * 100 }}%; background: {{ $colour }}"></span>
    </div>
@endif
