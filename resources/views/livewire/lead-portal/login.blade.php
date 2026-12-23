<?php

use App\Models\LeadDashboard;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Volt\Component;

/**
 * Sign-in page for one client lead dashboard (username + password set by the agency in the CRM). Same look as the
 * CRM sign-in (pages/auth/login, layouts/guest with the HUMYN panel). The form posts to LeadDashboard\LoginController.
 */
new #[Layout('layouts.guest')] class extends Component {
    #[Locked]
    public string $slug = '';

    public function mount(string $slug): void
    {
        $this->slug = $slug;
        $dashboard = LeadDashboard::where('slug', $slug)->firstOrFail();

        $user = auth('lead_dashboard')->user();
        if ($user && (int) $user->lead_dashboard_id === (int) $dashboard->id && $user->is_active && $dashboard->is_active) {
            $this->redirectRoute('lead-portal.home', $slug);
        }
    }

    public function with(): array
    {
        // The form posts to LeadDashboard\LoginController, which sends errors back through the session
        $errors = session('errors');

        return [
            'dashboard' => LeadDashboard::where('slug', $this->slug)->first(),
            'usernameError' => $errors?->first('username'),
            'passwordError' => $errors?->first('password'),
        ];
    }
}; ?>

<div class="auth-shell min-h-screen flex w-full bg-[#F7F8FA]">
    <!-- Left column: sign-in form -->
    <div class="auth-form-panel w-full lg:w-[45%] flex flex-col justify-center px-8 sm:px-16 lg:px-24 bg-white relative z-10 shadow-xl border-r border-[#E8EAED]">
        <div class="max-w-md w-full mx-auto space-y-8">
            <div>
                <x-application-logo on-dark class="w-auto h-20" />
                {{-- Under an agency's own logo the product is named in words; the USEO Lead Tracker logo says it itself --}}
                @if (\App\Support\Branding::logoUrl())
                    <p class="mt-8 text-[11px] font-semibold text-[#6B7280] uppercase tracking-[0.06em]">USEO Lead Tracker <span class="normal-case tracking-normal font-medium text-[10px] text-[#9CA3AF]">(Powered by Humyn)</span></p>
                @else
                    <p class="mt-2.5 font-medium text-[11px] text-[#9CA3AF]">Powered by Humyn</p>
                    <p class="mt-8 text-[11px] font-semibold text-[#6B7280] uppercase tracking-[0.06em]">Client sign-in</p>
                @endif
                <h2 class="mt-1 text-2xl font-black text-[#1A1D23] tracking-tight">{{ $dashboard?->name }}</h2>
                <p class="mt-2 text-xs text-[#6B7280] font-medium tracking-wide">
                    Sign in with the username and password from {{ \App\Support\Branding::title() }} to see and update your leads.
                </p>
            </div>

            @if (session('error'))
                <p class="text-xs font-medium text-rose-500" role="alert">{{ session('error') }}</p>
            @endif

            <form method="POST" action="{{ route('lead-portal.login.post', $slug) }}" class="space-y-6">
                @csrf
                <div class="space-y-4">
                    <div>
                        <label for="username" class="block text-[11px] font-semibold text-[#6B7280] uppercase tracking-[0.06em] mb-1.5">Username</label>
                        <input name="username" value="{{ old('username') }}" id="username" type="text" autocomplete="username" autocapitalize="none" required autofocus
                            class="appearance-none relative block w-full px-4 py-3 border border-[#E8EAED] placeholder-[#9CA3AF] text-[#1A1D23] rounded-lg focus:outline-none focus:ring-1 focus:ring-[#4F46E5] focus:border-[#4F46E5] focus:z-10 text-[13px] font-medium transition-all bg-white"
                            placeholder="your.username">
                        @if ($usernameError) <p class="mt-1.5 text-xs font-medium text-rose-500" role="alert">{{ $usernameError }}</p> @endif
                    </div>
                    <div>
                        <label for="password" class="block text-[11px] font-semibold text-[#6B7280] uppercase tracking-[0.06em] mb-1.5">Password</label>
                        <input name="password" id="password" type="password" autocomplete="current-password" required
                            class="appearance-none relative block w-full px-4 py-3 border border-[#E8EAED] placeholder-[#9CA3AF] text-[#1A1D23] rounded-lg focus:outline-none focus:ring-1 focus:ring-[#4F46E5] focus:border-[#4F46E5] focus:z-10 text-[13px] font-medium transition-all bg-white"
                            placeholder="••••••••••••">
                        @if ($passwordError) <p class="mt-1.5 text-xs font-medium text-rose-500" role="alert">{{ $passwordError }}</p> @endif
                    </div>
                    <label class="flex items-center gap-2 cursor-pointer">
                        <input name="remember" value="1" type="checkbox" @checked(old('remember', ! session()->hasOldInput())) class="w-4 h-4 rounded border-[#E8EAED] text-[#4F46E5] focus:ring-[#4F46E5]">
                        <span class="text-xs font-medium text-[#6B7280]">Keep me signed in</span>
                    </label>
                </div>

                <button type="submit"
                    class="group relative w-full flex justify-center py-3.5 px-4 border border-transparent text-sm font-semibold rounded-lg text-white bg-[#4F46E5] hover:bg-[#4338CA] focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-[#4F46E5] transition-all shadow-[0_1px_2px_rgba(0,0,0,0.05)] cursor-pointer disabled:opacity-60">
                    Sign in to dashboard
                </button>
            </form>

            <div class="pt-8 border-t border-[#E8EAED] text-[11px] text-[#9CA3AF]">
                © {{ date('Y') }} {{ \App\Support\Branding::title() }}. Forgot your password? Ask your account manager to reset it.
            </div>
        </div>
    </div>

    {{-- HUMYN brand panel (same classes as x-auth.humyn-panel, with lead-dashboard wording) --}}
    <div class="humyn-panel hidden lg:flex lg:w-[55%] relative overflow-hidden items-end p-16" aria-hidden="true">
        <div class="humyn-lines"></div>
        <div class="humyn-orb humyn-orb-violet"></div>
        <div class="humyn-orb humyn-orb-sun"></div>
        <div class="relative z-10 max-w-xl">
            <p class="humyn-eyebrow">USEO Lead Tracker &middot; Powered by Humyn</p>
            <h1 class="humyn-headline">
                Every lead.<br>
                <span class="humyn-energy-text">Tracked.</span>
            </h1>
            <p class="humyn-copy">
                Leads from your landing pages arrive here as they come in. Follow them up, mark the ones that convert, and see which campaigns work.
            </p>
            <div class="humyn-progress">
                <span>Live</span>
                <span class="humyn-progress-bar"><span></span></span>
            </div>
        </div>
    </div>
</div>
