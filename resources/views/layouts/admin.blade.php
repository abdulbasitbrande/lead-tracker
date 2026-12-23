{{-- The team's shell (/lead-dashboards): the same look as the client dashboard shell (layouts/lead-portal) and HUMYN theme
     (public/css/crm-themes.css), with the team's pages. On phones the sidebar opens as a drawer. --}}
@php
    $teamUser = auth('web')->user();
    $teamAdmin = \App\Services\LeadDashboard\LeadDashboardAccess::seesAll($teamUser);
    $subPage = request()->routeIs('lead-dashboards.users', 'lead-dashboards.activity', 'lead-dashboards.sign-ins', 'lead-dashboards.branding', 'profile');
    // [route, label, active, icon]
    $menu = array_values(array_filter([
        ['lead-dashboards.index', 'Lead Dashboards', request()->routeIs('lead-dashboards.*') && ! $subPage, 'M9 17v-2m3 2v-4m3 4v-6m2 10H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z'],
        $teamAdmin ? ['lead-dashboards.users', 'Users', request()->routeIs('lead-dashboards.users'), 'M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0z'] : null,
        $teamAdmin ? ['lead-dashboards.activity', 'Activity', request()->routeIs('lead-dashboards.activity'), 'M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z'] : null,
        $teamAdmin ? ['lead-dashboards.branding', 'Branding', request()->routeIs('lead-dashboards.branding'), 'M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z'] : null,
        $teamAdmin ? ['lead-dashboards.sign-ins', 'Sign-ins', request()->routeIs('lead-dashboards.sign-ins'), 'M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z'] : null,
    ]));
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="marketing-theme" data-theme="humyn">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ isset($title) ? $title . ' · ' : '' }}USEO Lead Tracker</title>
    <link rel="icon" href="{{ \App\Support\Branding::faviconUrl() }}">

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="{{ asset('css/crm-themes.css') }}?v={{ @filemtime(public_path('css/crm-themes.css')) }}">
    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=inter:300,400,500,600,700&display=swap" rel="stylesheet" />

    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @livewireStyles

    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css">
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>

    <style>
        [x-cloak] { display: none !important; }
        /* On phones the sidebar slides in */
        @media (max-width: 1023px) { #app-sidebar.lp-open { display: block !important; z-index: 70; box-shadow: 0 20px 60px rgba(0, 0, 0, .35); } }
    </style>
    @include('layouts.partials.keep-session-fresh')
    @include('layouts.partials.idle-logout')
</head>

<body class="font-[Inter] antialiased text-gray-900 bg-white" x-data="{ nav: false }" @keydown.escape.window="nav = false">
    <div id="app-shell" class="min-h-screen flex bg-white">
        <div id="app-sidebar" :class="{ 'lp-open': nav }" class="hidden lg:block w-[220px] h-screen fixed left-0 top-0 border-r border-[#E8EAED] bg-white z-50 overflow-y-auto custom-scrollbar">
            <div class="h-[56px] px-3 flex items-center justify-between border-b border-[#E8EAED]">
                <a href="{{ route('lead-dashboards.index') }}" wire:navigate class="sidebar-brand min-w-0 flex items-center" aria-label="USEO Lead Tracker, powered by Humyn">
                    {{-- Sizes are in resources/css/app.css (.sidebar-brand): the sidebar's menu-link rules are !important --}}
                    <x-useo-logo part="mark" class="flex-shrink-0" aria-hidden="true" />
                    <span class="block min-w-0">
                        <x-useo-logo part="compact" class="block" aria-hidden="true" />
                        <span class="block text-[11px] leading-none font-medium opacity-60 mt-1.5 whitespace-nowrap">Powered by Humyn</span>
                    </span>
                </a>
                <button type="button" @click="nav = false" class="lg:hidden text-[#9CA3AF] hover:text-white p-1" aria-label="Close menu">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
                </button>
            </div>
            <div class="px-3 py-4">
                <aside class="flex-shrink-0">
                    <div class="sidebar-first-group">
                        <h5 class="text-[11px] font-black text-[#2A3547] uppercase tracking-[0.15em] mb-4 px-3 opacity-50">Lead Tracker</h5>
                        <ul class="space-y-1">
                            @foreach ($menu as [$route, $label, $active, $icon])
                                <li>
                                    <a href="{{ route($route) }}" wire:navigate @click="nav = false"
                                        class="flex items-center gap-3 px-4 py-3 rounded-xl transition-all duration-200 group {{ $active ? 'sidebar-link-active' : 'text-[#5A6A85] hover:bg-blue-50/50 hover:text-[var(--accent-color)]' }}">
                                        <svg class="w-5 h-5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="{{ $icon }}"></path>
                                        </svg>
                                        <span class="text-sm font-semibold">{{ $label }}</span>
                                    </a>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                </aside>
            </div>
        </div>
        <div x-show="nav" x-cloak x-transition.opacity @click="nav = false" class="fixed inset-0 bg-black/40 z-[65] lg:hidden"></div>

        <div class="flex-1 min-w-0 flex flex-col lg:pl-[220px] min-h-screen">
            <header id="app-topbar" class="sticky top-0 z-[60] h-[56px] bg-white border-b border-[#E8EAED] flex items-center justify-between gap-3 px-4 sm:px-8">
                <div class="flex items-center gap-3 min-w-0">
                    <button type="button" @click="nav = true" class="lg:hidden w-10 h-10 -ml-2 rounded-full flex items-center justify-center text-[var(--text-secondary)] hover:bg-gray-50" aria-label="Open menu">
                        <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h16"/></svg>
                    </button>
                    <p class="text-base font-bold text-[#1A1D23] truncate">{{ $teamUser?->organization?->name }}</p>
                </div>

                @if ($teamUser)
                    <div x-data="{ open: false }" @click.outside="open = false" class="relative">
                        <button type="button" @click="open = !open" class="flex items-center gap-3 hover:opacity-80 transition-opacity">
                            <div class="text-right hidden sm:block">
                                <p class="text-xs font-black text-[#2A3547] uppercase leading-none mb-0.5">{{ $teamUser->name }}</p>
                                <p class="text-[10px] font-bold text-[#7C8FAC] leading-none">{{ $teamAdmin ? 'Admin' : 'Member' }}</p>
                            </div>
                            <div class="h-10 w-10 rounded-full border-2 border-[var(--accent-color)] p-0.5 ring-2 ring-gray-50 bg-white">
                                @if ($teamPhoto = $teamUser->avatarUrl())
                                    <img src="{{ $teamPhoto }}" alt="" class="h-full w-full rounded-full object-cover">
                                @else
                                    <span class="h-full w-full rounded-full bg-[var(--accent-light)] text-[var(--accent-color)] text-[11px] font-black flex items-center justify-center">{{ $teamUser->initials() }}</span>
                                @endif
                            </div>
                        </button>
                        <div x-show="open" x-cloak x-transition class="absolute right-0 mt-3 w-64 bg-white rounded-2xl shadow-2xl border border-gray-100 overflow-hidden z-50">
                            <div class="px-5 py-3 border-b border-gray-100 bg-gray-50/50">
                                <p class="text-[10px] font-black text-gray-400 uppercase tracking-widest leading-none mb-1">Signed in as</p>
                                <p class="text-xs font-bold text-gray-900 truncate">{{ $teamUser->email }}</p>
                            </div>
                            <div class="p-2">
                                <a href="{{ route('profile') }}" wire:navigate class="flex items-center gap-3 px-3 py-2 rounded-xl text-xs font-bold text-gray-700 hover:bg-gray-50 hover:text-black transition-all">
                                    <div class="w-8 h-8 rounded-lg bg-blue-50 flex items-center justify-center text-blue-600">
                                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z"></path></svg>
                                    </div>
                                    Account, photo &amp; password
                                </a>
                            </div>
                            <div class="h-px bg-gray-50 mx-2"></div>
                            <div class="p-2">
                                <form method="POST" action="{{ route('logout') }}">
                                    @csrf
                                    <button type="submit" class="w-full flex items-center gap-3 px-3 py-2 rounded-xl text-xs font-bold text-red-600 hover:bg-red-50 transition-all">
                                        <div class="w-8 h-8 rounded-lg bg-red-50 flex items-center justify-center text-red-500">
                                            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1"></path></svg>
                                        </div>
                                        Log Out
                                    </button>
                                </form>
                            </div>
                        </div>
                    </div>
                @endif
            </header>

            {{-- No padding here: each page brings its own, as it did inside the CRM shell --}}
            <main id="app-main" class="flex-1 min-w-0 overflow-x-hidden">
                {{ $slot }}
            </main>
        </div>
    </div>

    @livewireScripts

    <script>
        document.addEventListener('livewire:initialized', () => {
            const popup = 'rounded-2xl border border-[var(--glass-border)] shadow-2xl';
            const confirmButton = 'rounded-xl px-6 py-2.5 font-bold text-sm tracking-wide bg-black text-white hover:opacity-90';
            const cancelButton = 'rounded-xl px-6 py-2.5 font-bold text-sm tracking-wide bg-gray-100 text-gray-500 hover:text-gray-900';

            // wire:confirm asks with a pop-up (SweetAlert2) instead of the browser's own box
            Livewire.hook('confirm', ({ message, onConfirm, onCancel }) => {
                Swal.fire({
                    title: 'Are you sure?', text: message, icon: 'warning', showCancelButton: true,
                    confirmButtonText: 'Yes, proceed', cancelButtonText: 'Cancel', buttonsStyling: false,
                    customClass: { popup, confirmButton: confirmButton + ' mr-2', cancelButton },
                }).then((result) => result.isConfirmed ? onConfirm() : onCancel());
            });

            Livewire.on('swal:success', (event) => {
                const data = event[0] || event;
                Swal.fire({
                    title: data.title || 'Success', text: data.message || 'Operation completed successfully.', icon: 'success',
                    buttonsStyling: false, customClass: { popup, confirmButton },
                });
            });

            Livewire.on('swal:error', (event) => {
                const data = event[0] || event;
                Swal.fire({
                    title: data.title || 'Error', text: data.message || 'An error occurred.', icon: 'error',
                    buttonsStyling: false, customClass: { popup, confirmButton },
                });
            });

            Livewire.on('toast', (event) => {
                const data = event[0] || event;
                Swal.mixin({
                    toast: true, position: 'top-end', showConfirmButton: false, timer: 3000, timerProgressBar: true,
                    didOpen: (toast) => {
                        toast.addEventListener('mouseenter', Swal.stopTimer);
                        toast.addEventListener('mouseleave', Swal.resumeTimer);
                    },
                }).fire({ icon: data.type || 'success', title: typeof data === 'string' ? data : data.message });
            });
        });
    </script>
</body>
</html>
