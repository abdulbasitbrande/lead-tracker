<?php

use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Session;

use function Livewire\Volt\layout;
use function Livewire\Volt\rules;
use function Livewire\Volt\state;

layout('layouts.guest');

state(['email' => '']);

rules(['email' => ['required', 'string', 'email']]);

$sendPasswordResetLink = function () {
    $this->validate();

    // We will send the password reset link to this user. Once we have attempted
    // to send the link, we will examine the response then see the message we
    // need to show to the user. Finally, we'll send out a proper response.
    $status = Password::sendResetLink(
        $this->only('email')
    );

    if ($status != Password::RESET_LINK_SENT) {
        $this->addError('email', __($status));

        return;
    }

    $this->reset('email');

    Session::flash('status', __($status));
};

?>

<div class="auth-shell min-h-screen flex w-full bg-[#F7F8FA]">
    <!-- Left Column: Forgot Password Form -->
    <div class="auth-form-panel w-full lg:w-[45%] flex flex-col justify-center px-8 sm:px-16 lg:px-24 bg-white relative z-10 shadow-xl border-r border-[#E8EAED]">
        <div class="max-w-md w-full mx-auto space-y-8">
            <!-- Logo & Title -->
            <div>
                <a href="{{ route('lead-dashboards.login') }}" class="inline-block">
                    <x-application-logo on-dark class="w-auto h-20" />
                </a>
                <h2 class="mt-8 text-2xl font-black text-[#1A1D23] tracking-tight">
                    Reset Password
                </h2>
                <p class="mt-2 text-xs text-[#6B7280] font-medium tracking-wide leading-relaxed">
                    Forgot your password? No problem. Just let us know your email address and we will email you a password reset link that will allow you to choose a new one.
                </p>
            </div>

            <!-- Session Status -->
            <x-auth-session-status class="mb-4" :status="session('status')" />

            <!-- Form -->
            <form wire:submit="sendPasswordResetLink" class="space-y-6">
                <div class="space-y-4">
                    <!-- Email -->
                    <div>
                        <label for="email" class="block text-[11px] font-semibold text-[#6B7280] uppercase tracking-[0.06em] mb-1.5">
                            Email Address
                        </label>
                        <input id="email" wire:model="email" type="email" autocomplete="email" required autofocus 
                            class="appearance-none relative block w-full px-4 py-3 border border-[#E8EAED] placeholder-[#9CA3AF] text-[#1A1D23] rounded-lg focus:outline-none focus:ring-1 focus:ring-[#4F46E5] focus:border-[#4F46E5] focus:z-10 text-[13px] font-medium transition-all bg-white"
                            placeholder="name@company.com">
                        <x-input-error :messages="$errors->get('email')" class="mt-1.5" />
                    </div>
                </div>

                <!-- Submit Button -->
                <div>
                    <button type="submit" 
                        class="group relative w-full flex justify-center py-3.5 px-4 border border-transparent text-sm font-semibold rounded-lg text-white bg-[#4F46E5] hover:bg-[#4338CA] focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-[#4F46E5] transition-all shadow-[0_1px_2px_rgba(0,0,0,0.05)] cursor-pointer">
                        Email Password Reset Link
                    </button>
                </div>

                <!-- Back to sign-in -->
                <div class="text-center">
                    <a href="{{ route('lead-dashboards.login') }}" wire:navigate class="text-xs font-semibold text-[#4F46E5] hover:text-[#4338CA] transition-colors">
                        Back to sign-in
                    </a>
                </div>
            </form>

            <!-- Footer info -->
            <div class="pt-8 border-t border-[#E8EAED] text-[11px] text-[#9CA3AF] flex items-center justify-between gap-3">
                <span>© {{ date('Y') }} {{ \App\Support\Branding::title() }}. All rights reserved.</span>
                {{-- Set on Lead Dashboards → Branding (or BRAND_PRIVACY_URL) --}}
                @if ($privacyUrl = \App\Support\Branding::privacyUrl())
                    <a href="{{ $privacyUrl }}" target="_blank" rel="noopener" class="hover:text-gray-600 transition-colors">Privacy Policy</a>
                @endif
            </div>
        </div>
    </div>
    
    <x-auth.humyn-panel />
</div>
