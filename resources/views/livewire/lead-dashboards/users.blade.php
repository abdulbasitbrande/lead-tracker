<?php

use App\Models\LeadDashboard;
use App\Models\User;
use App\Services\LeadDashboard\DashboardInput;
use App\Services\LeadDashboard\LeadDashboardAccess;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Volt\Component;

/**
 * Lead Dashboards → Users (docs/lead-dashboards.md, "Users"): the people who run the client lead dashboards.
 * Admin (role "Lead Dashboard Manager"): every client dashboard, creates and deletes them, manages these users.
 * Member (role "Lead Dashboard Member", an RM): only the client dashboards ticked here.
 * They sign in at /lead-dashboards/login. Only Lead Dashboard Admins open this page. Name, email and password are
 * changed here for people whose only roles are these; a super admin (User::SUPER_ADMIN_ROLE) changes their own on
 * their Account page. Someone removed earlier keeps their email: adding it again gives them access back.
 */
new #[Layout('layouts.admin')] class extends Component {
    public bool $showForm = false;

    #[Locked]
    public ?int $editingId = null;

    public string $name = '';
    public string $email = '';
    public string $password = '';
    public string $role = 'member';
    public array $dashboardIds = [];

    /** Shown once after creating a user or a new password: what to send them */
    public ?array $credentials = null;

    public function mount(): void
    {
        abort_unless(LeadDashboardAccess::seesAll(auth()->user()), 403);
    }

    private function orgId(): int
    {
        abort_unless(LeadDashboardAccess::seesAll(auth()->user()), 403);

        return (int) auth()->user()->org_id;
    }

    /** The people listed here: this organization's users with a Lead Dashboards role */
    private function people()
    {
        return User::where('org_id', $this->orgId())->role(LeadDashboardAccess::ROLES);
    }

    private function person(int $id): User
    {
        return $this->people()->find($id) ?? abort(404);
    }

    public function openNew(): void
    {
        $this->orgId();
        $this->resetErrorBag();
        $this->reset('editingId', 'name', 'email', 'dashboardIds', 'credentials');
        $this->role = 'member';
        $this->password = DashboardInput::password();
        $this->showForm = true;
    }

    public function edit(int $id): void
    {
        $user = $this->person($id);
        $this->resetErrorBag();
        $this->credentials = null;
        $this->editingId = $user->id;
        $this->name = (string) $user->name;
        $this->email = (string) $user->email;
        $this->password = '';
        $this->role = $user->hasRole(LeadDashboardAccess::ROLE) ? 'admin' : 'member';
        $this->dashboardIds = $user->leadDashboards()->pluck('lead_dashboards.id')->map(fn ($id) => (string) $id)->all();
        $this->showForm = true;
    }

    public function newPassword(): void
    {
        $this->password = DashboardInput::password();
    }

    public function closeForm(): void
    {
        $this->showForm = false;
        $this->reset('editingId', 'password', 'credentials');
    }

    public function save(): void
    {
        $orgId = $this->orgId();
        $user = $this->editingId ? $this->person($this->editingId) : null;
        // Name, email and password only for people who are just Lead Dashboards users
        $own = ! $user || LeadDashboardAccess::only($user);
        $this->email = mb_strtolower(trim($this->email));
        // Someone removed earlier (no roles left) comes back with the same email instead of "already taken"
        $returning = $user ? null : User::where('org_id', $orgId)->where('email', $this->email)->first();
        if ($returning && $returning->getRoleNames()->isNotEmpty()) {
            $returning = null;
        }

        $this->validate([
            'name' => $own ? 'required|string|max:190' : 'nullable',
            'email' => $own ? ['required', 'email', 'max:190', Rule::unique('users', 'email')->ignore($user?->id ?? $returning?->id)] : 'nullable',
            'password' => $user ? ($own ? ['nullable', 'string', Password::min(8)] : 'nullable') : ['required', 'string', Password::min(8)],
            'role' => 'required|in:admin,member',
            'dashboardIds' => 'array',
            'dashboardIds.*' => ['integer', Rule::exists('lead_dashboards', 'id')->where('org_id', $orgId)],
        ], [
            'email.unique' => 'Someone already has this email. Edit them in the list, or use another email.',
        ], ['dashboardIds' => 'clients']);
        if ($this->role === 'member' && ! $this->dashboardIds) {
            $this->addError('dashboardIds', 'Tick the clients this member looks after.');

            return;
        }
        // Nobody takes away their own admin rights here (they would lose this page)
        if ($user && $user->id === auth()->id() && $this->role !== 'admin' && ! $user->isAdmin()) {
            $this->addError('role', 'You cannot make yourself a member.');

            return;
        }

        if (! $user) {
            $user = $returning ?? new User;
            $user->forceFill([
                'org_id' => $orgId,
                'name' => trim($this->name),
                'email' => $this->email,
                'password' => Hash::make($this->password),
                'email_verified_at' => now(),
            ])->save();
            $this->credentials = ['name' => $user->name, 'email' => $user->email, 'password' => $this->password, 'new' => true];
        } elseif ($own) {
            $user->forceFill(['name' => trim($this->name), 'email' => $this->email])->save();
            if ($this->password !== '') {
                $user->forceFill(['password' => Hash::make($this->password)])->save();
                $this->credentials = ['name' => $user->name, 'email' => $user->email, 'password' => $this->password, 'new' => false];
            }
        }

        $keep = $this->role === 'admin' ? LeadDashboardAccess::ROLE : LeadDashboardAccess::MEMBER_ROLE;
        $drop = $keep === LeadDashboardAccess::ROLE ? LeadDashboardAccess::MEMBER_ROLE : LeadDashboardAccess::ROLE;
        if ($user->hasRole($drop)) {
            $user->removeRole($drop);
        }
        if (! $user->hasRole($keep)) {
            $user->assignRole($keep);
        }
        // Admins see every client; a member's clients are kept only while they are a member
        $user->leadDashboards()->sync($this->role === 'member' ? array_map('intval', $this->dashboardIds) : []);

        $clients = $this->role === 'member' ? LeadDashboard::whereIn('id', array_map('intval', $this->dashboardIds))->orderBy('name')->pluck('name')->implode(', ') : 'all clients';
        \App\Services\LeadDashboard\LeadAudit::record('users', ($this->editingId ? 'Changed ' : 'Added ') . $user->name . ' (' . $user->email . ') as ' . ($this->role === 'admin' ? 'Admin' : 'Member') . ': ' . $clients
            . ($this->credentials && ! $this->credentials['new'] ? '; new password' : ''));

        $this->password = '';
        $this->showForm = $this->credentials !== null;
        if (! $this->credentials) {
            $this->reset('editingId');
        }
        $this->dispatch('toast', message: $user->name . ' saved');
    }

    /**
     * Takes away this person's Lead Dashboards access. Someone who was only a Lead Dashboards user also gets a new
     * random password, so they cannot sign in at all; a super admin keeps that role.
     */
    public function removeAccess(int $id): void
    {
        $user = $this->person($id);
        abort_if($user->id === auth()->id(), 403);
        $only = LeadDashboardAccess::only($user);
        foreach (LeadDashboardAccess::ROLES as $role) {
            if ($user->hasRole($role)) {
                $user->removeRole($role);
            }
        }
        $user->leadDashboards()->detach();
        if ($only) {
            $user->forceFill(['password' => Hash::make(\Illuminate\Support\Str::random(40)), 'remember_token' => null])->save();
        }
        \App\Services\LeadDashboard\LeadAudit::record('users', 'Removed ' . $user->name . ' (' . $user->email . ') from Lead Dashboards' . ($only ? ' (can no longer sign in)' : ''));
        $this->dispatch('toast', message: $user->name . ' can no longer open Lead Dashboards');
    }

    public function with(): array
    {
        $orgId = $this->orgId();

        return [
            'superAdmins' => User::where('org_id', $orgId)->whereHas('roles', fn ($r) => $r->whereIn('name', User::SUPER_ADMIN_ROLES))->orderBy('name')->pluck('name'),
            'people' => $this->people()->with(['roles', 'leadDashboards:lead_dashboards.id,name'])->orderBy('name')->get(),
            'dashboards' => LeadDashboard::forOrg($orgId)->orderBy('name')->get(['id', 'name', 'is_active']),
            'editing' => $this->editingId ? $this->people()->find($this->editingId) : null,
        ];
    }

    public function rendering($view): void
    {
        $view->title('Lead Dashboards users');
    }
}; ?>

