{{-- Phones and tablets (under 1024px, where the sidebar is hidden): the main pages as a bar of tabs along the bottom,
     the rest under "More" in a sheet that slides up, with the account and Log out. The page's body holds the Alpine
     state ("more"). Styles: "Phone app shell" in resources/css/app.css. --}}
@props([
    'tabs' => [],       // [href, label, active, icon path, badge]
    'more' => [],       // [href, label, active, icon path]
    'name' => '',
    'detail' => '',
    'initials' => '',
    'photo' => null,
    'logout' => null,
])
@php $moreActive = collect($more)->contains(fn ($link) => $link[2]); @endphp

<nav id="app-tabbar" class="lg:hidden" aria-label="Main">
    @foreach ($tabs as [$href, $label, $active, $icon, $badge])
        <a href="{{ $href }}" wire:navigate class="app-tab {{ $active ? 'is-active' : '' }}" @if ($active) aria-current="page" @endif>
            <span class="app-tab-icon">
                <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="{{ $icon }}"/></svg>
                @if ($badge)<span class="app-tab-badge">{{ $badge > 99 ? '99+' : $badge }}<span class="sr-only"> new</span></span>@endif
            </span>
            <span class="app-tab-label">{{ $label }}</span>
        </a>
    @endforeach
    @if ($more)
    <button type="button" class="app-tab {{ $moreActive ? 'is-active' : '' }}" @click="more = true" aria-haspopup="dialog" :aria-expanded="more ? 'true' : 'false'">
        <span class="app-tab-icon">
            <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M4 6h16M4 12h16M4 18h10"/></svg>
        </span>
        <span class="app-tab-label">More</span>
    </button>
    @endif
</nav>

@if ($more)
<div class="app-backdrop lg:hidden" :class="{ 'is-open': more }" @click="more = false" aria-hidden="true"></div>
<div class="app-sheet lg:hidden" :class="{ 'is-open': more }" :inert="! more" role="dialog" aria-modal="true" aria-label="More"
     x-effect="more && $nextTick(() => $el.querySelector('a, button').focus({ preventScroll: true }))">
    <div class="app-sheet-grip" x-sheet-drag="more = false"><span class="app-sheet-handle"></span></div>
    <div class="app-sheet-body">
        <div class="app-sheet-who">
            <span class="app-avatar">
                @if ($photo)<img src="{{ $photo }}" alt="">@else{{ $initials }}@endif
            </span>
            <span class="min-w-0">
                <span class="block text-[15px] font-semibold text-[var(--text-primary)] truncate">{{ $name }}</span>
                <span class="block text-[13px] text-[var(--text-secondary)] truncate">{{ $detail }}</span>
            </span>
        </div>
        <ul class="app-list">
            @foreach ($more as [$href, $label, $active, $icon])
                <li>
                    <a href="{{ $href }}" wire:navigate @click="more = false" class="app-row {{ $active ? 'is-active' : '' }}" @if ($active) aria-current="page" @endif>
                        <svg class="app-row-icon" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="{{ $icon }}"/></svg>
                        <span class="flex-1 min-w-0 truncate">{{ $label }}</span>
                        <svg class="app-row-chevron" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M9 6l6 6-6 6"/></svg>
                    </a>
                </li>
            @endforeach
        </ul>
        @if ($logout)
            <form method="POST" action="{{ $logout }}" class="app-list">
                @csrf
                <button type="submit" class="app-row app-row-danger">
                    <svg class="app-row-icon" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1"/></svg>
                    <span class="flex-1 text-left">Log out</span>
                </button>
            </form>
        @endif
    </div>
</div>
@endif
