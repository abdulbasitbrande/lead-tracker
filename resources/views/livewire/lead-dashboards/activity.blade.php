<?php

use App\Models\LeadDashboard;
use App\Models\LeadDashboardAudit;
use App\Models\User;
use App\Services\LeadDashboard\LeadDashboardAccess;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;
use Livewire\WithPagination;

/**
 * Lead Dashboards → Activity (docs/lead-dashboards.md, "Activity"): everything the team did, newest first: Lead
 * Dashboard Admins and Members, on the Lead Dashboards pages and inside client dashboards opened with "Open"
 * (App\Services\LeadDashboard\LeadAudit). Admins only. The clients' own actions are on each dashboard's Activity tab.
 */
new #[Layout('layouts.admin')] class extends Component {
    use WithPagination;

    #[Url(except: '')] public string $person = '';
    #[Url(except: '')] public string $client = '';
    #[Url(except: '')] public string $action = '';
    #[Url(except: '30')] public string $period = '30';
    #[Url(except: '')] public string $search = '';

    /** Actions shown under each person before "See all" */
    public const PER_PERSON = 5;

    public const PERIODS = ['1' => 'Today', '7' => 'Last 7 days', '30' => 'Last 30 days', '90' => 'Last 90 days', 'all' => 'All time'];

    public function mount(): void
    {
        abort_unless(LeadDashboardAccess::seesAll(auth()->user()), 403);
    }

    public function updating($property): void
    {
        if (in_array($property, ['person', 'client', 'action', 'period', 'search'], true)) {
            $this->resetPage();
        }
    }

    public function clearFilters(): void
    {
        $this->reset('person', 'client', 'action', 'search');
        $this->period = '30';
        $this->resetPage();
    }

    public function with(): array
    {
        abort_unless(LeadDashboardAccess::seesAll(auth()->user()), 403);
        $orgId = (int) auth()->user()->org_id;

        // The filters other than the person
        $base = LeadDashboardAudit::where('org_id', $orgId)
            ->when($this->client !== '', fn ($q) => $q->where('lead_dashboard_id', (int) $this->client))
            ->when($this->action !== '', fn ($q) => $q->where('action', $this->action))
            ->when($this->period !== 'all' && isset(self::PERIODS[$this->period]), fn ($q) => $q->where('created_at', '>=', $this->period === '1' ? today() : now()->subDays((int) $this->period)))
            ->when(trim($this->search) !== '', fn ($q) => $q->where(function ($q) {
                $term = '%' . addcslashes(trim($this->search), '%_\\') . '%';
                $q->where('description', 'like', $term)->orWhere('dashboard_name', 'like', $term)->orWhere('user_name', 'like', $term);
            }));

        // One person: all of their activity, page by page. Everyone: one group per person, most recently active
        // first, with their latest few actions
        $entries = null;
        $groups = collect();
        if ($this->person !== '') {
            $entries = (clone $base)->where('user_id', (int) $this->person)->latest('id')->paginate(50);
        } else {
            $groups = (clone $base)->selectRaw('user_id, max(id) as last_id, count(*) as total')->groupBy('user_id')->orderByDesc('last_id')->get()
                ->map(function ($g) use ($base) {
                    $latest = (clone $base)->when($g->user_id, fn ($q) => $q->where('user_id', $g->user_id), fn ($q) => $q->whereNull('user_id'))
                        ->latest('id')->take(self::PER_PERSON)->get();

                    return (object) ['user_id' => $g->user_id, 'total' => (int) $g->total, 'latest' => $latest, 'head' => $latest->first()];
                });
        }

        return [
            'entries' => $entries,
            'groups' => $groups,
            'personName' => $this->person !== '' ? (User::find((int) $this->person)?->name ?? 'Former team member') : null,
            'people' => User::whereIn('id', LeadDashboardAudit::where('org_id', $orgId)->whereNotNull('user_id')->distinct()->pluck('user_id'))->orderBy('name')->get(['id', 'name']),
            'clients' => LeadDashboard::forOrg($orgId)->orderBy('name')->get(['id', 'name']),
            'filtered' => $this->person . $this->client . $this->action . trim($this->search) !== '' || $this->period !== '30',
        ];
    }

    public function rendering($view): void
    {
        $view->title('Lead Dashboards activity');
    }
}; ?>

