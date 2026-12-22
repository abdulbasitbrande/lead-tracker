{{-- The agency's logo on the sign-in pages (BRAND_LOGO in .env); without one, its name --}}
@php
    $customLogo = \App\Support\Branding::logoUrl();
    $companyName = \App\Support\Branding::title();
@endphp

@if ($customLogo)
    <img src="{{ $customLogo }}" alt="{{ $companyName }}" class="{{ $attributes->get('class', 'h-12 w-auto object-contain') }}" {{ $attributes->except(['class', 'on-dark']) }}>
@else
    <div class="flex items-center gap-3">
        {{-- HUMYN mark: the violet and sun circles of the sign-in panel (public/css/humyn-auth.css) --}}
        <div class="relative w-11 h-11 flex-shrink-0" role="img" aria-label="{{ $companyName }}">
            <span class="absolute rounded-full" style="width: 34px; height: 34px; right: 0; bottom: 0; background: radial-gradient(circle at 34% 32%, #C7A8F5 0%, #8F4FE6 26%, #6A2BC4 55%, #351673 85%); box-shadow: 0 0 18px 2px rgba(120, 53, 213, 0.45);"></span>
            <span class="absolute rounded-full" style="width: 22px; height: 22px; left: 0; top: 0; background: radial-gradient(circle at 40% 32%, #FFF1CF 0%, #FFE6A7 18%, #FF9A5C 52%, #C9502E 90%); box-shadow: 0 0 12px rgba(255, 122, 74, 0.35); mix-blend-mode: screen; opacity: 0.92;"></span>
        </div>
        <span class="font-black text-xl tracking-tight text-[#1A1D23]">{{ $companyName }}</span>
    </div>
@endif
