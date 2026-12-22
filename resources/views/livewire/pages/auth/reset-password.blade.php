<?php

use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules;

use function Livewire\Volt\layout;
use function Livewire\Volt\rules;
use function Livewire\Volt\state;

layout('layouts.guest');

state('token')->locked();

state([
    'email' => fn () => request()->string('email')->value(),
    'password' => '',
    'password_confirmation' => ''
]);

rules([
    'token' => ['required'],
    'email' => ['required', 'string', 'email'],
    'password' => ['required', 'string', 'confirmed', Rules\Password::defaults()],
]);

$resetPassword = function () {
    $this->validate();

    // Here we will attempt to reset the user's password. If it is successful we
    // will update the password on an actual user model and persist it to the
    // database. Otherwise we will parse the error and return the response.
    $status = Password::reset(
        $this->only('email', 'password', 'password_confirmation', 'token'),
        function ($user) {
            $user->forceFill([
                'password' => Hash::make($this->password),
                'remember_token' => Str::random(60),
            ])->save();

            event(new PasswordReset($user));
        }
    );

    // If the password was successfully reset, we will redirect the user back to
    // the application's home authenticated view. If there is an error we can
    // redirect them back to where they came from with their error message.
    if ($status != Password::PASSWORD_RESET) {
        $this->addError('email', __($status));

        return;
    }

    Session::flash('status', __($status));

    $this->redirectRoute('lead-dashboards.login');
};

?>

<div class="auth-shell min-h-screen flex w-full bg-[#F7F8FA]">
    <!-- Left Column: Reset Password Form -->
    <div class="auth-form-panel w-full lg:w-[45%] flex flex-col justify-center px-8 sm:px-16 lg:px-24 bg-white relative z-10 shadow-xl border-r border-[#E8EAED]">
        <div class="max-w-md w-full mx-auto space-y-8">
            <!-- Logo & Title -->
            <div>
                <a href="{{ route('lead-dashboards.login') }}" class="inline-block">
                    <x-application-logo on-dark class="w-auto h-20" />
                </a>
                <h2 class="mt-8 text-2xl font-black text-[#1A1D23] tracking-tight">
                    Choose new password
                </h2>
                <p class="mt-2 text-xs text-[#6B7280] font-medium tracking-wide">
                    Please enter your email and choose a strong password to reset your account credentials.
                </p>
            </div>

            <!-- Form -->
            <form wire:submit="resetPassword" class="space-y-6">
                <div class="space-y-4">
                    <!-- Email Address -->
                    <div>
                        <label for="email" class="block text-[11px] font-semibold text-[#6B7280] uppercase tracking-[0.06em] mb-1.5">
                            Email Address
                        </label>
                        <input id="email" wire:model="email" type="email" autocomplete="username" required autofocus 
                            class="appearance-none relative block w-full px-4 py-3 border border-[#E8EAED] placeholder-[#9CA3AF] text-[#1A1D23] rounded-lg focus:outline-none focus:ring-1 focus:ring-[#4F46E5] focus:border-[#4F46E5] focus:z-10 text-[13px] font-medium transition-all bg-white"
                            placeholder="name@company.com">
                        <x-input-error :messages="$errors->get('email')" class="mt-1.5" />
                    </div>

                    <!-- Password -->
                    <div>
                        <label for="password" class="block text-[11px] font-semibold text-[#6B7280] uppercase tracking-[0.06em] mb-1.5">
                            New Password
                        </label>
                        <input id="password" wire:model="password" type="password" autocomplete="new-password" required
                            class="appearance-none relative block w-full px-4 py-3 border border-[#E8EAED] placeholder-[#9CA3AF] text-[#1A1D23] rounded-lg focus:outline-none focus:ring-1 focus:ring-[#4F46E5] focus:border-[#4F46E5] focus:z-10 text-[13px] font-medium transition-all bg-white"
                            placeholder="••••••••••••">
                        <x-input-error :messages="$errors->get('password')" class="mt-1.5" />
                    </div>

                    <!-- Confirm Password -->
                    <div>
                        <label for="password_confirmation" class="block text-[11px] font-semibold text-[#6B7280] uppercase tracking-[0.06em] mb-1.5">
                            Confirm New Password
                        </label>
                        <input id="password_confirmation" wire:model="password_confirmation" type="password" autocomplete="new-password" required
                            class="appearance-none relative block w-full px-4 py-3 border border-[#E8EAED] placeholder-[#9CA3AF] text-[#1A1D23] rounded-lg focus:outline-none focus:ring-1 focus:ring-[#4F46E5] focus:border-[#4F46E5] focus:z-10 text-[13px] font-medium transition-all bg-white"
                            placeholder="••••••••••••">
                        <x-input-error :messages="$errors->get('password_confirmation')" class="mt-1.5" />
                    </div>
                </div>

                <!-- Submit Button -->
                <div>
                    <button type="submit" 
                        class="group relative w-full flex justify-center py-3.5 px-4 border border-transparent text-sm font-semibold rounded-lg text-white bg-[#4F46E5] hover:bg-[#4338CA] focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-[#4F46E5] transition-all shadow-[0_1px_2px_rgba(0,0,0,0.05)] cursor-pointer">
                        Reset Password
                    </button>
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
