{{-- Client Lead Dashboard shell (docs/lead-dashboards.md): the CRM's own shell (layouts/marketing) and HUMYN theme
     (public/css/crm-themes.css), with only the client's dashboard links. On phones the sidebar opens as a drawer. --}}
{{-- Tailwind: classes used from LeadDashboardLead::STATUS_COLOURS (PHP is not scanned):
     bg-blue-50 text-blue-700 border-blue-200 bg-amber-50 text-amber-700 border-amber-200 bg-violet-50 text-violet-700 border-violet-200
     bg-emerald-50 text-emerald-700 border-emerald-200 bg-rose-50 text-rose-700 border-rose-200
     and from LeadChannel::COLOURS: bg-sky-50 text-sky-700 border-sky-200 bg-slate-50 text-slate-700 border-slate-200 bg-gray-50 text-gray-600 border-gray-200 --}}
@php
    $leadUser = auth('lead_dashboard')->user();
    $leadDashboard = $leadUser?->dashboard;
    $slug = $leadDashboard?->slug;
    // Counts cover what this login may see (a sales manager: their own leads)
    $newCount = $leadDashboard ? \App\Models\LeadDashboardLead::visibleTo($leadUser)->where('origin', 'form')->whereNull('first_viewed_at')->count() : 0;
    // [route, params, label, active check, icon, badge]
    $menu = $slug ? [
        'Lead Tracker' => [
            ['lead-portal.home', [], 'Overview', request()->routeIs('lead-portal.home'), 'M4 6a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2H6a2 2 0 01-2-2V6zM14 6a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2h-2a2 2 0 01-2-2V6zM4 16a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2H6a2 2 0 01-2-2v-2zM14 16a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2h-2a2 2 0 01-2-2v-2z', null],
            ['lead-portal.leads.index', [], 'All Leads', request()->routeIs('lead-portal.leads.*'), 'M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0zm6 3a2 2 0 11-4 0 2 2 0 014 0zM7 10a2 2 0 11-4 0 2 2 0 014 0z', $newCount],
            ['lead-portal.tasks', [], 'Tasks', request()->routeIs('lead-portal.tasks'), 'M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-6 9l2 2 4-4', null],
            ['lead-portal.reports', [], 'Reports', request()->routeIs('lead-portal.reports'), 'M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z', null],
            ['lead-portal.activity', [], 'Activity', request()->routeIs('lead-portal.activity'), 'M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z', null],
        ],
        'Settings' => array_values(array_filter([
            $leadUser?->canManageTeam() ? ['lead-portal.team', [], 'Team', request()->routeIs('lead-portal.team'), 'M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0z', null] : null,
            ['lead-portal.account', [], 'Account', request()->routeIs('lead-portal.account'), 'M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z', null],
        ])),
    ] : [];
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="marketing-theme" data-theme="humyn">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ isset($title) ? $title . ' · ' : '' }}{{ $leadDashboard?->name ?? 'USEO Lead Tracker' }}</title>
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
        /* Small helpers for the lead pages, in the CRM's style (cards and inputs at zero specificity so utilities win; buttons must beat Tailwind's button reset) */
        :where(.lp-card) { background: var(--glass-bg, #fff); border: 1px solid var(--glass-border); border-radius: .75rem; box-shadow: var(--glass-shadow); }
        :where(.lp-input) { width: 100%; font-size: .8125rem; }
        /* The CRM styles text/email/… inputs globally (app.css, crm-themes.css) but not tel or datetime-local */
        input.lp-input:is([type='tel'], [type='datetime-local']) { background: var(--glass-bg, #fff); border: 1px solid var(--h-line-strong, #E8EAED); border-radius: .75rem; padding: .5rem 1rem; color: var(--text-primary); box-shadow: 0 1px 2px rgba(0, 0, 0, .05); }
        input.lp-input:is([type='tel'], [type='datetime-local']):focus { outline: none; border-color: var(--accent-color); box-shadow: 0 0 0 3px var(--h-purple-ring, rgba(79, 70, 229, .2)); }
        :where(.lp-label) { display: block; font-size: 11px; font-weight: 600; letter-spacing: .04em; line-height: 1rem; text-transform: uppercase; color: var(--text-secondary); margin-bottom: .375rem; }
        /* Filter rows: a label that still wraps must not push its control out of line with its neighbours */
        .lp-filters { display: grid; gap: .5rem; align-items: end; }
        .lp-filters > div { min-width: 0; }
        .lp-filters .lp-label { white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .lp-btn { display: inline-flex; align-items: center; justify-content: center; gap: .4rem; border: 1px solid transparent; border-radius: .75rem; font-size: .8125rem; line-height: 1.25rem; font-weight: 600; padding: .5rem 1rem; white-space: nowrap; }
        .lp-btn:disabled, .lp-btn[disabled] { opacity: .55; cursor: not-allowed; }
        .lp-btn-primary { background: var(--accent-color); color: #fff; } .lp-btn-primary:hover { background: var(--accent-hover); }
        .lp-btn-light { background: var(--glass-bg, #fff); color: var(--text-primary); border: 1px solid var(--glass-border); } .lp-btn-light:hover { border-color: var(--accent-color); color: var(--accent-color); }
        :where(.lp-scroll)::-webkit-scrollbar { height: 4px; width: 4px; } :where(.lp-scroll)::-webkit-scrollbar-thumb { background: var(--glass-border); border-radius: 10px; }
        /* The CRM layout has no phone menu; here the sidebar slides in */
        @media (max-width: 1023px) { #app-sidebar.lp-open { display: block !important; z-index: 70; box-shadow: 0 20px 60px rgba(0, 0, 0, .35); } }
    </style>
    @include('layouts.partials.keep-session-fresh')
    {{-- Only for a team member looking at this dashboard ("Open"): working here counts as activity. Clients get no timer. --}}
    @include('layouts.partials.idle-logout')
</head>

<body class="font-[Inter] antialiased text-gray-900 bg-white" x-data="{ nav: false }" @keydown.escape.window="nav = false">
    <div id="app-shell" class="min-h-screen flex bg-white">
        {{-- Sidebar, as in the CRM --}}
        <div id="app-sidebar" :class="{ 'lp-open': nav }" class="hidden lg:block w-[220px] h-screen fixed left-0 top-0 border-r border-[#E8EAED] bg-white z-50 overflow-y-auto custom-scrollbar">
            <div class="h-[56px] px-3 flex items-center justify-between border-b border-[#E8EAED]">
                {{-- The product logo in place of the agency logo --}}
                <a href="{{ $slug ? route('lead-portal.home', $slug) : '#' }}" wire:navigate class="sidebar-brand min-w-0 flex items-center" aria-label="USEO Lead Tracker, powered by Humyn">
                    {{-- Sizes are in resources/css/app.css (.sidebar-brand): the sidebar's menu-link rules are !important --}}
                    <x-useo-logo part="mark" class="flex-shrink-0" aria-hidden="true" />
                    <span class="block min-w-0">
                        <x-useo-logo part="compact" class="block" aria-hidden="true" />
                        <span class="block text-[11px] leading-none font-medium opacity-60 mt-1.5 whitespace-nowrap">Powered by Humyn</span>
                    </span>
                </a>
                <button type="button" @click="nav = false" class="lg:hidden w-9 h-9 -mr-1 rounded-lg flex items-center justify-center text-[#9CA3AF] hover:text-white hover:bg-white/10" aria-label="Close menu">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
                </button>
            </div>
            <div class="px-3 py-4">
                <aside class="flex-shrink-0">
                    <div class="space-y-8">
                        @foreach ($menu as $heading => $links)
                            <div class="{{ $loop->first ? 'sidebar-first-group' : '' }}">
                                <h5 class="text-[11px] font-black text-[#2A3547] uppercase tracking-[0.15em] mb-4 px-3 opacity-50">{{ $heading }}</h5>
                                <ul class="space-y-1">
                                    @foreach ($links as [$route, $params, $label, $active, $icon, $badge])
                                        <li>
                                            <a href="{{ route($route, [$slug, ...$params]) }}" wire:navigate @click="nav = false"
                                                class="flex items-center gap-3 px-4 py-3 rounded-xl transition-all duration-200 group {{ $active ? 'sidebar-link-active' : 'text-[#5A6A85] hover:bg-blue-50/50 hover:text-[var(--accent-color)]' }}">
                                                <svg class="w-5 h-5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="{{ $icon }}"></path>
                                                </svg>
                                                <span class="text-sm font-semibold flex-1">{{ $label }}</span>
                                                @if ($badge)
                                                    <span class="min-w-[20px] h-5 px-1.5 rounded-full bg-[var(--accent-color)] text-white text-[10px] font-bold flex items-center justify-center">{{ $badge > 99 ? '99+' : $badge }}</span>
                                                @endif
                                            </a>
                                        </li>
                                    @endforeach
                                </ul>
                            </div>
                        @endforeach
                    </div>
                </aside>
            </div>
        </div>
        <div x-show="nav" x-cloak x-transition.opacity @click="nav = false" class="fixed inset-0 bg-black/40 z-[65] lg:hidden"></div>

        {{-- Main workspace --}}
        <div class="flex-1 min-w-0 flex flex-col lg:pl-[220px] min-h-screen">
            <header id="app-topbar" class="sticky top-0 z-[60] h-[56px] bg-white border-b border-[#E8EAED] flex items-center justify-between gap-3 px-4 sm:px-8">
                <div class="flex items-center gap-3 min-w-0">
                    <button type="button" @click="nav = true" class="lg:hidden w-10 h-10 -ml-2 rounded-full flex items-center justify-center text-[var(--text-secondary)] hover:bg-gray-50" aria-label="Open menu">
                        <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h16"/></svg>
                    </button>
                    <div class="min-w-0">
                        <p class="text-base font-bold text-[#1A1D23] truncate">{{ $leadDashboard?->name }}</p>
                    </div>
                </div>

                @if ($leadUser)
                    <div class="flex items-center gap-3 sm:gap-5">
                        <div class="flex items-center gap-3 sm:border-r border-gray-100 sm:pr-5">
                            <livewire:lead-portal.bell />
                        </div>

                        {{-- Profile, as the CRM's --}}
                        <div x-data="{ open: false }" @click.outside="open = false" class="relative">
                            <button type="button" @click="open = !open" class="flex items-center gap-3 hover:opacity-80 transition-opacity">
                                <div class="text-right hidden sm:block">
                                    <p class="text-xs font-black text-[#2A3547] uppercase leading-none mb-0.5">{{ $leadUser->name }}</p>
                                    <p class="text-[10px] font-bold text-[#7C8FAC] leading-none">{{ $leadUser->roleLabel() }}</p>
                                </div>
                                <div class="h-10 w-10 rounded-full border-2 border-[var(--accent-color)] p-0.5 ring-2 ring-gray-50 bg-white">
                                    <span class="h-full w-full rounded-full bg-[var(--accent-light)] text-[var(--accent-color)] text-[11px] font-black flex items-center justify-center">{{ $leadUser->initials() }}</span>
                                </div>
                            </button>
                            <div x-show="open" x-cloak x-transition class="absolute right-0 mt-3 w-64 bg-white rounded-2xl shadow-2xl border border-gray-100 overflow-hidden z-50">
                                <div class="px-5 py-3 border-b border-gray-100 bg-gray-50/50">
                                    <p class="text-[10px] font-black text-gray-400 uppercase tracking-widest leading-none mb-1">Signed in as</p>
                                    <p class="text-xs font-bold text-gray-900 truncate">{{ $leadUser->username }}</p>
                                </div>
                                <div class="p-2">
                                    <a href="{{ route('lead-portal.account', $slug) }}" wire:navigate class="flex items-center gap-3 px-3 py-2 rounded-xl text-xs font-bold text-gray-700 hover:bg-gray-50 hover:text-black transition-all">
                                        <div class="w-8 h-8 rounded-lg bg-blue-50 flex items-center justify-center text-blue-600">
                                            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z"></path></svg>
                                        </div>
                                        Account &amp; password
                                    </a>
                                </div>
                                <div class="h-px bg-gray-50 mx-2"></div>
                                <div class="p-2">
                                    <form method="POST" action="{{ route('lead-portal.logout', $slug) }}">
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
                    </div>
                @endif
            </header>

            <main id="app-main" class="flex-1 min-w-0 p-4 sm:p-8 overflow-x-hidden">
                {{ $slot }}
            </main>
        </div>
    </div>

    @livewireScripts

    <script>
        document.addEventListener('livewire:initialized', () => {
            // Confirmations and pop-ups as in the CRM (SweetAlert2)
            Livewire.hook('confirm', ({ message, onConfirm, onCancel }) => {
                Swal.fire({
                    title: 'Are you sure?', text: message, icon: 'warning', showCancelButton: true,
                    confirmButtonText: 'Yes, proceed', cancelButtonText: 'Cancel', buttonsStyling: false,
                    customClass: {
                        popup: 'rounded-2xl border border-[var(--glass-border)] shadow-2xl',
                        confirmButton: 'rounded-xl px-6 py-2.5 font-bold text-sm tracking-wide bg-black text-white hover:opacity-90 mr-2',
                        cancelButton: 'rounded-xl px-6 py-2.5 font-bold text-sm tracking-wide bg-gray-100 text-gray-500 hover:text-gray-900',
                    },
                }).then((result) => result.isConfirmed ? onConfirm() : onCancel());
            });

            // Saved changes and new leads arriving (the bell checks every 10 seconds)
            Livewire.on('lead-toast', (event) => {
                const data = event[0] || event;
                Swal.mixin({
                    toast: true, position: 'top-end', showConfirmButton: false, timer: data.url ? 7000 : 3000, timerProgressBar: true,
                    didOpen: (toast) => {
                        toast.addEventListener('mouseenter', Swal.stopTimer);
                        toast.addEventListener('mouseleave', Swal.resumeTimer);
                        if (data.url) {
                            toast.style.cursor = 'pointer';
                            toast.addEventListener('click', () => Livewire.navigate(data.url));
                        }
                    },
                }).fire({ icon: data.type === 'error' ? 'error' : (data.url ? 'info' : 'success'), title: data.title, text: data.message || '' });
            });
        });
    </script>
</body>
</html>
