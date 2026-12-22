<?php

use App\Livewire\LeadPortal\ResolvesLeadDashboard;
use App\Models\LeadDashboardTask;
use App\Services\LeadDashboard\LeadWork;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;
use Livewire\WithPagination;

/**
 * Scheduled tasks on the client lead dashboard, like CRM-H's task list: mine or the team's, overdue / today /
 * upcoming / done. Tick them off here or on the lead.
 */
new #[Layout('layouts.lead-portal')] class extends Component {
    use ResolvesLeadDashboard, WithPagination;

    #[Url(except: 'mine')]
    public string $who = 'mine';

    #[Url(except: 'open')]
    public string $when = 'open';

    public bool $showAdd = false;

    public array $newTask = ['title' => '', 'type' => 'call', 'priority' => 'medium', 'due_at' => '', 'assigned_user_id' => '', 'notes' => ''];

    public function mount(string $slug): void
    {
        $this->slug = $slug;
        $this->dashboard();
    }

    public function updating($property): void
    {
        if (in_array($property, ['who', 'when'], true)) {
            $this->resetPage();
        }
    }

    public function toggle(int $id): void
    {
        $task = LeadDashboardTask::visibleTo($this->leadUser())->findOrFail($id);
        LeadWork::completeTask($task, $this->leadUser(), ! $task->completed_at);
    }

    /** A task not tied to a lead (team to-dos); lead tasks are added on the lead */
    public function add(): void
    {
        $data = $this->validate([
            'newTask.title' => 'required|string|max:190',
            'newTask.type' => ['required', Rule::in(array_keys(LeadDashboardTask::TYPES))],
            'newTask.priority' => ['required', Rule::in(array_keys(LeadDashboardTask::PRIORITIES))],
            'newTask.due_at' => 'required|date',
            'newTask.assigned_user_id' => 'nullable',
            'newTask.notes' => 'nullable|string|max:5000',
        ], [], ['newTask.title' => 'task', 'newTask.due_at' => 'due date'])['newTask'];
        $me = $this->leadUser();
        $data['assigned_user_id'] = $me->canAssignLeads() && filled($data['assigned_user_id']) ? $this->teamMember((int) $data['assigned_user_id'])->id : $me->id;
        LeadWork::addTask(null, $this->dashboard()->id, $data, $me);
        $this->reset('newTask', 'showAdd');
        $this->toast('Task added');
    }

    public function with(): array
    {
        $me = $this->leadUser();
        $who = $me->seesAllLeads() ? $this->who : 'mine';
        $base = LeadDashboardTask::visibleTo($me)->when($who === 'mine', fn ($q) => $q->where('assigned_user_id', $me->id))
            ->when(ctype_digit($who), fn ($q) => $q->where('assigned_user_id', (int) $who));
        $tomorrow = today()->addDay();

        $tasks = (clone $base)->with(['lead', 'assignee'])
            ->when($this->when === 'overdue', fn ($q) => $q->open()->where('due_at', '<', today()))
            ->when($this->when === 'today', fn ($q) => $q->open()->where('due_at', '>=', today())->where('due_at', '<', $tomorrow))
            ->when($this->when === 'upcoming', fn ($q) => $q->open()->where(fn ($q) => $q->where('due_at', '>=', $tomorrow)->orWhereNull('due_at')))
            ->when($this->when === 'open', fn ($q) => $q->open())
            ->when($this->when === 'done', fn ($q) => $q->whereNotNull('completed_at')->latest('completed_at'))
            ->when($this->when !== 'done', fn ($q) => $q->orderByRaw('due_at is null')->orderBy('due_at'))
            ->paginate(30);

        return [
            'me' => $me,
            'tasks' => $tasks,
            'team' => $this->team(),
            'counts' => [
                'overdue' => (clone $base)->open()->where('due_at', '<', today())->count(),
                'today' => (clone $base)->open()->where('due_at', '>=', today())->where('due_at', '<', $tomorrow)->count(),
                'open' => (clone $base)->open()->count(),
            ],
        ];
    }

    public function rendering($view): void
    {
        $view->title('Tasks');
    }
}; ?>

