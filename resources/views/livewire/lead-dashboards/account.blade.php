<?php

use App\Models\User;
use App\Services\LeadDashboard\LeadAudit;
use App\Services\LeadDashboard\LeadDashboardAccess;
use App\Support\Branding;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;
use Livewire\WithFileUploads;

/**
 * A team member's own account: name, email (their sign-in), photo and password, and deleting the account. Admins
 * change other people's on the Users page; Members cannot open that page, so this is where they change their own.
 */
new #[Layout('layouts.admin')] class extends Component {
    use WithFileUploads;

    public string $name = '';
    public string $email = '';

    public $photo = null;

    public bool $showDelete = false;
    public string $deletePassword = '';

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
            // 1 MB as in the CRM; not SVG, which can carry scripts
            'photo' => 'nullable|image|mimes:png,jpg,jpeg,webp,gif|max:1024',
        ], ['email.unique' => 'Someone already has this email.']);

        $emailChanged = $this->email !== $user->email;
        $user->forceFill(['name' => trim($this->name), 'email' => $this->email]);
        if ($this->photo) {
            $old = $user->avatar;
            $user->avatar = $this->photo->store(Branding::AVATARS, 'public');
            $this->forgetPhoto($old);
            $this->reset('photo');
        }
        $user->save();
        if ($emailChanged) {
            LeadAudit::record('users', 'Changed their own sign-in email to ' . $user->email);
        }
        $this->dispatch('toast', message: 'Saved');
    }

    public function removePhoto(): void
    {
        $user = $this->user();
        $this->forgetPhoto($user->avatar);
        $user->forceFill(['avatar' => null])->save();
        $this->reset('photo');
        $this->dispatch('toast', message: 'Photo removed');
    }

    private function forgetPhoto(?string $path): void
    {
        if ($path && str_starts_with($path, Branding::AVATARS . '/')) {
            Storage::disk('public')->delete($path);
        }
    }

    /**
     * Deletes the signed-in person's own account, after their password. Client dashboards, leads and the activity
     * log stay (the log keeps their name). The only admin left cannot go: nobody could manage the users after.
     */
    public function deleteAccount()
    {
        $user = $this->user();
        $this->validate(['deletePassword' => 'required|string'], [], ['deletePassword' => 'password']);
        if (! Hash::check($this->deletePassword, $user->password)) {
            $this->addError('deletePassword', 'That is not your password.');

            return null;
        }
        if ($this->onlyAdmin($user)) {
            $this->addError('deletePassword', 'You are the only admin. Make someone else an admin on the Users page first.');

            return null;
        }

        LeadAudit::record('users', 'Deleted their own account (' . $user->email . ')');
        $this->forgetPhoto($user->avatar);
        // A reset link already sent to them stops working too
        rescue(fn () => \Illuminate\Support\Facades\Password::broker()->deleteToken($user), null, false);
        Auth::guard('web')->logout();
        $user->leadDashboards()->detach();
        $user->delete();
        session()->invalidate();
        session()->regenerateToken();

        return $this->redirect(route('lead-dashboards.login'));
    }

    private function onlyAdmin(User $user): bool
    {
        return LeadDashboardAccess::seesAll($user)
            && User::where('org_id', $user->org_id)->whereKeyNot($user->id)->get()->filter(fn (User $other) => LeadDashboardAccess::seesAll($other))->isEmpty();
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

        return ['user' => $user, 'role' => LeadDashboardAccess::seesAll($user) ? 'Admin' : 'Member', 'photoUrl' => $user->avatarUrl(), 'onlyAdmin' => $this->onlyAdmin($user)];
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
            <div>
                <label class="{{ $label }}" for="account-photo">Photo</label>
                <div class="flex items-center gap-4">
                    @if ($photoUrl)
                        <img src="{{ $photoUrl }}" alt="Your photo" class="h-14 w-14 rounded-full object-cover border border-[var(--glass-border)]">
                    @else
                        <span class="h-14 w-14 rounded-full bg-[var(--accent-light)] text-[var(--accent-color)] text-sm font-black flex items-center justify-center" aria-hidden="true">{{ $user->initials() }}</span>
                    @endif
                    <div class="min-w-0 flex-1">
                        <input id="account-photo" wire:model="photo" type="file" accept="image/png,image/jpeg,image/webp,image/gif" class="block w-full text-sm text-[var(--text-secondary)] file:mr-3 file:py-2 file:px-4 file:rounded-xl file:border-0 file:text-sm file:font-semibold file:bg-[var(--accent-light)] file:text-[var(--accent-color)]">
                        <p class="text-xs text-[var(--text-muted)] mt-1"><span wire:loading wire:target="photo">Uploading… </span>PNG, JPG, WebP or GIF, up to 1 MB. Saved with the Save button.</p>
                        @if ($user->avatar)
                            <button type="button" wire:click="removePhoto" wire:confirm="Remove your photo?" class="text-xs font-semibold text-rose-600 hover:underline">Remove photo</button>
                        @endif
                    </div>
                </div>
                @error('photo')<p class="text-xs text-rose-600 mt-1">{{ $message }}</p>@enderror
            </div>
            <div class="flex justify-end"><button type="submit" class="{{ $button }}" wire:loading.attr="disabled" wire:target="saveProfile,photo">Save</button></div>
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

        <div class="glass-card p-6 space-y-3">
            <h2 class="text-sm font-bold">Delete account</h2>
            <p class="text-sm text-[var(--text-secondary)]">Your sign-in is removed for good. Client dashboards, their leads and the activity log stay.</p>
            @if ($onlyAdmin)
                <p class="text-sm text-[var(--text-secondary)]">You are the only admin, so this account cannot be deleted. Make someone else an admin on the Users page first.</p>
            @elseif (! $showDelete)
                <div><button type="button" wire:click="$set('showDelete', true)" class="px-5 py-2.5 border border-rose-300 text-rose-700 text-sm font-bold rounded-xl hover:bg-rose-50">Delete my account</button></div>
            @else
                <form wire:submit="deleteAccount" class="space-y-3">
                    <div><label class="{{ $label }}" for="delete-password">Your password, to confirm</label><input id="delete-password" wire:model="deletePassword" type="password" autocomplete="current-password" class="{{ $input }}">@error('deletePassword')<p class="text-xs text-rose-600 mt-1">{{ $message }}</p>@enderror</div>
                    <div class="flex justify-end gap-2">
                        <button type="button" wire:click="$set('showDelete', false)" class="px-5 py-2.5 border border-[var(--glass-border)] text-sm font-bold rounded-xl">Cancel</button>
                        <button type="submit" class="px-5 py-2.5 bg-rose-600 text-white text-sm font-bold rounded-xl hover:bg-rose-700">Delete my account for good</button>
                    </div>
                </form>
            @endif
        </div>
    </div>
</div>
