<?php

use App\Livewire\LeadPortal\ResolvesLeadDashboard;
use App\Models\LeadDashboardUser;
use App\Services\LeadDashboard\DashboardInput;
use App\Services\LeadDashboard\LeadHistory;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

/**
 * The client's own sales team on their lead dashboard (owners and heads of sales): add people by role (Head of
 * Sales, Qualifier, Sales Manager…), change roles, reset passwords, disable or remove logins.
 */
new #[Layout('layouts.lead-portal')] class extends Component {
    use ResolvesLeadDashboard;

    public bool $showAdd = false;

    public array $form = ['name' => '', 'username' => '', 'email' => '', 'role' => 'sales_manager', 'password' => ''];

    public ?int $resetId = null;

    public string $resetPassword = '';

    /** Shown once after adding or resetting: ['name', 'username', 'password'] */
    public ?array $credentials = null;

    public function mount(string $slug): void
    {
        $this->slug = $slug;
        $this->dashboard();
        abort_unless($this->leadUser()->canManageTeam(), 403);
    }

    private function me(): LeadDashboardUser
    {
        $me = $this->leadUser();
        abort_unless($me->canManageTeam(), 403);

        return $me;
    }

    /** A teammate this login may change (a Head of Sales cannot change owners; nobody changes themselves here) */
    private function member(int $id): LeadDashboardUser
    {
        $me = $this->me();
        $member = LeadDashboardUser::where('lead_dashboard_id', $this->dashboard()->id)->findOrFail($id);
        abort_if((int) $member->id === (int) $me->id, 403, 'Change your own login on the Account page.');
        abort_if($member->role === 'owner' && $me->role !== 'owner', 403);

        return $member;
    }

    public function openAdd(): void
    {
        $this->me();
        $this->resetErrorBag();
        $this->form = ['name' => '', 'username' => '', 'email' => '', 'role' => 'sales_manager', 'password' => DashboardInput::password()];
        $this->showAdd = true;
    }

    public function add(): void
    {
        $me = $this->me();
        $dashboardId = $this->dashboard()->id;
        $this->form['username'] = mb_strtolower(trim($this->form['username']));
        $data = $this->validate([
            'form.name' => 'required|string|max:190',
            'form.username' => ['required', 'string', 'min:3', 'max:60', 'regex:/^[a-z0-9._@\-]+$/', Rule::unique('lead_dashboard_users', 'username')->where('lead_dashboard_id', $dashboardId)],
            'form.email' => 'nullable|email|max:190',
            'form.role' => ['required', Rule::in($me->assignableRoles())],
            'form.password' => ['required', 'string', Password::min(8)],
        ], [
            'form.username.regex' => 'Use letters, numbers, dots, dashes or @ only (no spaces).',
            'form.username.unique' => 'Someone in the team already has that username.',
        ], ['form.name' => 'name', 'form.username' => 'username', 'form.email' => 'email', 'form.role' => 'role', 'form.password' => 'password'])['form'];

        $user = LeadDashboardUser::create([...$data, 'lead_dashboard_id' => $dashboardId, 'email' => $data['email'] ?: null]);
        LeadHistory::record($dashboardId, null, 'updated', $user->name . ' added to the team as ' . $user->roleLabel());
        $this->credentials = ['name' => $user->name, 'username' => $user->username, 'password' => $data['password']];
        $this->showAdd = false;
        $this->form['password'] = '';
    }

    public function setRole(int $id, string $role): void
    {
        abort_unless(in_array($role, $this->me()->assignableRoles(), true), 403);
        $member = $this->member($id);
        if ($member->role === 'owner' && $role !== 'owner' && $this->ownersLeft($member) === 0) {
            $this->toast('Not changed', 'The dashboard needs at least one active owner.', 'error');

            return;
        }
        $member->update(['role' => $role]);
        LeadHistory::record($member->lead_dashboard_id, null, 'updated', $member->name . ' is now ' . $member->roleLabel());
        $this->toast('Role changed', $member->name . ' is now ' . $member->roleLabel());
    }

    public function toggleActive(int $id): void
    {
        abort_unless($this->leadUser()->canRemoveTeam(), 403, 'Members of the agency do not disable or remove anyone here.');
        $member = $this->member($id);
        if ($member->is_active && $member->role === 'owner' && $this->ownersLeft($member) === 0) {
            $this->toast('Not changed', 'The dashboard needs at least one active owner.', 'error');

            return;
        }
        $member->forceFill(['is_active' => ! $member->is_active, 'remember_token' => \Illuminate\Support\Str::random(60)])->save();
        LeadHistory::record($member->lead_dashboard_id, null, 'updated', $member->name . ($member->is_active ? ' enabled' : ' disabled'));
    }

    public function startReset(int $id): void
    {
        $this->resetId = $this->member($id)->id;
        $this->resetPassword = DashboardInput::password();
        $this->resetErrorBag();
    }

    public function savePassword(): void
    {
        $this->validate(['resetPassword' => ['required', 'string', Password::min(8)]], [], ['resetPassword' => 'password']);
        $member = $this->member((int) $this->resetId);
        $member->forceFill(['password' => $this->resetPassword, 'remember_token' => \Illuminate\Support\Str::random(60)])->save();
        LeadHistory::record($member->lead_dashboard_id, null, 'updated', 'Password reset for ' . $member->name);
        $this->credentials = ['name' => $member->name, 'username' => $member->username, 'password' => $this->resetPassword];
        $this->resetId = null;
        $this->resetPassword = '';
    }

    /** Their leads go back to "unassigned" and their open tasks to nobody, so nothing is lost */
    public function remove(int $id): void
    {
        abort_unless($this->leadUser()->canRemoveTeam(), 403, 'Members of the agency do not disable or remove anyone here.');
        $member = $this->member($id);
        if ($member->role === 'owner' && $this->ownersLeft($member) === 0) {
            $this->toast('Not removed', 'The dashboard needs at least one active owner.', 'error');

            return;
        }
        $leads = $member->leads()->count();
        $member->notifications()->delete();
        $member->delete();
        LeadHistory::record($this->dashboard(), null, 'deleted', $member->name . ' removed from the team' . ($leads ? " ($leads " . str('lead')->plural($leads) . ' now unassigned)' : ''));
        $this->toast('Removed', $member->name . ($leads ? " · $leads " . str('lead')->plural($leads) . ' now unassigned' : ''));
    }

    /** Active owners other than this one */
    private function ownersLeft(LeadDashboardUser $except): int
    {
        return LeadDashboardUser::where('lead_dashboard_id', $except->lead_dashboard_id)->where('role', 'owner')->where('is_active', true)->whereKeyNot($except->id)->count();
    }

    public function with(): array
    {
        $dashboard = $this->dashboard();

        return [
            'me' => $this->leadUser(),
            'members' => LeadDashboardUser::where('lead_dashboard_id', $dashboard->id)
                ->withCount(['leads', 'leads as open_leads_count' => fn ($q) => $q->whereIn('status', ['new', 'contacted', 'qualified'])])
                ->orderByRaw("case role when 'owner' then 0 when 'head_of_sales' then 1 when 'qualifier' then 2 else 3 end")
                ->orderBy('name')->get(),
            'loginUrl' => $dashboard->loginUrl(),
        ];
    }

    public function rendering($view): void
    {
        $view->title('Team');
    }
}; ?>

