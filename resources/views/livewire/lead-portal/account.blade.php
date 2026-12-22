<?php

use App\Livewire\LeadPortal\ResolvesLeadDashboard;
use App\Services\LeadDashboard\NewLeadNotifier;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

/**
 * The client's own login: name, email for new-lead alerts, and password.
 */
new #[Layout('layouts.lead-portal')] class extends Component {
    use ResolvesLeadDashboard;

    public string $name = '';
    public string $email = '';
    public bool $emailNewLeads = true;

    public string $currentPassword = '';
    public string $newPassword = '';
    public string $newPassword_confirmation = '';

    public function mount(string $slug): void
    {
        $this->slug = $slug;
        $user = $this->leadUser();
        $this->dashboard();
        $this->name = $user->name;
        $this->email = (string) $user->email;
        $this->emailNewLeads = (bool) $user->email_new_leads;
    }

    public function saveProfile(): void
    {
        $this->validate(['name' => 'required|string|max:190', 'email' => 'nullable|email|max:190']);
        $this->leadUser()->update(['name' => $this->name, 'email' => $this->email ?: null, 'email_new_leads' => $this->emailNewLeads]);
        $this->toast('Saved');
    }

    public function changePassword(): void
    {
        $this->validate([
            'currentPassword' => 'required|string',
            'newPassword' => ['required', 'confirmed', Password::min(8)],
        ], [], ['newPassword' => 'new password', 'currentPassword' => 'current password']);

        $user = $this->leadUser();
        if (! Hash::check($this->currentPassword, $user->password)) {
            $this->addError('currentPassword', 'That is not your current password.');

            return;
        }
        $user->update(['password' => $this->newPassword]);
        $this->reset('currentPassword', 'newPassword', 'newPassword_confirmation');
        $this->toast('Password changed');
    }

    public function with(): array
    {
        return ['user' => $this->leadUser(), 'mailOn' => NewLeadNotifier::mailConfigured()];
    }

    public function rendering($view): void
    {
        $view->title('Account');
    }
}; ?>

<div class="max-w-2xl space-y-5">
    <div>
        <h1 class="text-3xl font-bold tracking-tight text-gray-900">Account</h1>
        <p class="text-[15px] text-[var(--text-secondary)] mt-1 font-medium">Signed in as <b>{{ $user->username }}</b> · {{ $user->roleLabel() }}.</p>
    </div>

    <form wire:submit="saveProfile" class="glass-card p-5 space-y-4">
        <h2 class="text-sm font-bold">Your details</h2>
        <div><label class="lp-label">Name</label><input wire:model="name" type="text" class="lp-input">@error('name')<p class="text-xs text-rose-600 mt-1">{{ $message }}</p>@enderror</div>
        <div><label class="lp-label">Email for new-lead alerts</label><input wire:model="email" type="email" class="lp-input">@error('email')<p class="text-xs text-rose-600 mt-1">{{ $message }}</p>@enderror</div>
        <label class="flex items-start gap-2 cursor-pointer">
            <input wire:model="emailNewLeads" type="checkbox" class="mt-0.5 rounded border-[#C9D3E3] text-[#5D87FF] focus:ring-[#5D87FF]/20">
            <span class="text-sm">Email me when a new lead comes in
                <span class="block text-xs text-[#7C8FAC]">{{ $mailOn ? 'You always get a pop-up here while the dashboard is open.' : 'Email alerts are not switched on yet; new leads pop up here while the dashboard is open.' }}</span>
            </span>
        </label>
        <div class="flex justify-end"><button type="submit" class="lp-btn lp-btn-primary">Save</button></div>
    </form>

    <form wire:submit="changePassword" class="glass-card p-5 space-y-4">
        <h2 class="text-sm font-bold">Change password</h2>
        <div><label class="lp-label">Current password</label><input wire:model="currentPassword" type="password" autocomplete="current-password" class="lp-input">@error('currentPassword')<p class="text-xs text-rose-600 mt-1">{{ $message }}</p>@enderror</div>
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
            <div><label class="lp-label">New password</label><input wire:model="newPassword" type="password" autocomplete="new-password" class="lp-input">@error('newPassword')<p class="text-xs text-rose-600 mt-1">{{ $message }}</p>@enderror</div>
            <div><label class="lp-label">Repeat new password</label><input wire:model="newPassword_confirmation" type="password" autocomplete="new-password" class="lp-input"></div>
        </div>
        <div class="flex justify-end"><button type="submit" class="lp-btn lp-btn-primary">Change password</button></div>
    </form>
</div>
