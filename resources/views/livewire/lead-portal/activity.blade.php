<?php

use App\Livewire\LeadPortal\ResolvesLeadDashboard;
use App\Models\LeadDashboardActivity;
use Livewire\Attributes\Layout;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;
use Livewire\WithPagination;

/**
 * Everything that happened on the dashboard: leads received, changes (old → new), notes, imports, exports.
 */
new #[Layout('layouts.lead-portal')] class extends Component {
    use ResolvesLeadDashboard, WithPagination;

    #[Url(except: '')]
    public string $type = '';

    public function mount(string $slug): void
    {
        $this->slug = $slug;
        $this->dashboard();
    }

    public function updatingType(): void
    {
        $this->resetPage();
    }

    #[On('lead-received')]
    public function refreshFeed(): void
    {
    }

    public function with(): array
    {
        $dashboard = $this->dashboard();

        return [
            'dashboard' => $dashboard,
            'activities' => LeadDashboardActivity::where('lead_dashboard_id', $dashboard->id)
                // A sales manager sees what happened on their own leads only
                ->when(! $this->leadUser()->seesAllLeads(), fn ($q) => $q->whereIn('lead_id', $this->visibleLeads()->withTrashed()->select('id')))
                ->when(in_array($this->type, ['created', 'updated', 'note', 'call', 'task', 'imported', 'exported', 'deleted'], true), fn ($q) => $q->where('type', $this->type))
                ->with('lead')
                ->latest('id')
                ->paginate(30),
        ];
    }

    public function rendering($view): void
    {
        $view->title('Activity');
    }
}; ?>

<div class="space-y-5">
    <div class="flex flex-col sm:flex-row sm:items-end justify-between gap-3">
        <div>
            <h1 class="text-3xl font-bold tracking-tight text-gray-900">Activity</h1>
            <p class="text-[15px] text-[var(--text-secondary)] mt-1 font-medium">Every lead received and every change, newest first.</p>
        </div>
        <select wire:model.live="type" class="lp-input sm:!w-48">
            <option value="">Everything</option>
            <option value="created">Leads received / added</option>
            <option value="updated">Changes</option>
            <option value="note">Notes</option>
            <option value="call">Calls</option>
            <option value="task">Tasks</option>
            <option value="imported">Imports</option>
            <option value="exported">Exports</option>
            <option value="deleted">Deleted</option>
        </select>
    </div>

    <div class="glass-card divide-y divide-[#EAEFF4]">
        @forelse ($activities as $activity)
            <div class="px-5 py-4 flex gap-3" wire:key="act-{{ $activity->id }}">
                <span class="mt-1.5 w-2.5 h-2.5 rounded-full shrink-0 {{ match ($activity->type) { 'created' => 'bg-emerald-500', 'note' => 'bg-amber-400', 'call' => 'bg-sky-500', 'task' => 'bg-violet-500', 'deleted' => 'bg-rose-500', 'imported', 'exported' => 'bg-slate-400', default => 'bg-[#5D87FF]' } }}"></span>
                <div class="min-w-0 flex-1">
                    <p class="text-sm">
                        @if ($activity->lead && ! $activity->lead->trashed())
                            <a href="{{ route('lead-portal.leads.index', [$dashboard->slug, 'lead' => $activity->lead_id]) }}" wire:navigate class="font-bold hover:text-[#5D87FF]">{{ $activity->lead->displayName() }}</a>
                            <span class="text-[#7C8FAC]">·</span>
                        @endif
                        <span class="{{ $activity->type === 'note' ? 'whitespace-pre-line' : '' }}">{{ $activity->description }}</span>
                    </p>
                    @if ($activity->changes && $activity->type === 'updated')
                        <p class="text-xs text-[#5A6A85] mt-0.5">
                            @foreach ($activity->changes as $change)
                                {{ $change['label'] ?? '' }}: <b>{{ \Illuminate\Support\Str::limit($change['to'] ?? '', 40) ?: 'empty' }}</b>@if (! $loop->last), @endif
                            @endforeach
                        </p>
                    @endif
                    <p class="text-[11px] text-[#7C8FAC] mt-0.5">{{ $activity->actor_name ?: 'System' }} · {{ $activity->created_at->format('d M Y, H:i') }}</p>
                </div>
            </div>
        @empty
            <p class="px-5 py-12 text-center text-sm text-[#7C8FAC]">Nothing yet.</p>
        @endforelse
    </div>

    {{ $activities->links() }}
</div>
