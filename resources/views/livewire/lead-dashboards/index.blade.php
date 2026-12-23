<?php

use App\Models\LeadDashboard;
use App\Models\LeadDashboardLead;
use App\Models\LeadDashboardUser;
use App\Services\LeadDashboard\DashboardInput;
use App\Services\LeadDashboard\LeadHistory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;
use Livewire\WithPagination;

/**
 * The team's home: Client Lead Dashboards (docs/lead-dashboards.md). Create a lead-tracking dashboard for a
 * client from scratch (name, username, password, landing pages).
 */
new #[Layout('layouts.admin')] class extends Component {
    use WithPagination;

    #[Url(except: '')]
    public string $search = '';

    #[Url(except: '')]
    public string $state = '';

    public bool $showCreate = false;

    public string $name = '';
    public string $username = '';
    public string $password = '';
    public string $contactName = '';
    public string $contactEmail = '';
    public string $landingPages = '';
    public string $notifyEmails = '';
    public string $currency = 'AED';
    /** The member (RM) responsible for this client: they see it in their list. Optional */
    public string $memberId = '';

    /** Shown once after creating: the URL and the password to send the client */
    public ?array $created = null;

    public function mount(): void
    {
        abort_unless(\App\Services\LeadDashboard\LeadDashboardAccess::canManage(auth()->user()), 403);
    }

    public function updatingSearch(): void
    {
        $this->resetPage();
    }

    public function openCreate(): void
    {
        abort_unless(\App\Services\LeadDashboard\LeadDashboardAccess::seesAll(auth()->user()), 403);
        $this->resetErrorBag();
        $this->reset('name', 'username', 'contactName', 'contactEmail', 'landingPages', 'notifyEmails', 'memberId', 'created');
        $this->currency = 'AED';
        $this->password = DashboardInput::password();
        $this->showCreate = true;
    }

    public function newPassword(): void
    {
        $this->password = DashboardInput::password();
    }

    /** Suggest a username from the name until the admin types their own */
    public function updatingName(string $value): void
    {
        if ($this->username === '' || $this->username === Str::limit(Str::slug($this->name, '.'), 40, '')) {
            $this->username = Str::limit(Str::slug($value, '.'), 40, '');
        }
    }

    public function create(): void
    {
        // Members (RMs) work the clients they are given; admins create new ones
        abort_unless(\App\Services\LeadDashboard\LeadDashboardAccess::seesAll(auth()->user()), 403);
        $orgId = auth()->user()->org_id;
        $this->username = mb_strtolower(trim($this->username));

        $this->validate([
            'name' => 'required|string|max:190',
            // A new dashboard has no logins yet; usernames only need to be unique within one dashboard
            'username' => ['required', 'string', 'min:3', 'max:60', 'regex:/^[a-z0-9._@\-]+$/'],
            'password' => ['required', 'string', Password::min(8)],
            'contactName' => 'nullable|string|max:190',
            'contactEmail' => 'nullable|email|max:190',
            'landingPages' => 'nullable|string|max:10000',
            'notifyEmails' => 'nullable|string|max:2000',
            'currency' => 'required|string|size:3',
            'memberId' => ['nullable', function ($attr, $value, $fail) use ($orgId) {
                if ($value !== '' && ! $this->members($orgId)->contains('id', (int) $value)) {
                    $fail('Choose a member from the list.');
                }
            }],
        ], [
            'username.regex' => 'Use letters, numbers, dots, dashes or @ only (no spaces).',
        ]);

        $urls = DashboardInput::urls($this->landingPages);
        if (trim($this->landingPages) !== '' && ! $urls) {
            $this->addError('landingPages', 'Enter landing page links like https://offer.example.com, one per line.');

            return;
        }

        [$dashboard, $user] = DB::transaction(function () use ($orgId, $urls) {
            $dashboard = LeadDashboard::create([
                'org_id' => $orgId,
                'name' => trim($this->name),
                'landing_pages' => $urls,
                'notify_emails' => DashboardInput::emails($this->notifyEmails),
                'currency' => strtoupper($this->currency),
                'created_by' => auth()->id(),
            ]);
            if ($this->memberId !== '') {
                $dashboard->members()->sync([(int) $this->memberId]);
            }
            $user = LeadDashboardUser::create([
                'lead_dashboard_id' => $dashboard->id,
                'name' => trim($this->contactName) ?: trim($this->name),
                'username' => $this->username,
                'role' => 'owner', // adds the rest of their team from their dashboard's Team page
                'email' => $this->contactEmail ?: null,
                'password' => $this->password,
            ]);

            return [$dashboard, $user];
        });

        LeadHistory::record($dashboard, null, 'created', 'Dashboard created with login ' . $user->username);

        $this->created = [
            'id' => $dashboard->id,
            'name' => $dashboard->name,
            'url' => $dashboard->loginUrl(),
            'username' => $user->username,
            'password' => $this->password,
        ];
        $this->password = '';
    }

    public function closeCreate(): void
    {
        $this->showCreate = false;
        $this->created = null;
        $this->password = '';
    }

    /** Deletes a dashboard for good: its logins, leads, history and tasks (admins of the same organisation) */
    public function deleteDashboard(int $id): void
    {
        abort_unless(\App\Services\LeadDashboard\LeadDashboardAccess::seesAll(auth()->user()), 403);
        $dashboard = LeadDashboard::visibleTo(auth()->user())->withCount('leads')->findOrFail($id);
        \App\Services\LeadDashboard\LeadAudit::record('deleted', 'Deleted the dashboard with its ' . $dashboard->leads_count . ' ' . str('lead')->plural($dashboard->leads_count), $dashboard);
        $dashboard->deleteWithEverything();
        \Illuminate\Support\Facades\Log::info('Lead dashboard deleted', ['id' => $id, 'name' => $dashboard->name, 'leads' => $dashboard->leads_count, 'by' => auth()->id()]);
        $this->dispatch('toast', message: $dashboard->name . ' deleted');
    }

    public function toggleActive(int $id): void
    {
        // Admins only: members (RMs) do not disable or delete anything
        abort_unless(\App\Services\LeadDashboard\LeadDashboardAccess::seesAll(auth()->user()), 403);
        $dashboard = LeadDashboard::visibleTo(auth()->user())->find($id) ?? abort(404);
        $dashboard->update(['is_active' => ! $dashboard->is_active]);
        \App\Services\LeadDashboard\LeadHistory::record($dashboard, null, 'updated', $dashboard->is_active ? 'Dashboard enabled' : 'Dashboard disabled');
    }

    /** Members (RMs) of this organization, to be made responsible for a client */
    private function members(int $orgId)
    {
        return \App\Models\User::where('org_id', $orgId)->role(\App\Services\LeadDashboard\LeadDashboardAccess::MEMBER_ROLE)->orderBy('name')->get(['id', 'name', 'email']);
    }

    public function with(): array
    {
        $orgId = auth()->user()->org_id;
        $monthStart = now()->startOfMonth()->toDateString();

        $dashboards = LeadDashboard::visibleTo(auth()->user())
            ->with(['members:id,name'])
            ->withCount([
                'leads',
                'leads as month_leads_count' => fn ($q) => $q->where('lead_date', '>=', $monthStart),
                'leads as won_leads_count' => fn ($q) => $q->where('converted', 'yes'),
                'leads as unseen_leads_count' => fn ($q) => $q->whereNull('first_viewed_at')->where('origin', 'form'),
                'users',
            ])
            ->when($this->search !== '', fn ($q) => $q->where(function ($q) {
                $term = '%' . $this->search . '%';
                // By dashboard name, or by one of its logins (username or the person's name)
                $q->where('name', 'like', $term)
                    ->orWhereHas('users', fn ($u) => $u->where(fn ($w) => $w->where('username', 'like', $term)->orWhere('name', 'like', $term)));
            }))
            ->when($this->state === 'active', fn ($q) => $q->where('is_active', true))
            ->when($this->state === 'disabled', fn ($q) => $q->where('is_active', false))
            ->orderByDesc('is_active')
            ->orderByRaw('last_lead_at is null')
            ->orderByDesc('last_lead_at')
            ->orderBy('name')
            ->paginate(20);

        $ids = LeadDashboard::visibleTo(auth()->user())->pluck('id');

        return [
            'dashboards' => $dashboards,
            'seesAll' => \App\Services\LeadDashboard\LeadDashboardAccess::seesAll(auth()->user()),
            'memberChoices' => $this->showCreate ? $this->members($orgId) : collect(),
            'totals' => [
                'dashboards' => $ids->count(),
                'active' => LeadDashboard::visibleTo(auth()->user())->where('is_active', true)->count(),
                'leads_month' => LeadDashboardLead::whereIn('lead_dashboard_id', $ids)->where('lead_date', '>=', $monthStart)->count(),
                'leads_today' => LeadDashboardLead::whereIn('lead_dashboard_id', $ids)->whereDate('created_at', today())->count(),
            ],
        ];
    }
}; ?>

