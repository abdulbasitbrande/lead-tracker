{{-- The agency's logo on the sign-in pages (Lead Dashboards → Branding, or BRAND_LOGO in .env); without one, the USEO Lead Tracker logo --}}
@php
    $customLogo = \App\Support\Branding::logoUrl();
    $companyName = \App\Support\Branding::title();
@endphp

@if ($customLogo)
    <img src="{{ $customLogo }}" alt="{{ $companyName }}" class="{{ $attributes->get('class', 'h-12 w-auto object-contain') }}" {{ $attributes->except(['class', 'on-dark']) }}>
@else
    <x-useo-logo class="block w-full max-w-[290px] h-auto text-[#1A1D23]" />
@endif
