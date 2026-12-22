<?php

use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/**
 * Admin sign-in for Lead Tracker only (/lead-dashboards/login). Same look as the CRM sign-in (pages/auth/login),
 * without the workspace choice, company name or privacy link. Posts to LeadDashboard\AdminLoginController.
 */
new #[Layout('layouts.guest', ['metaDescription' => 'Admin sign-in for Lead Tracker: client lead dashboards, new leads and follow-ups.']), Title('USEO Lead Tracker · Admin sign-in')] class extends Component {
}; ?>

<div class="auth-shell min-h-screen flex w-full bg-[#F7F8FA]">
    <!-- Left column: sign-in form -->
    <div class="auth-form-panel w-full lg:w-[45%] flex flex-col justify-center px-8 sm:px-16 lg:px-24 bg-white relative z-10 shadow-xl border-r border-[#E8EAED]">
        <div class="max-w-md w-full mx-auto space-y-8">
            <div>
                <div class="flex items-center gap-3">
                    {{-- HUMYN mark: the violet and sun circles of the panel on the right (humyn-orb-violet / humyn-orb-sun) --}}
                    <div class="relative w-11 h-11 flex-shrink-0" role="img" aria-label="HUMYN">
                        <span class="absolute rounded-full" style="width: 34px; height: 34px; right: 0; bottom: 0; background: radial-gradient(circle at 34% 32%, #C7A8F5 0%, #8F4FE6 26%, #6A2BC4 55%, #351673 85%); box-shadow: 0 0 18px 2px rgba(120, 53, 213, 0.45);"></span>
                        <span class="absolute rounded-full" style="width: 22px; height: 22px; left: 0; top: 0; background: radial-gradient(circle at 40% 32%, #FFF1CF 0%, #FFE6A7 18%, #FF9A5C 52%, #C9502E 90%); box-shadow: 0 0 12px rgba(255, 122, 74, 0.35); mix-blend-mode: screen; opacity: 0.92;"></span>
                    </div>
                    <span class="flex flex-col leading-tight">
                        <span class="font-black text-xl tracking-tight text-[#1A1D23]">USEO Lead Tracker</span>
                        <span class="mt-0.5 font-medium text-[11px] text-[#9CA3AF]">(Powered by HUMYN)</span>
                    </span>
                </div>
                <p class="mt-8 text-[11px] font-semibold text-[#6B7280] uppercase tracking-[0.06em]">Admin sign-in</p>
                <h2 class="mt-1 text-2xl font-black text-[#1A1D23] tracking-tight">
                    Welcome back
                </h2>
                <p class="mt-2 text-xs text-[#6B7280] font-medium tracking-wide">
                    Sign in with your admin email and password to manage client lead dashboards, follow up on new leads and track every enquiry.
                </p>
                @if (session('idle_logout') || request()->boolean('idle'))
                    <p class="mt-4 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs font-semibold text-amber-800" role="status">
                        For security you were signed out after {{ (int) config('auth.idle_timeout', 20) }} {{ (int) config('auth.idle_timeout', 20) === 1 ? 'minute' : 'minutes' }} without activity. Sign in again to continue.
                    </p>
                @endif
            </div>

            <form method="POST" action="{{ route('lead-dashboards.login.post') }}" class="space-y-6">
                @csrf

                <div class="space-y-4">
                    <!-- Email -->
                    <div>
                        <label for="email" class="block text-[11px] font-semibold text-[#6B7280] uppercase tracking-[0.06em] mb-1.5">
                            Email Address
                        </label>
                        <input id="email" name="email" type="email" autocomplete="email" required autofocus
                            value="{{ old('email') }}"
                            class="appearance-none relative block w-full px-4 py-3 border border-[#E8EAED] placeholder-[#9CA3AF] text-[#1A1D23] rounded-lg focus:outline-none focus:ring-1 focus:ring-[#4F46E5] focus:border-[#4F46E5] focus:z-10 text-[13px] font-medium transition-all bg-white"
                            placeholder="name@company.com">
                        <x-input-error :messages="$errors->get('email')" class="mt-1.5" />
                    </div>

                    <!-- Password -->
                    <div>
                        <div class="flex justify-between items-center mb-1.5">
                            <label for="password" class="block text-[11px] font-semibold text-[#6B7280] uppercase tracking-[0.06em]">
                                Password
                            </label>
                            @if (Route::has('password.request'))
                                <a href="{{ route('password.request') }}" wire:navigate class="text-xs font-semibold text-[#4F46E5] hover:text-[#4338CA] transition-colors">
                                    Forgot Password?
                                </a>
                            @endif
                        </div>
                        <input id="password" name="password" type="password" autocomplete="current-password" required
                            class="appearance-none relative block w-full px-4 py-3 border border-[#E8EAED] placeholder-[#9CA3AF] text-[#1A1D23] rounded-lg focus:outline-none focus:ring-1 focus:ring-[#4F46E5] focus:border-[#4F46E5] focus:z-10 text-[13px] font-medium transition-all bg-white"
                            placeholder="••••••••••••">
                        <x-input-error :messages="$errors->get('password')" class="mt-1.5" />
                    </div>
                </div>

                <!-- Submit Button -->
                <div>
                    <button type="submit"
                        class="group relative w-full flex justify-center py-3.5 px-4 border border-transparent text-sm font-semibold rounded-lg text-white bg-[#4F46E5] hover:bg-[#4338CA] focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-[#4F46E5] transition-all shadow-[0_1px_2px_rgba(0,0,0,0.05)] cursor-pointer">
                        Sign in to Lead Tracker
                    </button>
                </div>
            </form>

            <!-- Footer info -->
            <div class="pt-8 border-t border-[#E8EAED] text-[11px] text-[#9CA3AF]">
                <span>For Lead Dashboard admins only. Every new lead, follow-up and status change in one place.</span>
            </div>
        </div>
    </div>

    <!-- Right column: brand panel (public/css/humyn-auth.css) -->
    <div class="humyn-panel hidden lg:flex lg:w-[55%] relative overflow-hidden items-end p-16" aria-hidden="true">
        <div class="humyn-lines"></div>
        <div class="humyn-orb humyn-orb-violet"></div>
        <div class="humyn-orb humyn-orb-sun"></div>

        <div class="relative z-10 max-w-xl">
            <p class="humyn-eyebrow">Lead Tracker &middot; Admin</p>
            <h1 class="humyn-headline">
                Every lead.<br>
                <span class="humyn-energy-text">Followed up.</span>
            </h1>
            <p class="humyn-copy">
                Capture enquiries from every landing page, see where each lead came from, and keep your clients' sales teams on top of every follow-up.
            </p>
            <div class="humyn-progress">
                <span>Leads ready</span>
                <span class="humyn-progress-bar"><span></span></span>
            </div>
        </div>
    </div>
</div>