<div class="p-4 sm:p-8 w-full">
    <a href="{{ route('lead-dashboards.index') }}" wire:navigate class="inline-flex items-center gap-1 text-sm font-semibold text-[var(--text-secondary)] hover:text-[var(--accent-color)] mb-4">
        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-width="2.5" d="M15 19l-7-7 7-7"/></svg>Lead dashboards
    </a>
    <div class="flex flex-col md:flex-row justify-between items-start md:items-center mb-8 gap-4">
        <div>
            <h1 class="text-3xl font-bold tracking-tight text-gray-900">Users</h1>
            <p class="text-[15px] text-[var(--text-secondary)] mt-1 font-medium">The people who run the client lead dashboards. They sign in at <a href="{{ route('lead-dashboards.login') }}" target="_blank" class="text-[var(--accent-color)] hover:underline">{{ route('lead-dashboards.login') }}</a>.</p>
        </div>
        <button wire:click="openNew" class="px-5 py-2.5 rounded-xl bg-[var(--accent-color)] text-white text-sm font-bold hover:opacity-90 transition flex items-center gap-2">
            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-width="2.5" d="M12 5v14m7-7H5"/></svg>New user
        </button>
    </div>

    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 mb-6 text-sm">
        <div class="glass-card p-4"><p class="font-bold text-gray-900">Admin</p><p class="text-[var(--text-secondary)] mt-0.5">Every client dashboard. Creates and deletes them, and manages these users.</p></div>
        <div class="glass-card p-4"><p class="font-bold text-gray-900">Member (RM)</p><p class="text-[var(--text-secondary)] mt-0.5">Only the clients ticked for them: open their dashboards, logins, landing pages, settings, import and export.</p></div>
    </div>

    <div class="glass-card overflow-hidden">
        <div class="overflow-x-auto">
            {{-- app-cards: on phones each row is a card, its cells labelled by data-label (resources/css/app.css) --}}
            <table class="app-cards w-full text-sm">
                <thead>
                    <tr class="border-b border-[var(--glass-border)] text-left">
                        @foreach (['Name', 'Role', 'Clients', ''] as $h)
                            <th class="px-5 py-3 text-xs font-bold uppercase tracking-wider text-[var(--text-muted)]">{{ $h }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody class="divide-y divide-[var(--glass-border)]">
                    @forelse ($people as $person)
                        @php $isAdminRole = $person->hasRole(\App\Services\LeadDashboard\LeadDashboardAccess::ROLE); @endphp
                        <tr wire:key="person-{{ $person->id }}">
                            <td class="px-5 py-4">
                                <p class="font-semibold text-gray-900">{{ $person->name }} @if ($person->id === auth()->id())<span class="text-xs font-normal text-[var(--text-muted)]">(you)</span>@endif</p>
                                <p class="text-xs text-[var(--text-muted)] mt-0.5">{{ $person->email }}{{ \App\Services\LeadDashboard\LeadDashboardAccess::only($person) ? '' : ' · also a super admin' }}</p>
                            </td>
                            <td data-label="Role" class="px-5 py-4">
                                <span class="px-2.5 py-1 rounded-lg text-[11px] font-bold border {{ $isAdminRole ? 'bg-violet-50 text-violet-700 border-violet-200' : 'bg-gray-50 text-gray-700 border-gray-200' }}">{{ $isAdminRole ? 'Admin' : 'Member' }}</span>
                            </td>
                            <td data-label="Clients" data-span="2" class="px-5 py-4 text-[var(--text-secondary)]">
                                @if ($isAdminRole)
                                    All clients
                                @else
                                    {{ $person->leadDashboards->pluck('name')->implode(', ') ?: 'None yet' }}
                                @endif
                            </td>
                            <td class="px-5 py-4 text-right whitespace-nowrap">
                                <button wire:click="edit({{ $person->id }})" class="text-xs font-semibold text-[var(--accent-color)] hover:underline mr-3">Edit</button>
                                @if ($person->id !== auth()->id())
                                    <button wire:click="removeAccess({{ $person->id }})" wire:confirm="Remove {{ $person->name }}'s access to Lead Dashboards?{{ \App\Services\LeadDashboard\LeadDashboardAccess::only($person) ? ' They will no longer be able to sign in.' : ' They stay a super admin.' }}"
                                        class="text-xs font-semibold text-gray-500 hover:text-rose-600 hover:underline">Remove</button>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="px-5 py-10 text-center text-[var(--text-muted)]">No users yet. Add the first one with New user.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
    @if ($superAdmins->isNotEmpty())
        <p class="text-xs text-[var(--text-muted)] mt-3">Super admins see every client dashboard too, without being listed here: {{ $superAdmins->implode(', ') }}.</p>
    @endif

    @if ($showForm)
        @php $input = 'w-full px-4 py-2.5 bg-white text-gray-900 border border-[var(--glass-border)] focus:border-blue-500 rounded-xl text-sm focus:ring-0'; $label = 'block text-xs font-bold uppercase tracking-wider text-[var(--text-muted)] mb-1.5'; $own = ! $editing || \App\Services\LeadDashboard\LeadDashboardAccess::only($editing); @endphp
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4" wire:keydown.escape.window="closeForm">
            <div class="bg-white w-full max-w-2xl rounded-3xl p-6 sm:p-8 max-h-[92vh] overflow-y-auto">
                @if ($credentials)
                    <div class="text-center mb-6">
                        <div class="inline-flex w-14 h-14 rounded-2xl bg-emerald-50 text-emerald-600 items-center justify-center mb-4">
                            <svg class="w-7 h-7" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7"/></svg>
                        </div>
                        <h2 class="text-xl font-bold text-gray-900">{{ $credentials['new'] ? $credentials['name'] . ' can sign in now' : 'New password for ' . $credentials['name'] }}</h2>
                        <p class="text-sm text-[var(--text-secondary)] mt-1">Send them these details. The password is shown only now; you can set a new one later.</p>
                    </div>
                    @php $details = "Lead Tracker sign-in\nLink: " . route('lead-dashboards.login') . "\nEmail: " . $credentials['email'] . "\nPassword: " . $credentials['password'] . "\n"; @endphp
                    <div x-data="{ copyAll(el) { navigator.clipboard.writeText(@js($details)); el.textContent = 'Copied'; setTimeout(() => el.textContent = 'Copy all', 1500) } }">
                        <div class="flex justify-end mb-2">
                            <button type="button" x-on:click="copyAll($el)" class="px-3 py-1.5 rounded-lg border border-[var(--glass-border)] bg-white text-xs font-semibold text-gray-700 hover:border-[var(--accent-color)]">Copy all</button>
                        </div>
                        <div class="rounded-2xl border border-[var(--glass-border)] divide-y divide-[var(--glass-border)] text-sm">
                            @foreach (['Sign-in link' => route('lead-dashboards.login'), 'Email' => $credentials['email'], 'Password' => $credentials['password']] as $l => $value)
                                <div class="flex items-center justify-between gap-3 px-4 py-3">
                                    <span class="text-[var(--text-muted)] shrink-0">{{ $l }}</span>
                                    <span class="flex items-center gap-2 min-w-0">
                                        <code class="font-mono font-semibold text-gray-900 truncate">{{ $value }}</code>
                                        <button type="button" x-on:click="navigator.clipboard.writeText(@js($value)); $el.textContent = 'Copied'" class="text-xs font-semibold text-[var(--accent-color)] shrink-0">Copy</button>
                                    </span>
                                </div>
                            @endforeach
                        </div>
                    </div>
                    <div class="flex justify-end mt-6">
                        <button wire:click="closeForm" class="px-5 py-2.5 rounded-xl bg-[var(--accent-color)] text-white text-sm font-bold">Done</button>
                    </div>
                @else
                    <form wire:submit="save">
                        <div class="flex items-center justify-between mb-6">
                            <h2 class="text-xl font-bold text-gray-900">{{ $editing ? 'Edit ' . $editing->name : 'New user' }}</h2>
                            <button type="button" wire:click="closeForm" class="text-gray-400 hover:text-gray-700 text-2xl leading-none" aria-label="Close">&times;</button>
                        </div>
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                            @if ($own)
                                <div>
                                    <label class="{{ $label }}">Name *</label>
                                    <input wire:model="name" type="text" class="{{ $input }}" placeholder="e.g. Sara Ahmed">
                                    @error('name')<p class="text-xs text-rose-600 mt-1">{{ $message }}</p>@enderror
                                </div>
                                <div>
                                    <label class="{{ $label }}">Email (signs in with it) *</label>
                                    <input wire:model="email" type="email" autocomplete="off" class="{{ $input }}" placeholder="name@company.com">
                                    @error('email')<p class="text-xs text-rose-600 mt-1">{{ $message }}</p>@enderror
                                </div>
                                <div class="sm:col-span-2">
                                    <label class="{{ $label }}">{{ $editing ? 'New password (leave empty to keep it)' : 'Password *' }}</label>
                                    <div class="flex gap-2">
                                        <input wire:model="password" type="text" autocomplete="off" class="{{ $input }} font-mono">
                                        <button type="button" wire:click="newPassword" class="px-3 rounded-xl border border-[var(--glass-border)] text-xs font-semibold whitespace-nowrap">{{ $editing ? 'Suggest one' : 'New' }}</button>
                                    </div>
                                    @error('password')<p class="text-xs text-rose-600 mt-1">{{ $message }}</p>@enderror
                                </div>
                            @else
                                <p class="sm:col-span-2 rounded-xl bg-gray-50 px-4 py-3 text-sm text-[var(--text-secondary)]">{{ $editing->email }} is also a super admin: they change their own name, email and password on their Account page. Here you choose their Lead Dashboards role and clients.</p>
                            @endif

                            <div class="sm:col-span-2">
                                <label class="{{ $label }}">Role *</label>
                                <div class="grid grid-cols-1 sm:grid-cols-2 gap-2">
                                    @foreach (['admin' => ['Admin', 'Every client; creates and deletes them; manages users'], 'member' => ['Member (RM)', 'Only the clients ticked below']] as $value => [$title, $hint])
                                        <label class="flex items-start gap-3 rounded-xl border px-4 py-3 cursor-pointer {{ $role === $value ? 'border-[var(--accent-color)] bg-violet-50' : 'border-[var(--glass-border)]' }}">
                                            <input type="radio" wire:model.live="role" value="{{ $value }}" class="mt-1">
                                            <span><span class="block text-sm font-bold text-gray-900">{{ $title }}</span><span class="block text-xs text-[var(--text-muted)]">{{ $hint }}</span></span>
                                        </label>
                                    @endforeach
                                </div>
                                @error('role')<p class="text-xs text-rose-600 mt-1">{{ $message }}</p>@enderror
                            </div>

                            @if ($role === 'member')
                                <div class="sm:col-span-2">
                                    <label class="{{ $label }}">Clients they look after *</label>
                                    <div class="rounded-xl border border-[var(--glass-border)] max-h-60 overflow-y-auto divide-y divide-[var(--glass-border)]">
                                        @forelse ($dashboards as $d)
                                            <label class="flex items-center gap-3 px-4 py-2.5 cursor-pointer hover:bg-black/5" wire:key="client-{{ $d->id }}">
                                                <input type="checkbox" wire:model="dashboardIds" value="{{ $d->id }}">
                                                <span class="text-sm text-gray-900">{{ $d->name }}</span>
                                                @unless ($d->is_active)<span class="text-[11px] text-[var(--text-muted)]">(disabled)</span>@endunless
                                            </label>
                                        @empty
                                            <p class="px-4 py-3 text-sm text-[var(--text-muted)]">No client dashboards yet.</p>
                                        @endforelse
                                    </div>
                                    @error('dashboardIds')<p class="text-xs text-rose-600 mt-1">{{ $message }}</p>@enderror
                                </div>
                            @endif
                        </div>
                        <div class="flex justify-end gap-2 mt-6">
                            <button type="button" wire:click="closeForm" class="px-5 py-2.5 rounded-xl border border-[var(--glass-border)] text-sm font-semibold">Cancel</button>
                            <button type="submit" class="px-5 py-2.5 rounded-xl bg-[var(--accent-color)] text-white text-sm font-bold">{{ $editing ? 'Save' : 'Create user' }}</button>
                        </div>
                    </form>
                @endif
            </div>
        </div>
    @endif
</div>