<div class="space-y-5 max-w-5xl">
    <div class="flex flex-col sm:flex-row sm:items-end justify-between gap-3">
        <div>
            <h1 class="text-3xl font-bold tracking-tight text-gray-900">Team</h1>
            <p class="text-[15px] text-[var(--text-secondary)] mt-1 font-medium">Everyone who works your leads. Sales managers only see the leads assigned to them.</p>
        </div>
        <button wire:click="openAdd" class="lp-btn lp-btn-primary">
            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-width="2.5" d="M12 5v14m7-7H5"/></svg>Add team member
        </button>
    </div>

    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
        @foreach (LeadDashboardUser::ROLES as $key => [$label, $what])
            <div class="glass-card p-4">
                <p class="text-xs font-bold text-gray-900">{{ $label }}</p>
                <p class="text-xs text-[var(--text-secondary)] mt-1">{{ $what }}</p>
            </div>
        @endforeach
    </div>

    @if ($credentials)
        <div class="glass-card p-5 !border-emerald-300 bg-emerald-50/60" x-data>
            <div class="flex flex-col sm:flex-row sm:items-start justify-between gap-3">
                <div class="space-y-1 text-sm">
                    <p class="font-bold text-emerald-800">Send these to {{ $credentials['name'] }}. The password is shown only now.</p>
                    <p>Link: <code class="font-mono break-all">{{ $loginUrl }}</code></p>
                    <p>Username: <code class="font-mono font-bold">{{ $credentials['username'] }}</code></p>
                    <p>Password: <code class="font-mono font-bold">{{ $credentials['password'] }}</code></p>
                </div>
                <div class="flex gap-2 shrink-0">
                    <button x-on:click="navigator.clipboard.writeText(@js('Lead dashboard: ' . $loginUrl . "\nUsername: " . $credentials['username'] . "\nPassword: " . $credentials['password'])); $el.textContent = 'Copied'" class="lp-btn lp-btn-light !py-1.5 !text-xs">Copy all</button>
                    <button wire:click="$set('credentials', null)" class="lp-btn lp-btn-light !py-1.5 !text-xs">Hide</button>
                </div>
            </div>
        </div>
    @endif

    @if ($showAdd)
        <form wire:submit="add" class="glass-card p-5 grid grid-cols-1 sm:grid-cols-2 gap-4">
            <h2 class="sm:col-span-2 text-sm font-bold">Add a team member</h2>
            <div><label class="lp-label">Name *</label><input wire:model="form.name" type="text" class="lp-input">@error('form.name')<p class="text-xs text-rose-600 mt-1">{{ $message }}</p>@enderror</div>
            <div><label class="lp-label">Role *</label>
                <select wire:model="form.role" class="lp-input">@foreach ($me->assignableRoles() as $role)<option value="{{ $role }}">{{ LeadDashboardUser::ROLES[$role][0] }}</option>@endforeach</select>
                @error('form.role')<p class="text-xs text-rose-600 mt-1">{{ $message }}</p>@enderror</div>
            <div><label class="lp-label">Username *</label><input wire:model="form.username" type="text" autocapitalize="none" autocomplete="off" class="lp-input font-mono">@error('form.username')<p class="text-xs text-rose-600 mt-1">{{ $message }}</p>@enderror</div>
            <div><label class="lp-label">Password *</label><input wire:model="form.password" type="text" autocomplete="off" class="lp-input font-mono">@error('form.password')<p class="text-xs text-rose-600 mt-1">{{ $message }}</p>@enderror</div>
            <div class="sm:col-span-2"><label class="lp-label">Email (alerts for leads and tasks given to them)</label><input wire:model="form.email" type="email" class="lp-input">@error('form.email')<p class="text-xs text-rose-600 mt-1">{{ $message }}</p>@enderror</div>
            <div class="sm:col-span-2 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                <p class="text-xs text-[var(--text-muted)]">They sign in at this dashboard's link with this username and password. The details are shown once after you press Add.</p>
                <div class="flex justify-end gap-2 shrink-0">
                    <button type="button" wire:click="$set('showAdd', false)" class="lp-btn lp-btn-light">Cancel</button>
                    <button type="submit" class="lp-btn lp-btn-primary">Add</button>
                </div>
            </div>
            @if ($errors->any())
                <p class="sm:col-span-2 rounded-xl bg-rose-50 border border-rose-200 text-rose-700 text-sm font-semibold px-4 py-2.5" role="alert">Not added yet: {{ $errors->first() }}</p>
            @endif
        </form>
    @endif

    <div class="glass-card overflow-hidden">
        <div class="divide-y divide-[var(--glass-border)]">
            @foreach ($members as $member)
                @php $isMe = (int) $member->id === (int) $me->id; $locked = $isMe || ($member->role === 'owner' && $me->role !== 'owner'); @endphp
                <div wire:key="member-{{ $member->id }}" class="p-4 sm:p-5 {{ $member->is_active ? '' : 'opacity-60' }}">
                    <div class="flex flex-col lg:flex-row lg:items-center gap-3">
                        <div class="flex items-center gap-3 min-w-0 flex-1">
                            <span class="w-10 h-10 rounded-full bg-[var(--accent-light)] text-[var(--accent-color)] text-xs font-black flex items-center justify-center shrink-0">{{ $member->initials() }}</span>
                            <div class="min-w-0">
                                <p class="font-semibold text-gray-900 truncate">{{ $member->name }} @if ($isMe)<span class="text-xs font-medium text-[var(--text-muted)]">(you)</span>@endif
                                    @unless ($member->is_active)<span class="ml-1 text-[10px] font-bold uppercase text-gray-500 bg-gray-100 rounded px-1.5 py-0.5">Disabled</span>@endunless</p>
                                <p class="text-xs text-[var(--text-muted)] truncate"><span class="font-mono">{{ $member->username }}</span> · {{ $member->email ?: 'no email' }}</p>
                                <p class="text-xs text-[var(--text-muted)]">@unless ($member->role === 'owner'){{ $member->open_leads_count }} open / {{ $member->leads_count }} {{ str('lead')->plural($member->leads_count) }} · @endunless{{ $member->last_login_at ? 'signed in ' . $member->last_login_at->diffForHumans() : 'never signed in' }}</p>
                            </div>
                        </div>
                        <div class="lg:w-44">
                            @if ($locked)
                                <span class="inline-flex px-2.5 py-1 rounded-lg text-xs font-bold bg-[var(--accent-light)] text-[var(--accent-color)]">{{ $member->roleLabel() }}</span>
                            @else
                                <select wire:change="setRole({{ $member->id }}, $event.target.value)" class="lp-input !py-1.5 !text-xs" aria-label="Role of {{ $member->name }}">
                                    @foreach ($me->assignableRoles() as $role)<option value="{{ $role }}" @selected($member->role === $role)>{{ LeadDashboardUser::ROLES[$role][0] }}</option>@endforeach
                                </select>
                            @endif
                        </div>
                        <div class="flex items-center gap-3 text-xs font-semibold lg:w-60 lg:justify-end">
                            @unless ($locked)
                                <button wire:click="startReset({{ $member->id }})" class="text-[var(--accent-color)] hover:underline">Reset password</button>
                                @if ($me->canRemoveTeam())<button wire:click="toggleActive({{ $member->id }})" class="{{ $member->is_active ? 'text-amber-600' : 'text-emerald-600' }} hover:underline">{{ $member->is_active ? 'Disable' : 'Enable' }}</button>@endif
                                @if ($me->canRemoveTeam())<button wire:click="remove({{ $member->id }})" wire:confirm="Remove {{ $member->name }} from the team? Their leads become unassigned." class="text-rose-600 hover:underline">Remove</button>@endif
                            @endunless
                        </div>
                    </div>
                    @if ($resetId === $member->id)
                        <form wire:submit="savePassword" class="mt-3 flex flex-col sm:flex-row gap-2">
                            <input wire:model="resetPassword" type="text" class="lp-input font-mono sm:max-w-xs" aria-label="New password">
                            <button type="submit" class="lp-btn lp-btn-primary">Set password</button>
                            <button type="button" wire:click="$set('resetId', null)" class="lp-btn lp-btn-light">Cancel</button>
                        </form>
                        @error('resetPassword')<p class="text-xs text-rose-600 mt-1">{{ $message }}</p>@enderror
                    @endif
                </div>
            @endforeach
        </div>
    </div>
</div>