<div class="space-y-5">
    <div class="flex flex-col sm:flex-row sm:items-end justify-between gap-3">
        <div>
            <h1 class="text-3xl font-bold tracking-tight text-gray-900">Tasks</h1>
            <p class="text-[15px] text-[var(--text-secondary)] mt-1 font-medium">Calls, emails and meetings to do for the team.</p>
        </div>
        <div class="flex gap-2">
            @if ($me->seesAllLeads())
                <select wire:model.live="who" class="lp-input !w-auto">
                    <option value="mine">My tasks</option>
                    <option value="all">Everyone's</option>
                    @foreach ($team as $member)@if ((int) $member->id !== (int) $me->id)<option value="{{ $member->id }}">{{ $member->name }}</option>@endif @endforeach
                </select>
            @endif
            <button wire:click="$toggle('showAdd')" class="lp-btn lp-btn-primary">Add task</button>
        </div>
    </div>

    <div class="flex items-center gap-2 overflow-x-auto lp-scroll pb-1">
        @foreach (['open' => ['All open', $counts['open']], 'overdue' => ['Overdue', $counts['overdue']], 'today' => ['Today', $counts['today']], 'upcoming' => ['Upcoming', null], 'done' => ['Done', null]] as $key => [$label, $count])
            <button wire:click="$set('when', '{{ $key }}')" class="px-3 py-1.5 rounded-full text-xs font-bold border whitespace-nowrap transition {{ $when === $key ? 'bg-[#5D87FF] text-white border-transparent' : ($key === 'overdue' && $count ? 'bg-white text-rose-600 border-rose-200' : 'bg-white text-[#5A6A85] border-[#EAEFF4] hover:border-[#5D87FF]') }}">
                {{ $label }} @if ($count !== null)<span class="opacity-70">{{ $count }}</span>@endif
            </button>
        @endforeach
    </div>

    @if ($showAdd)
        <form wire:submit="add" class="glass-card p-5 grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
            <div class="sm:col-span-2"><label class="lp-label">Task</label><input wire:model="newTask.title" type="text" placeholder="e.g. Prepare the weekly lead report" class="lp-input">@error('newTask.title')<p class="text-xs text-rose-600 mt-1">{{ $message }}</p>@enderror</div>
            <div><label class="lp-label">Type</label><select wire:model="newTask.type" class="lp-input">@foreach (LeadDashboardTask::TYPES as $k => $l)<option value="{{ $k }}">{{ $l }}</option>@endforeach</select></div>
            <div><label class="lp-label">Priority</label><select wire:model="newTask.priority" class="lp-input">@foreach (LeadDashboardTask::PRIORITIES as $k => $l)<option value="{{ $k }}">{{ $l }}</option>@endforeach</select></div>
            <div class="sm:col-span-2"><label class="lp-label">Due</label><input wire:model="newTask.due_at" type="datetime-local" class="lp-input">@error('newTask.due_at')<p class="text-xs text-rose-600 mt-1">{{ $message }}</p>@enderror</div>
            @if ($me->canAssignLeads())
                <div class="sm:col-span-2"><label class="lp-label">For</label>
                    <select wire:model="newTask.assigned_user_id" class="lp-input"><option value="">Me</option>@foreach ($team as $member)@if ((int) $member->id !== (int) $me->id)<option value="{{ $member->id }}">{{ $member->name }} ({{ $member->roleLabel() }})</option>@endif @endforeach</select></div>
            @endif
            <div class="sm:col-span-2 lg:col-span-4"><label class="lp-label">Notes</label><textarea wire:model="newTask.notes" rows="2" class="lp-input"></textarea></div>
            <div class="sm:col-span-2 lg:col-span-4 flex justify-end gap-2">
                <button type="button" wire:click="$set('showAdd', false)" class="lp-btn lp-btn-light">Cancel</button>
                <button type="submit" class="lp-btn lp-btn-primary">Add task</button>
            </div>
        </form>
    @endif

    <div class="glass-card overflow-hidden divide-y divide-[var(--glass-border)]">
        @forelse ($tasks as $t)
            <div wire:key="t-{{ $t->id }}" class="flex items-start gap-3 px-4 sm:px-5 py-3.5 {{ $t->completed_at ? 'opacity-60' : '' }}">
                <input type="checkbox" wire:click="toggle({{ $t->id }})" @checked($t->completed_at) class="mt-1 rounded border-[#C9D3E3] text-[#5D87FF] focus:ring-0" aria-label="{{ $t->completed_at ? 'Reopen' : 'Mark done' }}: {{ $t->title }}">
                <div class="min-w-0 flex-1">
                    <p class="text-sm font-semibold {{ $t->completed_at ? 'line-through' : '' }}">{{ $t->title }}
                        @if ($t->priority === 'high' && ! $t->completed_at)<span class="ml-1 text-[10px] font-bold uppercase text-rose-600 bg-rose-50 rounded px-1.5 py-0.5">High</span>@endif</p>
                    <p class="text-xs text-[var(--text-muted)] mt-0.5">
                        {{ LeadDashboardTask::TYPES[$t->type] ?? $t->type }}
                        @if ($t->lead) · <a href="{{ route('lead-portal.leads.index', [$slug, 'lead' => $t->lead_id]) }}" wire:navigate class="font-semibold text-[#5D87FF] hover:underline">{{ $t->lead->displayName() }}</a>@if ($t->lead->phone) · <a href="tel:{{ $t->lead->phone }}" class="hover:underline">{{ $t->lead->phone }}</a>@endif @endif
                        @if ($t->assignee && (int) $t->assignee->id !== (int) $me->id) · {{ $t->assignee->name }}@endif
                    </p>
                    @if ($t->notes)<p class="text-xs text-[var(--text-secondary)] mt-1 whitespace-pre-line">{{ $t->notes }}</p>@endif
                </div>
                <span class="text-xs font-bold whitespace-nowrap {{ $t->isOverdue() ? 'text-rose-600' : ($t->isDueToday() ? 'text-amber-600' : 'text-[var(--text-muted)]') }}">
                    {{ $t->completed_at ? 'Done ' . $t->completed_at->format('d M') : (LeadWork::dueLabel($t->due_at) ?? 'No date') }}
                </span>
            </div>
        @empty
            <div class="px-5 py-12 text-center">
                <p class="font-semibold">Nothing here</p>
                <p class="text-sm text-[var(--text-muted)] mt-1">Add a task above. Follow-up dates on the leads sheet show under Follow-up due on the Leads page.</p>
            </div>
        @endforelse
    </div>
    {{ $tasks->links() }}
</div>