<div class="p-4 sm:p-8 w-full">
    <a href="{{ route('lead-dashboards.index') }}" wire:navigate class="inline-flex items-center gap-1 text-sm font-semibold text-[var(--text-secondary)] hover:text-[var(--accent-color)] mb-4">
        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-width="2.5" d="M15 19l-7-7 7-7"/></svg>Lead dashboards
    </a>
    <div class="mb-6">
        <h1 class="text-3xl font-bold tracking-tight text-gray-900">Activity</h1>
        <p class="text-[15px] text-[var(--text-secondary)] mt-1 font-medium">Everything your team did, newest first: admins and members, here and inside the client dashboards they opened. The clients' own changes are on each dashboard's Activity tab.</p>
    </div>

    @php $input = 'w-full px-3 py-2 bg-white text-gray-900 border border-[var(--glass-border)] focus:border-blue-500 rounded-xl text-sm focus:ring-0'; @endphp
    <div class="glass-card p-4 mb-4">
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-2">
            <input wire:model.live.debounce.400ms="search" type="text" placeholder="Search what, who or client…" class="{{ $input }} lg:col-span-1" aria-label="Search">
            <select wire:model.live="person" class="{{ $input }}" aria-label="Person"><option value="">Everyone</option>@foreach ($people as $p)<option value="{{ $p->id }}">{{ $p->name }}</option>@endforeach</select>
            <select wire:model.live="client" class="{{ $input }}" aria-label="Client"><option value="">All clients</option>@foreach ($clients as $c)<option value="{{ $c->id }}">{{ $c->name }}</option>@endforeach</select>
            <select wire:model.live="action" class="{{ $input }}" aria-label="What"><option value="">Everything</option>@foreach (LeadDashboardAudit::ACTIONS as $k => $l)<option value="{{ $k }}">{{ $l }}</option>@endforeach</select>
            <select wire:model.live="period" class="{{ $input }}" aria-label="When">@foreach ($this::PERIODS as $k => $l)<option value="{{ $k }}">{{ $l }}</option>@endforeach</select>
        </div>
        @if ($filtered)
            <button wire:click="clearFilters" class="mt-2 text-xs font-semibold text-[var(--accent-color)] hover:underline">Clear filters</button>
        @endif
    </div>

    @if ($entries)
        {{-- One person --}}
        <div class="flex items-center justify-between gap-3 mb-3">
            <h2 class="text-lg font-bold text-gray-900">{{ $personName }}</h2>
            <button wire:click="$set('person', '')" class="text-sm font-semibold text-[var(--accent-color)] hover:underline">← Everyone</button>
        </div>
        <div class="glass-card overflow-hidden">
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead><tr class="border-b border-[var(--glass-border)] text-left">@foreach (['When', 'Client', 'What'] as $h)<th class="px-5 py-3 text-xs font-bold uppercase tracking-wider text-[var(--text-muted)]">{{ $h }}</th>@endforeach</tr></thead>
                    <tbody class="divide-y divide-[var(--glass-border)]">
                        @forelse ($entries as $entry)
                            @include('livewire.lead-dashboards.partials.activity-row', ['entry' => $entry])
                        @empty
                            <tr><td colspan="3" class="px-5 py-10 text-center text-[var(--text-muted)]">Nothing matches these filters.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if ($entries->hasPages())
                <div class="px-5 py-3 border-t border-[var(--glass-border)]">{{ $entries->links() }}</div>
            @endif
        </div>
    @else
        {{-- Everyone, one group per person --}}
        <div class="space-y-4">
            @forelse ($groups as $group)
                @php $head = $group->head; $name = $head->user_name ?: 'Former team member'; @endphp
                <div class="glass-card overflow-hidden" wire:key="person-{{ $group->user_id ?? 'none' }}">
                    <div class="flex flex-wrap items-center justify-between gap-3 px-5 py-4 border-b border-[var(--glass-border)]">
                        <div class="flex items-center gap-3 min-w-0">
                            <span class="w-9 h-9 rounded-full bg-violet-50 text-violet-700 text-xs font-black flex items-center justify-center shrink-0">{{ collect(explode(' ', $name))->filter()->take(2)->map(fn ($w) => mb_strtoupper(mb_substr($w, 0, 1)))->implode('') }}</span>
                            <div class="min-w-0">
                                <p class="font-bold text-gray-900">{{ $name }}
                                    <span class="ml-1 px-1.5 py-0.5 rounded text-[10px] font-bold border {{ $head->user_role === 'admin' ? 'bg-violet-50 text-violet-700 border-violet-200' : 'bg-gray-50 text-gray-700 border-gray-200' }}">{{ $head->user_role === 'admin' ? 'Admin' : 'Member' }}</span>
                                </p>
                                <p class="text-xs text-[var(--text-muted)]">{{ $group->total }} {{ str('action')->plural($group->total) }} · last {{ $head->created_at->diffForHumans() }}</p>
                            </div>
                        </div>
                        @if ($group->user_id && $group->total > $this::PER_PERSON)
                            <button wire:click="$set('person', '{{ $group->user_id }}')" class="text-sm font-semibold text-[var(--accent-color)] hover:underline">See all {{ $group->total }} →</button>
                        @elseif ($group->user_id)
                            <button wire:click="$set('person', '{{ $group->user_id }}')" class="text-xs font-semibold text-[var(--text-muted)] hover:text-[var(--accent-color)] hover:underline">Only {{ $name }}</button>
                        @endif
                    </div>
                    <div class="overflow-x-auto">
                        <table class="w-full text-sm">
                            <tbody class="divide-y divide-[var(--glass-border)]">
                                @foreach ($group->latest as $entry)
                                    @include('livewire.lead-dashboards.partials.activity-row', ['entry' => $entry])
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            @empty
                <div class="glass-card px-5 py-10 text-center text-[var(--text-muted)]">{{ $filtered ? 'Nothing matches these filters.' : 'No activity yet.' }}</div>
            @endforelse
        </div>
    @endif
</div>
