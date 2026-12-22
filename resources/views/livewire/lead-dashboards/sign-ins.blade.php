<?php

use App\Models\UserLoginLog;
use App\Services\LeadDashboard\LeadDashboardAccess;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;
use Livewire\WithPagination;

/**
 * Lead Dashboards → Sign-ins: every sign-in to the team's pages and every failed attempt, newest first, with the
 * IP address and browser (App\Services\SignInLog). Admins only. The CRM had this under its settings ("Login logs").
 */
new #[Layout('layouts.admin')] class extends Component {
    use WithPagination;

    #[Url(except: '')] public string $search = '';
    #[Url(except: '')] public string $status = '';

    public function mount(): void
    {
        abort_unless(LeadDashboardAccess::seesAll(auth()->user()), 403);
    }

    public function updating($property): void
    {
        if (in_array($property, ['search', 'status'], true)) {
            $this->resetPage();
        }
    }

    public function clearFilters(): void
    {
        $this->reset('search', 'status');
        $this->resetPage();
    }

    public function with(): array
    {
        abort_unless(LeadDashboardAccess::seesAll(auth()->user()), 403);
        $orgId = (int) auth()->user()->org_id;

        $base = UserLoginLog::where('organization_id', $orgId);

        $logs = (clone $base)->with('user:id,name')
            ->when(trim($this->search) !== '', fn ($q) => $q->where(function ($q) {
                $term = '%' . addcslashes(trim($this->search), '%_\\') . '%';
                $q->where('email', 'like', $term)->orWhere('ip_address', 'like', $term)
                    ->orWhereHas('user', fn ($u) => $u->where('name', 'like', $term));
            }))
            ->when(in_array($this->status, [UserLoginLog::SUCCESS, UserLoginLog::FAILED], true), fn ($q) => $q->where('status', $this->status))
            ->latest('login_at')->latest('id')
            ->paginate(25);

        return [
            'logs' => $logs,
            'failedToday' => (clone $base)->where('status', UserLoginLog::FAILED)->where('login_at', '>=', today())->count(),
            'filtered' => trim($this->search) . $this->status !== '',
        ];
    }

    public function rendering($view): void
    {
        $view->title('Sign-ins');
    }
}; ?>

<div class="p-4 sm:p-8 w-full">
    <a href="{{ route('lead-dashboards.index') }}" wire:navigate class="inline-flex items-center gap-1 text-sm font-semibold text-[var(--text-secondary)] hover:text-[var(--accent-color)] mb-4">
        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-width="2.5" d="M15 19l-7-7 7-7"/></svg>Lead dashboards
    </a>
    <div class="mb-6">
        <h1 class="text-3xl font-bold tracking-tight text-gray-900">Sign-ins</h1>
        <p class="text-[15px] text-[var(--text-secondary)] mt-1 font-medium">
            Every sign-in to these pages and every failed attempt, newest first. Clients' sign-ins to their own dashboards are on each dashboard's Logins tab.
            @if ($failedToday > 0)<span class="font-semibold text-rose-700">{{ $failedToday }} failed {{ str('attempt')->plural($failedToday) }} today.</span>@endif
        </p>
    </div>

    @php $input = 'w-full px-3 py-2 bg-white text-gray-900 border border-[var(--glass-border)] focus:border-blue-500 rounded-xl text-sm focus:ring-0'; @endphp
    <div class="glass-card p-4 mb-4">
        <div class="grid grid-cols-1 sm:grid-cols-3 gap-2">
            <input wire:model.live.debounce.400ms="search" type="text" placeholder="Search name, email or IP address…" class="{{ $input }} sm:col-span-2" aria-label="Search">
            <select wire:model.live="status" class="{{ $input }}" aria-label="Result">
                <option value="">All sign-ins</option>
                <option value="success">Signed in</option>
                <option value="failed">Failed attempts</option>
            </select>
        </div>
        @if ($filtered)
            <button wire:click="clearFilters" class="mt-2 text-xs font-semibold text-[var(--accent-color)] hover:underline">Clear filters</button>
        @endif
    </div>

    <div class="glass-card overflow-hidden">
        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead>
                    <tr class="border-b border-[var(--glass-border)] text-left">
                        @foreach (['Who', 'IP address', 'Result', 'Browser', 'When'] as $h)
                            <th class="px-5 py-3 text-xs font-bold uppercase tracking-wider text-[var(--text-muted)]">{{ $h }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody class="divide-y divide-[var(--glass-border)]">
                    @forelse ($logs as $log)
                        @php $device = $log->device(); @endphp
                        <tr wire:key="sign-in-{{ $log->id }}" class="align-top">
                            <td class="px-5 py-3" style="min-width: 240px">
                                @if ($log->user)
                                    <span class="block font-semibold text-gray-900">{{ $log->user->name }}</span>
                                @else
                                    <span class="block font-semibold text-gray-900 italic">{{ $log->user_id ? 'Former team member' : 'Nobody with this email' }}</span>
                                @endif
                                <span class="block text-xs text-[var(--text-muted)] break-all">{{ $log->email }}</span>
                            </td>
                            <td class="px-5 py-3 whitespace-nowrap font-mono text-xs text-[var(--text-secondary)]">{{ $log->ip_address ?: '—' }}</td>
                            <td class="px-5 py-3 whitespace-nowrap">
                                @if ($log->status === UserLoginLog::SUCCESS)
                                    <span class="px-2 py-0.5 rounded text-[11px] font-bold border bg-emerald-50 text-emerald-700 border-emerald-200">Signed in</span>
                                @else
                                    <span class="px-2 py-0.5 rounded text-[11px] font-bold border bg-rose-50 text-rose-700 border-rose-200">Failed</span>
                                @endif
                            </td>
                            <td class="px-5 py-3 whitespace-nowrap text-[var(--text-secondary)]" title="{{ $log->user_agent }}">
                                {{ $device['browser'] }}
                                <span class="block text-[11px] text-[var(--text-muted)]">{{ $device['os'] }}</span>
                            </td>
                            <td class="px-5 py-3 whitespace-nowrap text-[var(--text-secondary)]" title="{{ $log->login_at->format('j M Y, g:i:s a') }}">
                                {{ $log->login_at->format('j M, g:i a') }}
                                <span class="block text-[11px] text-[var(--text-muted)]">{{ $log->login_at->diffForHumans() }}</span>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="px-5 py-10 text-center text-[var(--text-muted)]">{{ $filtered ? 'Nothing matches these filters.' : 'No sign-ins yet.' }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($logs->hasPages())
            <div class="px-5 py-3 border-t border-[var(--glass-border)]">{{ $logs->links() }}</div>
        @endif
    </div>
</div>