<div class="p-4 sm:p-8 w-full">
    <div class="flex flex-col md:flex-row justify-between items-start md:items-center mb-8 gap-4">
        <div>
            <h1 class="text-3xl font-bold tracking-tight text-gray-900">Client Lead Dashboards</h1>
            <p class="text-[15px] text-[var(--text-secondary)] mt-1 font-medium">Lead-tracking dashboards for clients, fed by their landing pages. Each has its own URL and login.</p>
        </div>
        @if ($seesAll)
            <div class="flex items-center gap-2">
                <button wire:click="openCreate" class="px-5 py-2.5 rounded-xl bg-[var(--accent-color)] text-white text-sm font-bold hover:opacity-90 transition flex items-center gap-2">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-width="2.5" d="M12 5v14m7-7H5"/></svg>New lead dashboard
                </button>
            </div>
        @endif
    </div>

    @if (session('error'))
        <div class="mb-6 rounded-xl border border-rose-200 bg-rose-50 text-rose-700 text-sm font-semibold px-4 py-3" role="alert">{{ session('error') }}</div>
    @endif
    @if (session('success'))
        <div class="mb-6 rounded-xl border border-emerald-200 bg-emerald-50 text-emerald-800 text-sm font-semibold px-4 py-3" role="status">{{ session('success') }}</div>
    @endif

    <div class="grid grid-cols-2 lg:grid-cols-4 gap-4 mb-6">
        @foreach ([['Dashboards', $totals['dashboards']], ['Active', $totals['active']], ['Leads this month', $totals['leads_month']], ['Leads today', $totals['leads_today']]] as [$label, $value])
            <div class="glass-card p-5">
                <p class="text-[11px] font-bold uppercase tracking-widest text-[var(--text-muted)]">{{ $label }}</p>
                <p class="text-2xl font-bold mt-1 text-gray-900">{{ number_format($value) }}</p>
            </div>
        @endforeach
    </div>

    <div class="glass-card !flex-row p-4 mb-6 flex flex-wrap items-center gap-4">
        <div class="flex-1 min-w-[220px]">
            <input wire:model.live.debounce.300ms="search" type="search" placeholder="Search dashboard, contact or username…"
                class="w-full px-4 py-2 bg-white text-gray-900 border-[var(--glass-border)] border focus:border-blue-500 rounded-xl text-sm focus:ring-0">
        </div>
        <select wire:model.live="state" class="w-[160px] bg-white text-gray-900 border-[var(--glass-border)] border rounded-xl text-sm font-medium px-4 py-2 focus:ring-0 focus:border-blue-500">
            <option value="">All</option>
            <option value="active">Active</option>
            <option value="disabled">Disabled</option>
        </select>
    </div>

    <div class="glass-card relative z-0">
        <div class="overflow-x-auto">
            {{-- app-cards: on phones each row is a card, its cells labelled by data-label (resources/css/app.css) --}}
            <table class="app-cards w-full text-left border-collapse">
                <thead>
                    <tr class="border-b border-[var(--glass-border)] bg-black/[0.01]">
                        @foreach (['Dashboard', 'Leads', 'This month', 'Converted', 'Last lead', 'Status', ''] as $heading)
                            <th class="px-5 py-3 text-xs font-semibold text-[var(--text-muted)] uppercase tracking-wider whitespace-nowrap">{{ $heading }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody class="divide-y divide-[var(--glass-border)]">
                    @forelse ($dashboards as $dashboard)
                        <tr wire:key="ld-{{ $dashboard->id }}" class="hover:bg-black/5 transition-colors {{ $dashboard->is_active ? '' : 'opacity-60' }}">
                            <td class="px-5 py-4">
                                {{-- The name goes straight into the client's dashboard (no client password); Manage is beside Open --}}
                                <form method="POST" action="{{ route('lead-dashboards.open', $dashboard) }}" class="inline">
                                    @csrf
                                    <button type="submit" class="font-semibold text-gray-900 hover:text-[var(--accent-color)] hover:underline text-left" title="Open {{ $dashboard->name }}'s lead dashboard">{{ $dashboard->name }}</button>
                                </form>
                                <p class="text-xs text-[var(--text-muted)] mt-0.5">
                                    @if ($dashboard->members->isNotEmpty())RM: {{ $dashboard->members->pluck('name')->implode(', ') }} · @endif
                                    {{ $dashboard->users_count }} {{ str('login')->plural($dashboard->users_count) }}
                                    · {{ count($dashboard->landing_pages ?? []) }} {{ str('landing page')->plural(count($dashboard->landing_pages ?? [])) }}
                                </p>
                            </td>
                            <td data-label="Leads" class="px-5 py-4 font-bold text-gray-900 whitespace-nowrap">
                                {{ number_format($dashboard->leads_count) }}
                                @if ($dashboard->unseen_leads_count > 0)
                                    <span class="ml-1 text-[10px] font-bold text-white bg-rose-500 rounded px-1.5 py-0.5" title="Not opened by the client yet">{{ $dashboard->unseen_leads_count }} unseen</span>
                                @endif
                            </td>
                            <td data-label="This month" class="px-5 py-4 text-gray-700">{{ number_format($dashboard->month_leads_count) }}</td>
                            <td data-label="Converted" class="px-5 py-4 text-emerald-600 font-semibold">{{ number_format($dashboard->won_leads_count) }}</td>
                            <td data-label="Last lead" data-span="2" class="px-5 py-4 text-sm text-[var(--text-secondary)] whitespace-nowrap">{{ $dashboard->last_lead_at?->diffForHumans() ?? 'None yet' }}</td>
                            <td data-label="Status" class="px-5 py-4">
                                <span class="px-2.5 py-1 rounded-lg text-[11px] font-bold border {{ $dashboard->is_active ? 'bg-emerald-50 text-emerald-700 border-emerald-200' : 'bg-gray-100 text-gray-500 border-gray-200' }}">{{ $dashboard->is_active ? 'Active' : 'Disabled' }}</span>
                            </td>
                            <td class="px-5 py-4 text-right whitespace-nowrap">
                                {{-- Straight into the client dashboard, no client password (a form post, so it cannot be triggered from another site) --}}
                                <form method="POST" action="{{ route('lead-dashboards.open', $dashboard) }}" target="_blank" class="inline">
                                    @csrf
                                    <button type="submit" class="text-xs font-semibold text-[var(--accent-color)] hover:underline mr-3">Open</button>
                                </form>
                                <a href="{{ route('lead-dashboards.show', $dashboard) }}" wire:navigate class="text-xs font-semibold text-gray-700 hover:underline mr-3">Manage</a>
                                @if ($seesAll)
                                <button wire:click="toggleActive({{ $dashboard->id }})" wire:confirm="{{ $dashboard->is_active ? 'Disable this dashboard? The client cannot sign in and landing page leads are refused until you enable it again.' : 'Enable this dashboard again?' }}" class="text-xs font-semibold {{ $dashboard->is_active ? 'text-rose-600' : 'text-emerald-600' }} hover:underline">{{ $dashboard->is_active ? 'Disable' : 'Enable' }}</button>
                                @endif
                                @if ($seesAll)
                                <button wire:click="deleteDashboard({{ $dashboard->id }})"
                                    wire:confirm.prompt="Delete {{ $dashboard->name }} for good? Its {{ $dashboard->leads_count }} {{ str('lead')->plural($dashboard->leads_count) }}, client logins, history and tasks are removed and cannot be recovered. Export the leads first if you need them.\n\nType DELETE to confirm|DELETE"
                                    class="ml-3 text-xs font-semibold text-gray-500 hover:text-rose-600 hover:underline">Delete</button>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="px-5 py-14 text-center">
                            <p class="font-semibold text-gray-900">No lead dashboards yet</p>
                            <p class="text-sm text-[var(--text-muted)] mt-1">Create one for a client who tracks leads in Excel.</p>
                        </td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
    <div class="mt-4">{{ $dashboards->links() }}</div>

    @if ($showCreate)
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4" wire:keydown.escape.window="closeCreate">
            <div class="bg-white w-full max-w-2xl rounded-3xl p-6 sm:p-8 max-h-[92vh] overflow-y-auto">
                @if ($created)
                    <div class="text-center mb-6">
                        <div class="inline-flex w-14 h-14 rounded-2xl bg-emerald-50 text-emerald-600 items-center justify-center mb-4">
                            <svg class="w-7 h-7" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7"/></svg>
                        </div>
                        <h2 class="text-xl font-bold text-gray-900">{{ $created['name'] }} is ready</h2>
                        <p class="text-sm text-[var(--text-secondary)] mt-1">Send the client these details. The password is shown only now; you can reset it later.</p>
                    </div>
                    @php
                        // Copy all / Download: the same text; the file is made in the browser, so the password never goes back to the server
                        $details = $created['name'] . " lead dashboard\nDashboard URL: " . $created['url'] . "\nUsername: " . $created['username'] . "\nPassword: " . $created['password'] . "\n";
                        $detailsFile = \Illuminate\Support\Str::slug($created['name']) . '-dashboard-login.txt';
                    @endphp
                    <div x-data="{
                            details: @js($details),
                            copyAll(el) { navigator.clipboard.writeText(this.details); el.textContent = 'Copied'; setTimeout(() => el.textContent = 'Copy all', 1500) },
                            download() {
                                const link = document.createElement('a');
                                link.href = URL.createObjectURL(new Blob([this.details], { type: 'text/plain' }));
                                link.download = @js($detailsFile);
                                link.click();
                                setTimeout(() => URL.revokeObjectURL(link.href), 1000);
                            }
                        }">
                    <div class="flex justify-end gap-2 mb-2">
                        <button type="button" x-on:click="copyAll($el)" class="px-3 py-1.5 rounded-lg border border-[var(--glass-border)] bg-white text-xs font-semibold text-gray-700 hover:border-[var(--accent-color)]">Copy all</button>
                        <button type="button" x-on:click="download()" class="px-3 py-1.5 rounded-lg border border-[var(--glass-border)] bg-white text-xs font-semibold text-gray-700 hover:border-[var(--accent-color)]">Download</button>
                    </div>
                    <div class="rounded-2xl border border-[var(--glass-border)] divide-y divide-[var(--glass-border)] text-sm">
                        @foreach (['Dashboard URL' => $created['url'], 'Username' => $created['username'], 'Password' => $created['password']] as $label => $value)
                            <div class="flex items-center justify-between gap-3 px-4 py-3">
                                <span class="text-[var(--text-muted)] shrink-0">{{ $label }}</span>
                                <span class="flex items-center gap-2 min-w-0">
                                    <code class="font-mono font-semibold text-gray-900 truncate">{{ $value }}</code>
                                    <button type="button" x-on:click="navigator.clipboard.writeText(@js($value)); $el.textContent = 'Copied'" class="text-xs font-semibold text-[var(--accent-color)] shrink-0">Copy</button>
                                </span>
                            </div>
                        @endforeach
                    </div>
                    </div>
                    <div class="flex flex-col sm:flex-row justify-end gap-2 mt-6">
                        <button wire:click="closeCreate" class="px-5 py-2.5 rounded-xl border border-[var(--glass-border)] text-sm font-semibold">Close</button>
                        <a href="{{ route('lead-dashboards.show', $created['id']) }}" wire:navigate class="px-5 py-2.5 rounded-xl bg-[var(--accent-color)] text-white text-sm font-bold text-center">Connect landing pages →</a>
                    </div>
                @else
                    <form wire:submit="create">
                        <div class="flex items-center justify-between mb-6">
                            <h2 class="text-xl font-bold text-gray-900">New lead dashboard</h2>
                            <button type="button" wire:click="closeCreate" class="text-gray-400 hover:text-gray-700 text-2xl leading-none">&times;</button>
                        </div>
                        @php $input = 'w-full px-4 py-2.5 bg-white text-gray-900 border border-[var(--glass-border)] focus:border-blue-500 rounded-xl text-sm focus:ring-0'; $label = 'block text-xs font-bold uppercase tracking-wider text-[var(--text-muted)] mb-1.5'; @endphp
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                            <div class="sm:col-span-2">
                                <label class="{{ $label }}">Dashboard / client name *</label>
                                <input wire:model.live.debounce.400ms="name" type="text" placeholder="e.g. Al Noor Dental Clinic" class="{{ $input }}">
                                @error('name')<p class="text-xs text-rose-600 mt-1">{{ $message }}</p>@enderror
                            </div>
                            <div class="sm:col-span-2">
                                <label class="{{ $label }}">Responsible member (RM)</label>
                                <select wire:model="memberId" class="{{ $input }}">
                                    <option value="">No member: only admins see it</option>
                                    @foreach ($memberChoices as $m)<option value="{{ $m->id }}">{{ $m->name }} ({{ $m->email }})</option>@endforeach
                                </select>
                                <p class="text-xs text-[var(--text-muted)] mt-1">They see this client in their list when they sign in. @if ($memberChoices->isEmpty())Add members on the <a href="{{ route('lead-dashboards.users') }}" wire:navigate class="text-[var(--accent-color)] hover:underline">Users</a> page.@else Change it later in Manage → Settings.@endif</p>
                                @error('memberId')<p class="text-xs text-rose-600 mt-1">{{ $message }}</p>@enderror
                            </div>
                            <div>
                                <label class="{{ $label }}">Username *</label>
                                <input wire:model="username" type="text" autocomplete="off" autocapitalize="none" class="{{ $input }} font-mono">
                                @error('username')<p class="text-xs text-rose-600 mt-1">{{ $message }}</p>@enderror
                            </div>
                            <div>
                                <label class="{{ $label }}">Password *</label>
                                <div class="flex gap-2">
                                    <input wire:model="password" type="text" autocomplete="new-password" class="{{ $input }} font-mono">
                                    <button type="button" wire:click="newPassword" class="px-3 rounded-xl border border-[var(--glass-border)] text-xs font-semibold whitespace-nowrap hover:border-blue-400">New</button>
                                </div>
                                @error('password')<p class="text-xs text-rose-600 mt-1">{{ $message }}</p>@enderror
                            </div>
                            <div>
                                <label class="{{ $label }}">Client contact name</label>
                                <input wire:model="contactName" type="text" placeholder="Shown in the dashboard" class="{{ $input }}">
                            </div>
                            <div>
                                <label class="{{ $label }}">Contact email <span class="normal-case font-medium">(new-lead emails)</span></label>
                                <input wire:model="contactEmail" type="email" class="{{ $input }}">
                                @error('contactEmail')<p class="text-xs text-rose-600 mt-1">{{ $message }}</p>@enderror
                            </div>
                            <div class="sm:col-span-2">
                                <label class="{{ $label }}">Landing page links</label>
                                <textarea wire:model="landingPages" rows="3" placeholder="https://offer.client.com&#10;https://client.com/landing/summer" class="{{ $input }} font-mono"></textarea>
                                <p class="text-xs text-[var(--text-muted)] mt-1">One per line. Used for the dashboard's breakdowns, the thank-you redirect and (optionally) to only accept leads from these sites.</p>
                                @error('landingPages')<p class="text-xs text-rose-600 mt-1">{{ $message }}</p>@enderror
                            </div>
                            <div>
                                <label class="{{ $label }}">Also email new leads to</label>
                                <input wire:model="notifyEmails" type="text" placeholder="sales@client.com, owner@client.com" class="{{ $input }}">
                            </div>
                            <div>
                                <label class="{{ $label }}">Currency</label>
                                <select wire:model="currency" class="{{ $input }}">
                                    @foreach (['AED', 'SAR', 'QAR', 'KWD', 'BHD', 'OMR', 'USD', 'EUR', 'GBP', 'INR', 'PKR'] as $c)<option value="{{ $c }}">{{ $c }}</option>@endforeach
                                </select>
                            </div>
                        </div>
                        <div class="flex justify-end gap-2 mt-8">
                            <button type="button" wire:click="closeCreate" class="px-5 py-2.5 rounded-xl border border-[var(--glass-border)] text-sm font-semibold">Cancel</button>
                            <button type="submit" wire:loading.attr="disabled" class="px-5 py-2.5 rounded-xl bg-[var(--accent-color)] text-white text-sm font-bold">Create dashboard</button>
                        </div>
                    </form>
                @endif
            </div>
        </div>
    @endif
</div>
