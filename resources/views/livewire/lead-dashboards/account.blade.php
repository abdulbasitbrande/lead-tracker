<?php

use App\Models\User;
use App\Services\LeadDashboard\LeadAudit;
use App\Services\LeadDashboard\LeadDashboardAccess;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

/**
 * A team member's own account: name, email (their sign-in) and password. Admins change other people's on the Users
 * page; Members cannot open that page, so this is where they change their own.
 */
new #[Layout('layouts.admin')] class extends Component {
    public string $name = '';
    public string $email = '';

    public string $currentPassword = '';
    public string $newPassword = '';
    public string $newPassword_confirmation = '';

    public function mount(): void
    {
        $user = $this->user();
        $this->name = (string) $user->name;
        $this->email = (string) $user->email;
    }

    private function user(): User
    {
        $user = auth('web')->user();
        abort_unless(LeadDashboardAccess::canManage($user), 403);

        return $user;
    }

    public function saveProfile(): void
    {
        $user = $this->user();
        $this->email = mb_strtolower(trim($this->email));
        $this->validate([
            'name' => 'required|string|max:190',
            'email' => ['required', 'email', 'max:190', Rule::unique('users', 'email')->ignore($user->id)],
        ], ['email.unique' => 'Someone already has this email.']);

        $emailChanged = $this->email !== $user->email;
        $user->forceFill(['name' => trim($this->name), 'email' => $this->email])->save();
        if ($emailChanged) {
            LeadAudit::record('users', 'Changed their own sign-in email to ' . $user->email);
        }
        $this->dispatch('toast', message: 'Saved');
    }

    public function changePassword(): void
    {
        $user = $this->user();
        $this->validate([
            'currentPassword' => 'required|string',
            'newPassword' => ['required', 'string', 'confirmed', Password::min(8), 'max:190'],
        ], [], ['newPassword' => 'new password', 'currentPassword' => 'current password']);

        if (! Hash::check($this->currentPassword, $user->password)) {
            $this->addError('currentPassword', 'That is not your current password.');

            return;
        }
        $user->forceFill(['password' => Hash::make($this->newPassword)])->save();
        $this->reset('currentPassword', 'newPassword', 'newPassword_confirmation');
        LeadAudit::record('users', 'Changed their own password');
        $this->dispatch('toast', message: 'Password changed');
    }

    public function with(): array
    {
        $user = $this->user();

        return ['user' => $user, 'role' => LeadDashboardAccess::seesAll($user) ? 'Admin' : 'Member'];
    }

    public function rendering($view): void
    {
        $view->title('Account');
    }
}; ?>

<div class="p-4 sm:p-8 w-full">
    @php $input = 'w-full px-4 py-2.5 bg-white text-gray-900 border border-[var(--glass-border)] focus:border-blue-500 rounded-xl text-sm focus:ring-0'; $label = 'block text-xs font-bold uppercase tracking-wider text-[var(--text-muted)] mb-1.5'; $button = 'px-5 py-2.5 rounded-xl bg-[var(--accent-color)] text-white text-sm font-bold hover:opacity-90 transition'; @endphp
    <div class="max-w-2xl space-y-5">
        <div>
            <h1 class="text-3xl font-bold tracking-tight text-gray-900">Account</h1>
            <p class="text-[15px] text-[var(--text-secondary)] mt-1 font-medium">Signed in as <b>{{ $user->email }}</b> · {{ $role }}.</p>
        </div>

        <form wire:submit="saveProfile" class="glass-card p-6 space-y-4">
            <h2 class="text-sm font-bold">Your details</h2>
            <div><label class="{{ $label }}">Name</label><input wire:model="name" type="text" class="{{ $input }}">@error('name')<p class="text-xs text-rose-600 mt-1">{{ $message }}</p>@enderror</div>
            <div><label class="{{ $label }}">Email (your sign-in)</label><input wire:model="email" type="email" autocomplete="email" class="{{ $input }}">@error('email')<p class="text-xs text-rose-600 mt-1">{{ $message }}</p>@enderror</div>
            <div class="flex justify-end"><button type="submit" class="{{ $button }}">Save</button></div>
        </form>

        <form wire:submit="changePassword" class="glass-card p-6 space-y-4">
            <h2 class="text-sm font-bold">Change password</h2>
            <div><label class="{{ $label }}">Current password</label><input wire:model="currentPassword" type="password" autocomplete="current-password" class="{{ $input }}">@error('currentPassword')<p class="text-xs text-rose-600 mt-1">{{ $message }}</p>@enderror</div>
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div><label class="{{ $label }}">New password</label><input wire:model="newPassword" type="password" autocomplete="new-password" class="{{ $input }}">@error('newPassword')<p class="text-xs text-rose-600 mt-1">{{ $message }}</p>@enderror</div>
                <div><label class="{{ $label }}">Repeat new password</label><input wire:model="newPassword_confirmation" type="password" autocomplete="new-password" class="{{ $input }}"></div>
            </div>
            <div class="flex justify-end"><button type="submit" class="{{ $button }}">Change password</button></div>
        </form>
    </div>
</div>
