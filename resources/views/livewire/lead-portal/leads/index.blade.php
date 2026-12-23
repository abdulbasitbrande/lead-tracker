<?php

use App\Livewire\LeadPortal\ResolvesLeadDashboard;
use App\Models\LeadDashboardLead;
use App\Services\LeadDashboard\LeadAssignment;
use App\Services\LeadDashboard\LeadDateRange;
use App\Services\LeadDashboard\LeadFilters;
use App\Services\LeadDashboard\LeadHistory;
use App\Services\LeadDashboard\LeadImporter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

/**
 * The client's leads, as the Leads Tracking Sheet: the sheet's columns in its order with its headings and dropdowns,
 * every cell edited in place (saved when it changes, kept in the lead's history). New leads from the landing page
 * land at the top. No separate lead page.
 */
new #[Layout('layouts.lead-portal')] class extends Component {
    use ResolvesLeadDashboard, WithFileUploads, WithPagination;

    #[Url(except: '')] public string $lead = '';
    #[Url(except: '')] public string $search = '';
    #[Url(except: '')] public string $status = '';
    #[Url(except: '')] public string $quality = '';
    #[Url(except: '')] public string $source = '';
    #[Url(except: '')] public string $channel = '';
    #[Url(except: '')] public string $urlsource = '';
    #[Url(except: '')] public string $converted = '';
    #[Url(except: '')] public string $sql = '';
    #[Url(except: '')] public string $followup = '';
    #[Url(except: '')] public string $assigned = '';
    #[Url(except: '')] public string $campaign = '';
    #[Url(except: '')] public string $landing = '';
    #[Url(except: '')] public string $formname = '';
    #[Url(except: '')] public string $from = '';
    #[Url(except: '')] public string $to = '';
    #[Url(except: '')] public string $origin = '';
    #[Url(except: 'newest')] public string $sort = 'newest';

    public int $perPage = 50;

    public array $selected = [];

    public bool $showFilters = false;

    /** The date range picker: a LeadDateRange preset, "custom", or "" for any date (sets from / to) */
    public string $range = '';

    // Add lead
    public bool $showAdd = false;
    public array $form = [];

    /** The lead whose visitor details are open */
    public ?int $visitorId = null;

    // Import
    public bool $showImport = false;
    public $file;
    public ?array $importResult = null;

    /** Sheet cells edited in place (Assigned To is a team member, saved as the lead's owner) */
    private const TEXT_CELLS = ['name' => 190, 'phone' => 64, 'url_lead_source' => 100, 'service_interest' => 190, 'comments' => 5000, 'sales_comments' => 5000, 'followup1_status' => 190, 'followup2_status' => 190];

    private const DATE_CELLS = ['lead_date', 'followup1_date', 'followup2_date'];

    public function mount(string $slug): void
    {
        $this->slug = $slug;
        $this->dashboard();
        $this->resetForm();
        $this->showFilters = $this->source . $this->campaign . $this->landing . $this->formname . $this->channel !== ''
            || ! in_array($this->followup, ['', 'due'], true);
        $this->range = LeadDateRange::match($this->from, $this->to, $this->dashboard()->id);
    }

    /** Picking a range fills in the dates; "custom" keeps them for editing (a week to start from) */
    public function updatedRange(string $range): void
    {
        if ($range === '') {
            [$this->from, $this->to] = ['', ''];
        } elseif ($range === 'custom') {
            if ($this->from === '' && $this->to === '') {
                [$this->from, $this->to] = [today()->subDays(6)->toDateString(), today()->toDateString()];
            }
        } elseif (array_key_exists($range, LeadDateRange::PRESETS)) {
            [$start, $end] = LeadDateRange::preset($range, $this->dashboard()->id);
            [$this->from, $this->to] = [$start->toDateString(), $end->toDateString()];
        }
        $this->resetPage();
        $this->selected = [];
    }

    public function updatedFrom(): void
    {
        $this->range = LeadDateRange::match($this->from, $this->to, $this->dashboard()->id);
    }

    public function updatedTo(): void
    {
        $this->range = LeadDateRange::match($this->from, $this->to, $this->dashboard()->id);
    }

    private function resetForm(): void
    {
        $this->form = ['name' => '', 'phone' => '', 'email' => '', 'lead_source' => 'Phone Call', 'service_interest' => '', 'comments' => '', 'owner_id' => '', 'lead_date' => today()->toDateString()];
    }

    public function updating($property): void
    {
        if (in_array($property, [...LeadFilters::KEYS, 'sort', 'perPage'], true)) {
            $this->resetPage();
            $this->selected = [];
        }
    }

    public function clearFilters(): void
    {
        // Stays on the view picked in the menu (New Leads)
        $this->reset(...array_diff(LeadFilters::KEYS, ['status']));
        $this->range = '';
        $this->sort = 'newest';
        $this->resetPage();
    }

    #[On('lead-received')]
    public function refreshList(): void
    {
        // re-render: the new lead appears at the top
    }

    private function filters(): array
    {
        return collect(LeadFilters::KEYS)->mapWithKeys(fn ($k) => [$k => $this->{$k}])->all();
    }

    /**
     * Save one cell of the sheet. Returns false (and says why) when the value is not allowed, so the page puts
     * the old value back.
     */
    public function saveCell(int $id, string $field, $value): bool
    {
        $lead = $this->findLead($id);
        $value = is_string($value) ? trim($value) : $value;
        $value = $value === '' ? null : $value;

        if ($field === 'owner_id') {
            return $this->assignCell($lead, $value);
        }

        $rules = match (true) {
            isset(self::TEXT_CELLS[$field]) => ['nullable', 'string', 'max:' . self::TEXT_CELLS[$field]],
            in_array($field, self::DATE_CELLS, true) => ['nullable', 'date_format:Y-m-d'],
            $field === 'email' => ['nullable', 'email', 'max:190'],
            // The sheet's dropdowns (a value already on the lead, say from an older import, stays allowed)
            array_key_exists($field, LeadDashboardLead::dropdowns()) => ['nullable', Rule::in([...array_keys(LeadDashboardLead::dropdowns()[$field]), $lead->getRawOriginal($field)])],
            default => null,
        };
        if ($rules === null) {
            return false;
        }
        $validator = Validator::make(['value' => $value], ['value' => $rules], [], ['value' => LeadDashboardLead::SHEET_COLUMNS[$field] ?? LeadDashboardLead::EXTRA_COLUMNS[$field] ?? $field]);
        if ($validator->fails()) {
            $this->toast('Not saved', $validator->errors()->first('value'), 'error');

            return false;
        }

        LeadHistory::update($lead, [$field => $value]);
        $this->markSeen($lead);

        return true;
    }

    private function assignCell(LeadDashboardLead $lead, $value): bool
    {
        if (! $this->leadUser()->canAssignLeads()) {
            $this->toast('Not saved', 'Only the owner, head of sales or qualifier can assign leads.', 'error');

            return false;
        }
        $owner = $value ? $this->teamMember((int) $value) : null;
        if ((int) $lead->owner_id !== (int) $owner?->id) {
            LeadAssignment::assign($lead, $owner);
        }
        $this->markSeen($lead);

        return true;
    }

    /** The NEW tag goes once someone has worked the lead */
    private function markSeen(LeadDashboardLead $lead): void
    {
        if (! $lead->first_viewed_at) {
            $lead->forceFill(['first_viewed_at' => now()])->saveQuietly();
        }
    }

    /** Give the ticked leads to a team member (owners, heads of sales and qualifiers) */
    public function bulkAssign($userId): void
    {
        abort_unless($this->leadUser()->canAssignLeads(), 403);
        $owner = $userId ? $this->teamMember((int) $userId) : null;
        $leads = $this->visibleLeads()->whereIn('id', array_map('intval', $this->selected))->get();
        foreach ($leads as $lead) {
            LeadAssignment::assign($lead, $owner);
        }
        $this->selected = [];
        $this->toast($leads->count() . ' ' . str('lead')->plural($leads->count()) . ($owner ? ' assigned to ' . $owner->name : ' unassigned'));
    }

    /** Set a dropdown column on the ticked leads */
    public function bulkSet(string $field, string $value): void
    {
        abort_unless(in_array($field, ['quality', 'sql_status', 'converted', 'followup_required'], true), 422);
        abort_unless(array_key_exists($value, LeadDashboardLead::dropdowns()[$field]), 422);
        $leads = $this->visibleLeads()->whereIn('id', array_map('intval', $this->selected))->get();
        foreach ($leads as $lead) {
            LeadHistory::update($lead, [$field => $value]);
            $this->markSeen($lead);
        }
        $this->selected = [];
        $this->toast($leads->count() . ' ' . str('lead')->plural($leads->count()) . ' updated', LeadDashboardLead::SHEET_COLUMNS[$field] . ': ' . LeadDashboardLead::dropdowns()[$field][$value]);
    }

    public function bulkDelete(): void
    {
        abort_unless($this->leadUser()->canDeleteLeads(), 403);
        $leads = $this->visibleLeads()->whereIn('id', array_map('intval', $this->selected))->get();
        foreach ($leads as $lead) {
            $lead->delete();
            LeadHistory::record($lead->lead_dashboard_id, $lead, 'deleted', 'Deleted lead ' . $lead->displayName());
        }
        $this->selected = [];
        $this->toast($leads->count() . ' ' . str('lead')->plural($leads->count()) . ' deleted');
    }

    public function addLead(): void
    {
        $data = $this->validate([
            'form.name' => 'required|string|max:190',
            'form.phone' => 'nullable|string|max:64',
            'form.email' => 'nullable|email|max:190',
            'form.lead_source' => ['nullable', Rule::in(LeadDashboardLead::LEAD_SOURCES)],
            'form.service_interest' => 'nullable|string|max:190',
            'form.comments' => 'nullable|string|max:5000',
            'form.owner_id' => 'nullable',
            'form.lead_date' => 'nullable|date',
        ], [], ['form.name' => 'name', 'form.email' => 'email ID', 'form.phone' => 'phone'])['form'];

        // A sales manager's own leads are theirs; others choose who gets it
        $user = $this->leadUser();
        $owner = ! $user->canAssignLeads() ? $user : (filled($data['owner_id'] ?? null) ? $this->teamMember((int) $data['owner_id']) : null);
        unset($data['owner_id']);

        $lead = LeadDashboardLead::create([
            ...array_map(fn ($v) => $v === '' ? null : $v, $data),
            'lead_date' => $data['lead_date'] ?: today(),
            'lead_dashboard_id' => $this->dashboard()->id,
            'origin' => 'manual',
            'first_viewed_at' => now(),
        ]);
        LeadHistory::record($lead->lead_dashboard_id, $lead, 'created', 'Lead added by hand');
        if ($owner) {
            LeadAssignment::assign($lead, $owner);
        }

        $this->showAdd = false;
        $this->resetForm();
        $this->toast('Lead added', $lead->displayName());
    }

    public function import(): void
    {
        abort_unless($this->leadUser()->canImport(), 403);
        $this->validate(['file' => 'required|file|max:' . (int) config('lead_dashboards.import_max_kb', 10240)]);
        $extension = strtolower($this->file->getClientOriginalExtension());
        if (! in_array($extension, ['xlsx', 'csv', 'txt'], true)) {
            $this->addError('file', 'Upload an Excel (.xlsx) or CSV file.');

            return;
        }
        try {
            $this->importResult = LeadImporter::import($this->dashboard(), $this->file->getRealPath(), $this->file->getClientOriginalName());
        } catch (\RuntimeException $e) {
            $this->addError('file', $e->getMessage());

            return;
        }
        $this->file = null;
        $this->resetPage();
    }

    public function showVisitor(int $id): void
    {
        $this->visitorId = $this->visibleLeads()->whereKey($id)->exists() ? $id : null;
    }

    public function closeImport(): void
    {
        $this->showImport = false;
        $this->importResult = null;
        $this->file = null;
        $this->resetErrorBag('file');
    }

    public function with(): array
    {
        $dashboard = $this->dashboard();
        $base = $this->visibleLeads();
        $user = $this->leadUser();
        $perPage = in_array($this->perPage, [25, 50, 100, 200], true) ? $this->perPage : 50;
        $exportQuery = array_filter([...$this->filters(), 'sort' => $this->sort === 'newest' ? '' : $this->sort]);
        $summary = LeadFilters::query($dashboard->id, $this->filters(), 'newest', $user)->reorder()
            ->selectRaw("count(*) as total, sum(case when quality = 'qualified' then 1 else 0 end) as mql, sum(case when sql_status = 'qualified' then 1 else 0 end) as sqls, sum(case when converted = 'yes' then 1 else 0 end) as won, sum(case when origin = 'form' and first_viewed_at is null then 1 else 0 end) as unseen")
            ->toBase()->first();

        return [
            'summary' => $summary,
            'dashboard' => $dashboard,
            'leads' => LeadFilters::query($dashboard->id, $this->filters(), $this->sort, $user)->with('owner')->paginate($perPage),
            'total' => (clone $base)->count(),
            'dueCount' => (clone $base)->followupDue()->count(),
            'unassignedCount' => (clone $base)->whereNull('owner_id')->where(fn ($q) => $q->whereNull('assigned_to')->orWhere('assigned_to', ''))->count(),
            'dropdowns' => LeadDashboardLead::dropdowns(),
            'team' => $this->salesTeam(),
            'me' => $user,
            'channels' => (clone $base)->whereNotNull('channel')->distinct()->orderBy('channel')->pluck('channel'),
            'urlSources' => (clone $base)->whereNotNull('url_lead_source')->where('url_lead_source', '!=', '')->distinct()->orderBy('url_lead_source')->pluck('url_lead_source'),
            'campaigns' => (clone $base)->whereNotNull('utm_campaign')->where('utm_campaign', '!=', '')->distinct()->orderBy('utm_campaign')->pluck('utm_campaign'),
            'formNames' => (clone $base)->whereNotNull('form_name')->where('form_name', '!=', '')->distinct()->orderBy('form_name')->pluck('form_name'),
            'exportQuery' => $exportQuery,
            'filtered' => collect($this->filters())->except(['followup', 'lead'])->filter(fn ($v) => $v !== '')->isNotEmpty() || ! in_array($this->followup, ['', 'due'], true),
            'visitorLead' => $visitorLead = $this->visitorId ? $this->visibleLeads()->find($this->visitorId) : null,
            'visitor' => $visitorLead ? \App\Services\LeadDashboard\LeadVisitor::describe($visitorLead) : null,
            'moreFiltered' => $this->source . $this->campaign . $this->landing . $this->formname . $this->channel !== '' || ! in_array($this->followup, ['', 'due'], true),
        ];
    }

    public function rendering($view): void
    {
        $view->title('Leads');
    }
}; ?>

@php
    $h = LeadDashboardLead::SHEET_COLUMNS;
    $urlSourceLabel = LeadDashboardLead::EXTRA_COLUMNS['url_lead_source'];
    $pageSourceLabel = LeadDashboardLead::EXTRA_COLUMNS['landing_page_url'];
    // Colours like the sheet's dropdown chips
    $tone = fn (?string $v) => match ($v) {
        'qualified', 'yes' => 'ld-v-good',
        'non_qualified', 'no' => 'ld-v-bad',
        'in_progress' => 'ld-v-wait',
        'future_prospect' => 'ld-v-later',
        default => '',
    };
    $canAssign = $me->canAssignLeads();
    // Filter labels: the sheet's heading without its bracketed hint, so each stays on one line (the full heading is the tooltip)
    $short = fn (string $heading) => trim(preg_replace('/\s*\((Yes No|Sales Person)\)$/i', '', $heading));
@endphp

<div class="space-y-4 max-md:pb-16">
    <style>
        /* The leads sheet: cells look like a spreadsheet's until clicked (".ld-wrap .ld-sheet" outranks the CRM and theme input styles) */
        .ld-wrap { max-height: calc(100vh - 230px); min-height: 320px; overflow: auto; }
        .ld-sheet { border-collapse: separate; border-spacing: 0; font-size: 13px; }
        .ld-sheet th { position: sticky; top: 0; z-index: 2; background: #F6F8FB; color: #2A3547; font-size: 12px; text-align: left; white-space: nowrap; padding: 9px 10px; border-bottom: 1px solid #DFE5EF; border-right: 1px solid #EAEFF4; }
        .ld-sheet td { padding: 2px 3px; border-bottom: 1px solid #EAEFF4; border-right: 1px solid #F1F4F8; background: #fff; vertical-align: middle; }
        .ld-sheet tr:hover td { background: #FAFBFF; }
        .ld-sheet tr.ld-picked td { background: #EEF3FF; }
        .ld-sheet tr.ld-new td { background: #FFFBEB; }
        .ld-wrap .ld-sheet .ld-cell { width: 100%; min-width: 0; border: 1px solid transparent !important; border-radius: 6px !important; padding: 6px 7px !important; box-shadow: none !important; background-color: transparent !important; font-size: 13px; color: #2A3547; text-overflow: ellipsis; }
        .ld-wrap .ld-sheet select.ld-cell { padding-right: 24px !important; background-position: right 4px center !important; background-size: 16px !important; cursor: pointer; font-weight: 600; }
        .ld-wrap .ld-sheet .ld-cell:hover { border-color: #DFE5EF !important; background-color: #fff !important; }
        .ld-wrap .ld-sheet .ld-cell:focus { border-color: #5D87FF !important; background-color: #fff !important; box-shadow: 0 0 0 2px rgba(93, 135, 255, .15) !important; outline: none; }
        .ld-wrap .ld-sheet .ld-cell.ld-saving { opacity: .55; }
        .ld-wrap .ld-sheet .ld-cell.ld-saved { border-color: #13DEB9 !important; }
        .ld-wrap .ld-sheet .ld-cell.ld-v-good { color: #0E9F6E !important; } .ld-wrap .ld-sheet .ld-cell.ld-v-bad { color: #E02424 !important; }
        .ld-wrap .ld-sheet .ld-cell.ld-v-wait { color: #C27803 !important; } .ld-wrap .ld-sheet .ld-cell.ld-v-later { color: #3F83F8 !important; }
        .ld-sheet .ld-ro { padding: 6px 8px; color: #5A6A85; white-space: nowrap; display: block; overflow: hidden; text-overflow: ellipsis; }
        @media (min-width: 768px) {
            .ld-sheet .ld-stick { position: sticky; z-index: 1; }
            .ld-sheet th.ld-stick { z-index: 3; }
            .ld-sheet .ld-stick-1 { left: 0; } .ld-sheet .ld-stick-2 { left: 38px; } .ld-sheet .ld-stick-3 { left: 176px; box-shadow: 4px 0 6px -4px rgba(42, 53, 71, .18); }
        }
        /* Phones: the list of leads, and one lead in a sheet (shell: "Phone app shell" in resources/css/app.css) */
        @media (max-width: 767px) {
            .ld-rows { margin: 0 -16px; border-top: 1px solid var(--h-line, #E7E7EB); background: var(--h-card, #fff); }
            .ld-rows > li { border-bottom: 1px solid var(--h-line, #E7E7EB); }
            .ld-row { display: flex; flex-direction: column; gap: 4px; width: 100%; min-height: 64px; padding: 12px 16px; text-align: left; }
            .ld-row:active { background: var(--h-purple-tint, #F3ECFC); }
            .ld-row-top { display: flex; align-items: center; gap: 8px; }
            .ld-row-name { min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-size: 16px; font-weight: 600; line-height: 22px; color: var(--h-text, #0B0A12); }
            .ld-row-date { flex: none; margin-left: auto; font-size: 13px; color: var(--h-text-3, #66616F); font-variant-numeric: tabular-nums; }
            .ld-new-tag { flex: none; padding: 1px 7px; border-radius: 999px; background: #FF9A5C; color: #1A1D23; font-size: 11px; font-weight: 700; line-height: 16px; }
            .ld-row-sub { display: flex; align-items: center; gap: 12px; min-width: 0; font-size: 14px; line-height: 20px; color: var(--h-text-3, #66616F); }
            .ld-row-channel { flex: none; margin-left: auto; font-size: 13px; font-weight: 600; color: var(--h-text-2, #3D3947); }
            .ld-row-tags { display: flex; align-items: center; gap: 12px; margin-top: 2px; }
            .ld-row-chips { display: flex; flex: 1; gap: 6px; min-width: 0; overflow: hidden; }
            .ld-chip { flex: none; padding: 2px 8px; border-radius: 6px; background: #F1F0F4; color: var(--h-text-2, #3D3947); font-size: 12px; font-weight: 600; line-height: 16px; white-space: nowrap; }
            .ld-chip.ld-v-good { background: #E3F5EC; color: #0A6644; } .ld-chip.ld-v-bad { background: #FDECEE; color: #B4232C; }
            .ld-chip.ld-v-wait { background: #FCF1D8; color: #855000; } .ld-chip.ld-v-later { background: #E7EFFE; color: #1D4FBF; }
            .ld-row-owner { flex: none; max-width: 38%; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-size: 13px; color: var(--h-text-3, #66616F); }

            .ld-edit { height: min(92vh, 92dvh); }
            .ld-edit-head { display: flex; flex: none; align-items: flex-start; gap: 8px; padding: 2px 8px 10px 20px; border-bottom: 1px solid var(--h-line, #E7E7EB); }
            .ld-edit-title { display: flex; align-items: center; gap: 8px; font-size: 19px; font-weight: 700; line-height: 26px; letter-spacing: -0.01em; color: var(--h-text, #0B0A12); }
            .ld-edit-meta { display: flex; gap: 10px; min-height: 18px; font-size: 13px; line-height: 18px; color: var(--h-text-3, #66616F); }
            .ld-edit-saved { font-weight: 600; color: #0A6644; }
            .ld-edit-close { display: flex; flex: none; align-items: center; justify-content: center; width: 44px; height: 44px; border-radius: 999px; color: var(--h-text-3, #66616F); }
            .ld-edit-close:active { background: var(--h-purple-tint, #F3ECFC); }
            .ld-edit-close svg { width: 22px; height: 22px; }
            .ld-edit .app-sheet-body { padding: 16px 20px 32px; }
            .ld-acts { display: grid; grid-auto-flow: column; grid-auto-columns: minmax(0, 1fr); gap: 8px; margin-bottom: 20px; }
            .ld-act { display: flex; align-items: center; justify-content: center; gap: 8px; height: 46px; border: 1px solid var(--h-purple-line, #D8C3F5); border-radius: 12px; background: var(--h-purple-tint, #F3ECFC); color: var(--h-purple-deep, #5420A3); font-size: 14px; font-weight: 600; }
            .ld-act:active { background: var(--h-purple-tint-2, #E9DCFA); transform: scale(0.97); }
            .ld-act svg { width: 18px; height: 18px; stroke-width: 1.9; }
            .ld-group { margin: 26px 0 12px; font-size: 15px; font-weight: 700; color: var(--h-text, #0B0A12); }
            .ld-fields { display: grid; gap: 14px; }
            .ld-f2 { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); gap: 12px; align-items: end; }
            .ld-f { display: block; min-width: 0; }
            .ld-f > span { display: block; margin-bottom: 6px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-size: 13px; font-weight: 500; color: var(--h-text-3, #66616F); }
            .ld-edit .lp-input { min-height: 46px; font-size: 16px; }
            .ld-edit textarea.lp-input { line-height: 1.4; }
            .ld-edit .ld-saving { opacity: .55; }
            .ld-ro-field { display: flex; align-items: center; min-height: 46px; font-size: 16px; color: var(--h-text, #0B0A12); }
            .ld-edit .app-row { margin: 0 -8px; width: calc(100% + 16px); }
        }
    </style>

    {{-- Header --}}
    <div class="flex flex-col lg:flex-row lg:items-end justify-between gap-4">
        <div>
            <h1 class="text-3xl font-bold tracking-tight text-gray-900">Leads</h1>
            <p class="text-[15px] text-[var(--text-secondary)] mt-1 font-medium">{{ number_format($total) }} in total. New leads land at the top; <span class="max-md:hidden">click any cell to update it.</span><span class="md:hidden">tap one to update it.</span> Changes save on their own.</p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <button wire:click="$set('showAdd', true)" class="lp-btn lp-btn-primary max-md:!hidden">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-width="2.5" d="M12 5v14m7-7H5"/></svg>Add lead
            </button>
            @if ($me->canImport())
                <button wire:click="$set('showImport', true)" class="lp-btn lp-btn-light">Import</button>
            @endif
            <div x-data="{ open: false }" class="relative">
                <button @click="open = !open" @click.outside="open = false" class="lp-btn lp-btn-light">
                    Export
                    <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-width="2.5" d="M19 9l-7 7-7-7"/></svg>
                </button>
                <div x-show="open" x-cloak x-transition class="absolute right-0 mt-2 w-56 lp-card shadow-xl p-1.5 z-30">
                    <a href="{{ route('lead-portal.export', [$dashboard->slug, 'xlsx', ...$exportQuery]) }}" class="block px-3 py-2 rounded-lg text-sm font-semibold hover:bg-blue-50">Excel (.xlsx)</a>
                    <a href="{{ route('lead-portal.export', [$dashboard->slug, 'docx', ...$exportQuery]) }}" class="block px-3 py-2 rounded-lg text-sm font-semibold hover:bg-blue-50">Word (.docx)</a>
                    <a href="{{ route('lead-portal.export', [$dashboard->slug, 'csv', ...$exportQuery]) }}" class="block px-3 py-2 rounded-lg text-sm font-semibold hover:bg-blue-50">CSV</a>
                    <p class="px-3 pt-1 pb-2 text-[11px] text-[#7C8FAC]">Exports the leads on screen, in the tracking sheet's columns.</p>
                </div>
            </div>
        </div>
    </div>

    {{-- One lead (from a notification or the history), or the new ones --}}
    @if ($lead !== '' || $status !== '')
        <div class="glass-card p-3 flex items-center justify-between gap-3 !border-[#5D87FF] bg-blue-50/50">
            <span class="text-sm font-semibold">{{ $lead !== '' ? 'Showing one lead.' : ($status === 'unseen' ? 'Showing new leads: nobody has updated them yet.' : 'Showing leads with status ' . (LeadDashboardLead::STATUSES[$status] ?? $status) . '.') }}</span>
            <button wire:click="$set('lead', ''); $set('status', '')" class="lp-btn lp-btn-light !py-1.5 !text-xs">Show all leads</button>
        </div>
    @endif

    {{-- Search, quick views and filters (on phones: no card, the views and filters as strips that scroll sideways) --}}
    <div class="glass-card lp-filtercard p-3 sm:p-4 space-y-3">
        <div class="flex flex-col lg:flex-row gap-2">
            <div class="relative flex-1">
                <svg class="w-4 h-4 absolute left-3 top-1/2 -translate-y-1/2 text-[#7C8FAC]" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/></svg>
                <input wire:model.live.debounce.300ms="search" type="search" placeholder="Search name, phone, email, service, comments…" class="lp-input !pl-9">
            </div>
            <div class="lp-strip flex flex-wrap gap-2">
                <button wire:click="$set('followup', '{{ $followup === 'due' ? '' : 'due' }}')" class="lp-btn {{ $followup === 'due' ? 'lp-btn-primary' : 'lp-btn-light' }}">Follow-up due <span class="opacity-70">{{ $dueCount }}</span></button>
                @if ($me->seesAllLeads())
                    <button wire:click="$set('assigned', '{{ $assigned === 'none' ? '' : 'none' }}')" class="lp-btn {{ $assigned === 'none' ? 'lp-btn-primary' : 'lp-btn-light' }}">Not assigned <span class="opacity-70">{{ $unassignedCount }}</span></button>
                @endif
                <select wire:model.live="sort" class="lp-input !w-auto" aria-label="Sort">
                    <option value="newest">Date: newest first</option>
                    <option value="oldest">Date: oldest first</option>
                    <option value="name">Name A–Z</option>
                    <option value="followup">1st Followup Date</option>
                </select>
                <button wire:click="$toggle('showFilters')" class="lp-btn lp-btn-light {{ $moreFiltered ? '!border-[#5D87FF] !text-[#5D87FF]' : '' }}" aria-expanded="{{ $showFilters ? 'true' : 'false' }}">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-width="2" d="M3 4h18M6 12h12M10 20h4"/></svg>More filters
                </button>
            </div>
        </div>

        {{-- Date range and the main filters, always in view --}}
        <div class="lp-filters grid-cols-2 md:grid-cols-4 2xl:grid-cols-8">
            <div><label class="lp-label" for="ld-range">Date range</label>
                <select id="ld-range" wire:model.live="range" class="lp-input font-semibold">
                    <option value="">Any date</option>
                    @foreach (LeadDateRange::PRESETS as $k => $l)<option value="{{ $k }}">{{ $l }}</option>@endforeach
                    <option value="custom">Custom dates</option>
                </select></div>
            <div><label class="lp-label" for="ld-from">From</label><input id="ld-from" wire:model.live="from" type="date" class="lp-input"></div>
            <div><label class="lp-label" for="ld-to">To</label><input id="ld-to" wire:model.live="to" type="date" class="lp-input"></div>
            <div><label class="lp-label" for="ld-urlsource" title="{{ $urlSourceLabel }}">{{ $urlSourceLabel }}</label>
                <select id="ld-urlsource" wire:model.live="urlsource" class="lp-input"><option value="">Any</option>@foreach ($urlSources as $us)<option value="{{ $us }}">{{ $us }}</option>@endforeach<option value="none">No leadsource tag</option></select></div>
            <div><label class="lp-label" for="ld-quality" title="{{ $h['quality'] }}">{{ $h['quality'] }}</label>
                <select id="ld-quality" wire:model.live="quality" class="lp-input"><option value="">Any</option>@foreach ($dropdowns['quality'] as $k => $l)<option value="{{ $k }}">{{ $l }}</option>@endforeach<option value="none">Blank</option></select></div>
            <div><label class="lp-label" for="ld-sql">{{ $h['sql_status'] }}</label>
                <select id="ld-sql" wire:model.live="sql" class="lp-input"><option value="">Any</option>@foreach ($dropdowns['sql_status'] as $k => $l)<option value="{{ $k }}">{{ $l }}</option>@endforeach</select></div>
            <div><label class="lp-label" for="ld-converted" title="{{ $h['converted'] }}">{{ $short($h['converted']) }}</label>
                <select id="ld-converted" wire:model.live="converted" class="lp-input"><option value="">Any</option>@foreach ($dropdowns['converted'] as $k => $l)<option value="{{ $k }}">{{ $l }}</option>@endforeach</select></div>
            @if ($me->seesAllLeads())
                <div><label class="lp-label" for="ld-assigned" title="{{ $h['assigned_to'] }}">{{ $short($h['assigned_to']) }}</label>
                    <select id="ld-assigned" wire:model.live="assigned" class="lp-input"><option value="">Anyone</option><option value="me">Me</option><option value="none">Not assigned</option>@foreach ($team as $member)<option value="{{ $member->id }}">{{ $member->name }}</option>@endforeach</select></div>
            @endif
        </div>

        @if ($showFilters)
            <div class="lp-filters grid-cols-2 md:grid-cols-4 2xl:grid-cols-8">
                <div><label class="lp-label">{{ $h['lead_source'] }}</label>
                    <select wire:model.live="source" class="lp-input"><option value="">Any</option>@foreach ($dropdowns['lead_source'] as $k => $l)<option value="{{ $k }}">{{ $l }}</option>@endforeach</select></div>
                <div><label class="lp-label">{{ $h['followup_required'] }}</label>
                    <select wire:model.live="followup" class="lp-input"><option value="">Any</option>@foreach ($dropdowns['followup_required'] as $k => $l)<option value="{{ $k }}">{{ $l }}</option>@endforeach<option value="due">Follow-up date due</option></select></div>
                <div><label class="lp-label">Channel</label>
                    <select wire:model.live="channel" class="lp-input"><option value="">Any</option>@foreach ($channels as $c)<option value="{{ $c }}">{{ $c }}</option>@endforeach<option value="none">Added by hand / imported</option></select></div>
                <div><label class="lp-label">Campaign</label>
                    <select wire:model.live="campaign" class="lp-input"><option value="">Any</option><option value="none">No campaign</option>@foreach ($campaigns as $c)<option value="{{ $c }}">{{ $c }}</option>@endforeach</select></div>
                <div class="col-span-2"><label class="lp-label">{{ $pageSourceLabel }}</label>
                    <input wire:model.live.debounce.400ms="landing" type="text" placeholder="contains…" class="lp-input"></div>
                <div class="col-span-2"><label class="lp-label">Form</label>
                    <select wire:model.live="formname" class="lp-input"><option value="">Any</option>@foreach ($formNames as $f)<option value="{{ $f }}">{{ $f }}</option>@endforeach<option value="none">Not known</option></select></div>
            </div>
        @endif

        {{-- What the leads on screen add up to --}}
        @php
            $n = (int) $summary->total;
            $share = fn ($v) => $n ? ' (' . round($v / $n * 100) . '%)' : '';
            $fromDate = LeadDateRange::date($from);
            $toDate = LeadDateRange::date($to);
            $rangeText = $fromDate || $toDate ? ', ' . ($fromDate && ! $toDate ? 'from ' . $fromDate->format('d M Y') : (! $fromDate ? 'up to ' . $toDate->format('d M Y') : LeadDateRange::label($fromDate, $toDate))) : '';
        @endphp
        <div class="flex flex-wrap items-center gap-x-5 gap-y-2 pt-3 border-t border-[#EAEFF4] text-sm">
            <span><strong class="text-base">{{ number_format($n) }}</strong> <span class="text-[#5A6A85]">{{ $n === 1 ? 'lead' : 'leads' }}{{ $rangeText }}</span></span>
            <span class="text-[#5A6A85]">MQL Qualified <strong class="text-[#2A3547]">{{ number_format($summary->mql) }}</strong>{{ $share($summary->mql) }}</span>
            <span class="text-[#5A6A85]">SQL Qualified <strong class="text-[#2A3547]">{{ number_format($summary->sqls) }}</strong>{{ $share($summary->sqls) }}</span>
            <span class="text-[#5A6A85]">Converted <strong class="text-[#2A3547]">{{ number_format($summary->won) }}</strong>{{ $share($summary->won) }}</span>
            @if ($summary->unseen)<span class="text-[#5A6A85]">Not updated yet <strong class="text-[#2A3547]">{{ number_format($summary->unseen) }}</strong></span>@endif
            <span class="ml-auto flex items-center gap-3">
                @if ($filtered)<button wire:click="clearFilters" class="text-xs font-semibold text-[#5A6A85] hover:underline">Clear filters</button>@endif
                <a href="{{ route('lead-portal.reports', [$dashboard->slug, ...($range === '' ? ['range' => 'all'] : ($range === 'custom' ? ['range' => 'custom', 'from' => $from, 'to' => $to] : ['range' => $range]))]) }}" wire:navigate class="text-xs font-bold text-[#5D87FF] hover:underline">Reports for these dates →</a>
            </span>
        </div>
    </div>

    {{-- Bulk actions --}}
    @if (count($selected) > 0)
        <div class="glass-card p-3 flex flex-wrap items-center gap-2 !border-[#5D87FF] bg-blue-50/50">
            <span class="text-sm font-bold mr-2">{{ count($selected) }} selected</span>
            @foreach (['quality', 'sql_status', 'converted', 'followup_required'] as $field)
                <select wire:change="bulkSet('{{ $field }}', $event.target.value); $event.target.value = ''" class="lp-input !w-auto !py-1.5 !text-xs" aria-label="Set {{ $h[$field] }} on the selected leads">
                    <option value="">{{ $h[$field] }}…</option>
                    @foreach ($dropdowns[$field] as $k => $l)<option value="{{ $k }}">{{ $l }}</option>@endforeach
                </select>
            @endforeach
            @if ($canAssign)
                <select wire:change="bulkAssign($event.target.value); $event.target.value = ''" class="lp-input !w-auto !py-1.5 !text-xs" aria-label="Assign the selected leads">
                    <option value="">Assign to…</option>
                    @foreach ($team as $member)<option value="{{ $member->id }}">{{ $member->name }} ({{ $member->roleLabel() }})</option>@endforeach
                    <option value="0">Nobody (unassign)</option>
                </select>
            @endif
            @if ($me->canDeleteLeads())
                <button wire:click="bulkDelete" wire:confirm="Delete the selected leads?" class="lp-btn !py-1.5 !text-xs bg-rose-50 text-rose-600 hover:bg-rose-100">Delete</button>
            @endif
            <button wire:click="$set('selected', [])" class="text-xs font-semibold text-[#5A6A85] hover:underline ml-auto">Clear selection</button>
        </div>
    @endif

    {{-- Phones: the leads as a list. A tap opens the lead in a sheet that slides up, with the tracking sheet's
         fields; each saves when it changes, like a cell (saveCell). Ticking leads for bulk changes stays on the sheet. --}}
    <div class="md:hidden"
         x-data="{
            cur: { id: null, extra: {} }, was: {}, open: false, saved: false, timer: null,
            show(lead) {
                this.cur = { ...lead };
                this.was = { ...lead };
                this.saved = false;
                this.open = true;
                this.$nextTick(() => { this.$refs.body.scrollTop = 0; this.$refs.close.focus({ preventScroll: true }); });
            },
            save(field, el) {
                const id = this.cur.id;
                const value = el.value;
                el.classList.add('ld-saving');
                this.$wire.saveCell(id, field, value).then((ok) => {
                    el.classList.remove('ld-saving');
                    if (this.cur.id !== id) return;
                    if (! ok) { this.cur[field] = this.was[field]; return; }
                    this.was[field] = value;
                    this.saved = true;
                    clearTimeout(this.timer);
                    this.timer = setTimeout(() => { this.saved = false; }, 1600);
                });
            },
            digits(plus) { return (this.cur.phone || '').replace(plus ? /[^+0-9]/g : /[^0-9]/g, ''); },
         }"
         x-effect="document.body.classList.toggle('app-lock', open)" @keydown.escape.window="open = false">
        <ul class="ld-rows" role="list">
            @forelse ($leads as $row)
                @php
                    $isNew = ! $row->first_viewed_at && $row->origin === 'form';
                    $due = $row->followupDue();
                    $legacy = [];
                    foreach (['lead_source', 'quality', 'sql_status'] as $field) {
                        if (filled($row->{$field}) && ! isset($dropdowns[$field][$row->{$field}])) {
                            $legacy[$field] = LeadDashboardLead::label($field, $row->{$field});
                        }
                    }
                    $payload = [
                        'id' => $row->id, 'title' => $row->displayName(), 'isNew' => $isNew, 'extra' => (object) $legacy,
                        'channel' => $row->channelLabel(), 'visitor' => $row->origin === 'form',
                        'lead_date' => (string) $row->lead_date?->format('Y-m-d'), 'followup1_date' => (string) $row->followup1_date?->format('Y-m-d'), 'followup2_date' => (string) $row->followup2_date?->format('Y-m-d'),
                        'owner_id' => (string) $row->owner_id, 'owner_name' => (string) ($row->owner?->name ?: $row->assigned_to),
                        'owner_text' => ! $row->owner_id ? (string) $row->assigned_to : '',
                        'owner_other' => $row->owner_id && ! $team->contains('id', $row->owner_id) && $row->owner ? $row->owner->name : '',
                        ...collect(['name', 'phone', 'email', 'lead_source', 'url_lead_source', 'comments', 'quality', 'sql_status', 'sales_comments', 'converted', 'followup_required', 'followup1_status', 'followup2_status'])
                            ->mapWithKeys(fn ($k) => [$k => (string) $row->getRawOriginal($k)])->all(),
                    ];
                    // Two tags at most, so none is cut short: a follow-up that is due, and how far the lead has got
                    $stage = match (true) {
                        filled($row->converted) => [['yes' => 'Converted', 'no' => 'Not converted', 'in_progress' => 'In progress', 'future_prospect' => 'Future prospect'][$row->converted] ?? LeadDashboardLead::label('converted', $row->converted), $tone($row->converted)],
                        filled($row->sql_status) => ['SQL ' . LeadDashboardLead::label('sql_status', $row->sql_status), $tone($row->sql_status)],
                        filled($row->quality) => ['MQL ' . LeadDashboardLead::label('quality', $row->quality), $tone($row->quality)],
                        default => null,
                    };
                    $tags = array_filter([
                        $due ? [$due->isToday() ? 'Follow-up today' : 'Follow-up overdue', $due->isToday() ? 'ld-v-wait' : 'ld-v-bad'] : null,
                        $stage,
                    ]);
                @endphp
                <li wire:key="card-{{ $row->id }}">
                    <button type="button" class="ld-row {{ $isNew ? 'ld-row-new' : '' }}" @click="show(@js($payload))">
                        <span class="ld-row-top">
                            <span class="ld-row-name">{{ $row->displayName() }}</span>
                            @if ($isNew)<span class="ld-new-tag">New</span>@endif
                            <span class="ld-row-date">{{ $row->lead_date ? $row->lead_date->format($row->lead_date->isCurrentYear() ? 'j M' : 'j M Y') : '' }}</span>
                        </span>
                        <span class="ld-row-sub">
                            <span class="truncate">{{ $row->phone ?: ($row->email ?: 'No phone or email') }}</span>
                            <span class="ld-row-channel">{{ $row->channelLabel() }}</span>
                        </span>
                        @if ($tags || $row->owner || filled($row->assigned_to))
                            <span class="ld-row-tags">
                                <span class="ld-row-chips">@foreach ($tags as [$text, $class])<span class="ld-chip {{ $class }}">{{ $text }}</span>@endforeach</span>
                                <span class="ld-row-owner">{{ $row->owner?->name ?: $row->assigned_to }}</span>
                            </span>
                        @endif
                    </button>
                </li>
            @empty
                <li class="px-4 py-14 text-center">
                    <p class="font-semibold">{{ $total ? 'No leads match these filters' : 'No leads yet' }}</p>
                    <p class="text-sm text-[var(--text-secondary)] mt-1">{{ $total ? 'Try clearing a filter.' : 'Leads from your landing pages appear here, or add your existing ones.' }}</p>
                </li>
            @endforelse
        </ul>

        <div class="app-backdrop" :class="{ 'is-open': open }" @click="open = false" aria-hidden="true"></div>
        <div class="app-sheet ld-edit" :class="{ 'is-open': open }" :inert="! open" role="dialog" aria-modal="true" :aria-label="cur.title || 'Lead'" wire:ignore>
            <div class="app-sheet-grip" x-sheet-drag="open = false"><span class="app-sheet-handle"></span></div>
            <div class="ld-edit-head">
                <div class="min-w-0 flex-1">
                    <h2 class="ld-edit-title"><span class="truncate" x-text="cur.title"></span><span class="ld-new-tag" x-show="cur.isNew" x-cloak>New</span></h2>
                    <p class="ld-edit-meta"><span x-text="cur.channel"></span><span class="ld-edit-saved" x-show="saved" x-cloak x-transition.opacity role="status">Saved</span></p>
                </div>
                <button type="button" class="ld-edit-close" x-ref="close" @click="open = false" aria-label="Close">
                    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-width="2" d="M6 6l12 12M18 6L6 18"/></svg>
                </button>
            </div>
            <div class="app-sheet-body" x-ref="body">
                <div class="ld-acts" x-show="cur.phone || cur.email">
                    <a class="ld-act" x-show="digits(true)" :href="'tel:' + digits(true)">
                        <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M3 5a2 2 0 012-2h3.28a1 1 0 01.948.684l1.498 4.493a1 1 0 01-.502 1.21l-2.257 1.13a11.042 11.042 0 005.516 5.516l1.13-2.257a1 1 0 011.21-.502l4.493 1.498a1 1 0 01.684.949V19a2 2 0 01-2 2h-1C9.716 21 3 14.284 3 6V5z"/></svg>Call
                    </a>
                    <a class="ld-act" x-show="digits(false).length > 7" :href="'https://wa.me/' + digits(false)" target="_blank" rel="noopener">
                        <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M8 12h.01M12 12h.01M16 12h.01M21 12c0 4.418-4.03 8-9 8a9.863 9.863 0 01-4.255-.949L3 20l1.395-3.72C3.512 15.042 3 13.574 3 12c0-4.418 4.03-8 9-8s9 3.582 9 8z"/></svg>WhatsApp
                    </a>
                    <a class="ld-act" x-show="cur.email" :href="'mailto:' + cur.email">
                        <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M3 8l7.89 5.26a2 2 0 002.22 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"/></svg>Email
                    </a>
                </div>

                <div class="ld-fields">
                    <label class="ld-f"><span>{{ $h['name'] }}</span><input type="text" x-model="cur.name" @change="save('name', $el)" class="lp-input" autocomplete="off"></label>
                    <label class="ld-f"><span>{{ $h['phone'] }}</span><input type="text" inputmode="tel" x-model="cur.phone" @change="save('phone', $el)" class="lp-input" autocomplete="off"></label>
                    <label class="ld-f"><span>{{ $h['email'] }}</span><input type="email" x-model="cur.email" @change="save('email', $el)" class="lp-input" autocomplete="off"></label>
                    <label class="ld-f"><span>{{ $h['comments'] }}</span><textarea rows="3" x-model="cur.comments" @change="save('comments', $el)" class="lp-input"></textarea></label>
                </div>

                <h3 class="ld-group">Sales</h3>
                <div class="ld-fields">
                    <div class="ld-f"><span id="ldp-owner">{{ $short($h['assigned_to']) }}</span>
                        @if ($canAssign)
                            <select x-model="cur.owner_id" @change="save('owner_id', $el)" class="lp-input" aria-labelledby="ldp-owner">
                                <option value="" x-text="cur.owner_text || 'Nobody yet'"></option>
                                <template x-if="cur.owner_other"><option :value="was.owner_id" x-text="cur.owner_other" selected></option></template>
                                @foreach ($team as $member)<option value="{{ $member->id }}">{{ $member->name }}</option>@endforeach
                            </select>
                        @else
                            <p class="ld-ro-field" x-text="cur.owner_name || 'Not assigned'"></p>
                        @endif
                    </div>
                    <div class="ld-f2">
                        @foreach (['quality', 'sql_status'] as $field)
                            <label class="ld-f"><span>{{ $h[$field] }}</span>
                                <select x-model="cur.{{ $field }}" @change="save('{{ $field }}', $el)" class="lp-input">
                                    <option value="">Not set</option>
                                    @foreach ($dropdowns[$field] as $k => $l)<option value="{{ $k }}">{{ $l }}</option>@endforeach
                                    <template x-if="cur.extra.{{ $field }}"><option :value="was.{{ $field }}" x-text="cur.extra.{{ $field }}" selected></option></template>
                                </select></label>
                        @endforeach
                    </div>
                    <div class="ld-f2">
                        @foreach (['converted', 'followup_required'] as $field)
                            <label class="ld-f"><span>{{ $short($h[$field]) }}</span>
                                <select x-model="cur.{{ $field }}" @change="save('{{ $field }}', $el)" class="lp-input">
                                    <option value="">Not set</option>
                                    @foreach ($dropdowns[$field] as $k => $l)<option value="{{ $k }}">{{ $l }}</option>@endforeach
                                </select></label>
                        @endforeach
                    </div>
                    <label class="ld-f"><span>{{ $h['sales_comments'] }}</span><textarea rows="3" x-model="cur.sales_comments" @change="save('sales_comments', $el)" class="lp-input"></textarea></label>
                </div>

                <h3 class="ld-group">Follow-ups</h3>
                <div class="ld-fields">
                    @foreach ([1, 2] as $n)
                        <div class="ld-f2">
                            <label class="ld-f"><span>{{ $h['followup' . $n . '_date'] }}</span><input type="date" x-model="cur.followup{{ $n }}_date" @change="save('followup{{ $n }}_date', $el)" class="lp-input"></label>
                            <label class="ld-f"><span>{{ $n === 1 ? '1st' : '2nd' }} follow-up status</span><input type="text" x-model="cur.followup{{ $n }}_status" @change="save('followup{{ $n }}_status', $el)" class="lp-input" autocomplete="off"></label>
                        </div>
                    @endforeach
                </div>

                <h3 class="ld-group">Where it came from</h3>
                <div class="ld-fields">
                    <div class="ld-f2">
                        <label class="ld-f"><span>{{ $h['lead_date'] }}</span><input type="date" x-model="cur.lead_date" @change="save('lead_date', $el)" class="lp-input"></label>
                        <label class="ld-f"><span>{{ $h['lead_source'] }}</span>
                            <select x-model="cur.lead_source" @change="save('lead_source', $el)" class="lp-input">
                                <option value="">Not set</option>
                                @foreach ($dropdowns['lead_source'] as $k => $l)<option value="{{ $k }}">{{ $l }}</option>@endforeach
                                <template x-if="cur.extra.lead_source"><option :value="was.lead_source" x-text="cur.extra.lead_source" selected></option></template>
                            </select></label>
                    </div>
                    <label class="ld-f"><span>{{ $urlSourceLabel }}</span><input type="text" x-model="cur.url_lead_source" @change="save('url_lead_source', $el)" class="lp-input" autocomplete="off"></label>
                    <button type="button" class="app-row" x-show="cur.visitor" @click="open = false; $wire.showVisitor(cur.id)">
                        <svg class="app-row-icon" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M9 20l-5.447-2.724A1 1 0 013 16.382V5.618a1 1 0 011.447-.894L9 7m0 13l6-3m-6 3V7m6 10l4.553 2.276A1 1 0 0021 18.382V7.618a1 1 0 00-.553-.894L15 4m0 13V4m0 0L9 7"/></svg>
                        <span class="flex-1 text-left">Visit details</span>
                        <svg class="app-row-chevron" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M9 6l6 6-6 6"/></svg>
                    </button>
                </div>
            </div>
        </div>
    </div>

    {{-- The sheet (tablets and up) --}}
    <div class="glass-card overflow-hidden max-md:!hidden"
         x-data="{
            save(el, id, field) {
                el.classList.add('ld-saving');
                this.$wire.saveCell(id, field, el.value).then((ok) => {
                    el.classList.remove('ld-saving');
                    if (ok) { el.classList.add('ld-saved'); setTimeout(() => el.classList.remove('ld-saved'), 900); return; }
                    if (el.tagName === 'SELECT') { const o = [...el.options].find((o) => o.defaultSelected); el.value = o ? o.value : ''; } else { el.value = el.defaultValue; }
                });
            },
         }">
        <div class="ld-wrap lp-scroll">
            <table class="ld-sheet w-full">
                <thead>
                    <tr>
                        <th class="ld-stick ld-stick-1" style="width: 38px; min-width: 38px"><span class="sr-only">Select</span></th>
                        <th class="ld-stick ld-stick-2" style="min-width: 138px">{{ $h['lead_date'] }}</th>
                        <th class="ld-stick ld-stick-3" style="min-width: 180px">{{ $h['name'] }}</th>
                        <th style="min-width: 140px">{{ $h['phone'] }}</th>
                        <th style="min-width: 200px">{{ $h['email'] }}</th>
                        <th style="min-width: 160px">{{ $h['lead_source'] }}</th>
                        <th style="min-width: 170px" title="The ?leadsource= tag of the landing page link, e.g. ChatGPT-Ads">{{ $urlSourceLabel }}</th>
                        <th style="min-width: 220px">{{ $h['comments'] }}</th>
                        <th style="min-width: 180px">{{ $h['assigned_to'] }}</th>
                        <th style="min-width: 150px">{{ $h['quality'] }}</th>
                        <th style="min-width: 150px">{{ $h['sql_status'] }}</th>
                        <th style="min-width: 230px">{{ $h['sales_comments'] }}</th>
                        <th style="min-width: 155px">{{ $h['converted'] }}</th>
                        <th style="min-width: 155px">{{ $h['followup_required'] }}</th>
                        <th style="min-width: 140px">{{ $h['followup1_date'] }}</th>
                        <th style="min-width: 180px">{{ $h['followup1_status'] }}</th>
                        <th style="min-width: 140px">{{ $h['followup2_date'] }}</th>
                        <th style="min-width: 180px">{{ $h['followup2_status'] }}</th>
                        <th style="min-width: 150px" title="Worked out from the landing page visit: ad click IDs, UTM tags, referrer">Channel</th>
                        <th style="min-width: 160px" title="Their device and the pages they opened before sending the form">Visitor</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($leads as $row)
                        @php
                            $isNew = ! $row->first_viewed_at && $row->origin === 'form';
                            $due = $row->followupDue();
                            $cell = fn (string $field) => 'x-on:change="save($el, ' . $row->id . ', \'' . $field . '\')"';
                        @endphp
                        <tr wire:key="row-{{ $row->id }}" class="{{ in_array((string) $row->id, $selected, true) ? 'ld-picked' : ($isNew ? 'ld-new' : '') }}">
                            <td class="ld-stick ld-stick-1 text-center"><input type="checkbox" wire:model.live="selected" value="{{ $row->id }}" class="rounded border-[#C9D3E3] text-[#5D87FF] focus:ring-[#5D87FF]/20" aria-label="Select {{ $row->displayName() }}"></td>
                            <td class="ld-stick ld-stick-2"><input type="date" value="{{ $row->lead_date?->format('Y-m-d') }}" {!! $cell('lead_date') !!} class="ld-cell" aria-label="{{ $h['lead_date'] }}"></td>
                            <td class="ld-stick ld-stick-3">
                                <div class="flex items-center gap-1">
                                    <input type="text" value="{{ $row->name }}" {!! $cell('name') !!} class="ld-cell font-semibold" aria-label="{{ $h['name'] }}">
                                    @if ($isNew)<span class="text-[10px] font-bold text-white bg-rose-500 rounded px-1.5 py-0.5 shrink-0">NEW</span>@endif
                                </div>
                            </td>
                            <td><input type="text" inputmode="tel" value="{{ $row->phone }}" {!! $cell('phone') !!} class="ld-cell" aria-label="{{ $h['phone'] }}"></td>
                            <td><input type="email" value="{{ $row->email }}" {!! $cell('email') !!} class="ld-cell" aria-label="{{ $h['email'] }}"></td>
                            <td>
                                <select {!! $cell('lead_source') !!} class="ld-cell" aria-label="{{ $h['lead_source'] }}">
                                    <option value=""></option>
                                    @foreach ($dropdowns['lead_source'] as $k => $l)<option value="{{ $k }}" @selected($row->lead_source === $k)>{{ $l }}</option>@endforeach
                                    @if (filled($row->lead_source) && ! isset($dropdowns['lead_source'][$row->lead_source]))<option value="{{ $row->lead_source }}" selected>{{ $row->lead_source }}</option>@endif
                                </select>
                            </td>
                            <td><input type="text" value="{{ $row->url_lead_source }}" {!! $cell('url_lead_source') !!} class="ld-cell" title="{{ $row->url_lead_source }}" aria-label="{{ $urlSourceLabel }}"></td>
                            <td><input type="text" value="{{ $row->comments }}" {!! $cell('comments') !!} class="ld-cell" title="{{ $row->comments }}" aria-label="{{ $h['comments'] }}"></td>
                            <td>
                                @if ($canAssign)
                                    <select {!! $cell('owner_id') !!} class="ld-cell" aria-label="{{ $h['assigned_to'] }}">
                                        @if (! $row->owner_id && filled($row->assigned_to))
                                            <option value="" selected>{{ $row->assigned_to }}</option>
                                        @else
                                            <option value=""></option>
                                        @endif
                                        {{-- Already given to someone not in the sales list (an owner): still shown --}}
                                        @if ($row->owner_id && ! $team->contains('id', $row->owner_id) && $row->owner)<option value="{{ $row->owner_id }}" selected>{{ $row->owner->name }}</option>@endif
                                        @foreach ($team as $member)<option value="{{ $member->id }}" @selected((int) $row->owner_id === (int) $member->id)>{{ $member->name }}</option>@endforeach
                                    </select>
                                @else
                                    <span class="ld-ro">{{ $row->owner?->name ?: $row->assigned_to }}</span>
                                @endif
                            </td>
                            @foreach (['quality', 'sql_status'] as $field)
                                <td>
                                    <select {!! $cell($field) !!} class="ld-cell {{ $tone($row->{$field}) }}" aria-label="{{ $h[$field] }}">
                                        <option value=""></option>
                                        @foreach ($dropdowns[$field] as $k => $l)<option value="{{ $k }}" @selected($row->{$field} === $k)>{{ $l }}</option>@endforeach
                                        @if (filled($row->{$field}) && ! isset($dropdowns[$field][$row->{$field}]))<option value="{{ $row->{$field} }}" selected>{{ LeadDashboardLead::label($field, $row->{$field}) }}</option>@endif
                                    </select>
                                </td>
                            @endforeach
                            <td><input type="text" value="{{ $row->sales_comments }}" {!! $cell('sales_comments') !!} class="ld-cell" title="{{ $row->sales_comments }}" aria-label="{{ $h['sales_comments'] }}"></td>
                            @foreach (['converted', 'followup_required'] as $field)
                                <td>
                                    <select {!! $cell($field) !!} class="ld-cell {{ $tone($row->{$field}) }}" aria-label="{{ $h[$field] }}">
                                        <option value=""></option>
                                        @foreach ($dropdowns[$field] as $k => $l)<option value="{{ $k }}" @selected($row->{$field} === $k)>{{ $l }}</option>@endforeach
                                    </select>
                                </td>
                            @endforeach
                            @foreach ([1, 2] as $n)
                                @php $date = $row->{'followup' . $n . '_date'}; $late = $date && blank($row->{'followup' . $n . '_status'}) && $due && $date->lte(today()); @endphp
                                <td><input type="date" value="{{ $date?->format('Y-m-d') }}" {!! $cell('followup' . $n . '_date') !!} class="ld-cell {{ $late ? ($date->isToday() ? 'ld-v-wait' : 'ld-v-bad') . ' font-semibold' : '' }}" aria-label="{{ $h['followup' . $n . '_date'] }}" @if ($late) title="{{ $date->isToday() ? 'Follow-up due today' : 'Follow-up overdue' }}" @endif></td>
                                <td><input type="text" value="{{ $row->{'followup' . $n . '_status'} }}" {!! $cell('followup' . $n . '_status') !!} class="ld-cell" title="{{ $row->{'followup' . $n . '_status'} }}" aria-label="{{ $n === 1 ? '1st' : '2nd' }} follow-up status"></td>
                            @endforeach
                            <td>
                                <span class="ld-ro" title="{{ collect([\App\Services\LeadDashboard\LeadChannel::HELP[$row->channel] ?? null, $row->utm_source ? 'utm_source: ' . $row->utm_source : null, $row->utm_campaign ? 'utm_campaign: ' . $row->utm_campaign : null, $row->landing_page_url, $row->form_name ? 'Form: ' . $row->form_name : null])->filter()->implode("\n") }}">
                                    <span class="inline-flex px-2 py-0.5 rounded-md text-[11px] font-bold border {{ $row->channelColour() }}">{{ $row->channelLabel() }}</span>
                                </span>
                            </td>
                            <td>
                                @if ($row->origin === 'form')
                                    <button type="button" wire:click="showVisitor({{ $row->id }})" class="ld-ro w-full text-left text-xs font-semibold text-[#5D87FF] hover:underline" title="See where they came from and the pages they opened">
                                        {{ \App\Services\LeadDashboard\LeadVisitor::summary($row) ?? 'Details' }} &rsaquo;
                                    </button>
                                @else
                                    <span class="ld-ro text-xs text-[#9AA9C1]">Added by hand</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="20" class="!px-6 !py-14 text-center">
                            <p class="font-semibold">{{ $total ? 'No leads match these filters' : 'No leads yet' }}</p>
                            <p class="text-sm text-[#7C8FAC] mt-1">{{ $total ? 'Try clearing a filter.' : 'Leads from your landing pages appear here, or add and import your existing ones.' }}</p>
                        </td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <div class="flex flex-col sm:flex-row items-center justify-between gap-3">
        <div class="flex items-center gap-2 text-xs text-[#7C8FAC]">
            Show
            <select wire:model.live="perPage" class="lp-input !w-auto !py-1 !text-xs"><option value="25">25</option><option value="50">50</option><option value="100">100</option><option value="200">200</option></select>
            per page
        </div>
        <div class="w-full sm:w-auto">{{ $leads->links() }}</div>
    </div>

    {{-- Phones: Add lead floats above the tabs --}}
    <button type="button" wire:click="$set('showAdd', true)" class="app-fab md:hidden">
        <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-width="2.4" d="M12 5v14m7-7H5"/></svg>Add lead
    </button>

    {{-- Add lead --}}
    @if ($showAdd)
        <div class="fixed inset-0 z-50 flex items-end sm:items-center justify-center bg-black/40 p-0 sm:p-4" wire:keydown.escape.window="$set('showAdd', false)">
            <form wire:submit="addLead" class="bg-white w-full sm:max-w-lg rounded-t-3xl sm:rounded-3xl p-6 max-h-[92vh] overflow-y-auto">
                <div class="flex items-center justify-between mb-5">
                    <h2 class="text-lg font-extrabold">Add a lead</h2>
                    <button type="button" wire:click="$set('showAdd', false)" class="text-[#7C8FAC] hover:text-[#2A3547] text-2xl leading-none">&times;</button>
                </div>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div><label class="lp-label">{{ $h['lead_date'] }}</label><input wire:model="form.lead_date" type="date" class="lp-input"></div>
                    <div><label class="lp-label">{{ $h['name'] }} *</label><input wire:model="form.name" type="text" class="lp-input">@error('form.name')<p class="text-xs text-rose-600 mt-1">{{ $message }}</p>@enderror</div>
                    <div><label class="lp-label">{{ $h['phone'] }}</label><input wire:model="form.phone" type="tel" class="lp-input">@error('form.phone')<p class="text-xs text-rose-600 mt-1">{{ $message }}</p>@enderror</div>
                    <div><label class="lp-label">{{ $h['email'] }}</label><input wire:model="form.email" type="email" class="lp-input">@error('form.email')<p class="text-xs text-rose-600 mt-1">{{ $message }}</p>@enderror</div>
                    <div><label class="lp-label">{{ $h['lead_source'] }}</label>
                        <select wire:model="form.lead_source" class="lp-input">@foreach (LeadDashboardLead::LEAD_SOURCES as $s)<option value="{{ $s }}">{{ $s }}</option>@endforeach</select></div>
                    @if ($canAssign)
                        <div><label class="lp-label">{{ $h['assigned_to'] }}</label>
                            <select wire:model="form.owner_id" class="lp-input"><option value="">Nobody yet</option>@foreach ($team as $member)<option value="{{ $member->id }}">{{ $member->name }}</option>@endforeach</select></div>
                    @endif
                    <div class="sm:col-span-2"><label class="lp-label">{{ $h['service_interest'] }}</label><input wire:model="form.service_interest" type="text" class="lp-input"></div>
                    <div class="sm:col-span-2"><label class="lp-label">{{ $h['comments'] }}</label><textarea wire:model="form.comments" rows="3" class="lp-input"></textarea></div>
                </div>
                <p class="text-xs text-[#7C8FAC] mt-3">The other columns (quality, SQL, follow-ups…) are filled in on the sheet.</p>
                <div class="flex justify-end gap-2 mt-5">
                    <button type="button" wire:click="$set('showAdd', false)" class="lp-btn lp-btn-light">Cancel</button>
                    <button type="submit" class="lp-btn lp-btn-primary" wire:loading.attr="disabled">Add lead</button>
                </div>
            </form>
        </div>
    @endif

    {{-- Visitor details: device, where they came from, the pages they opened before the form --}}
    @if ($visitor)
        @php
            $v = $visitor;
            $fmt = fn ($s) => $s === null ? null : ($s < 60 ? $s . ' sec' : ($s < 3600 ? floor($s / 60) . ' min ' . ($s % 60 ? $s % 60 . ' sec' : '') : floor($s / 3600) . ' h ' . floor($s % 3600 / 60) . ' min'));
            $facts = array_filter([
                ['Device', collect([$v['device'], $v['os'], $v['browser']])->filter()->implode(' · ') ?: null],
                ['Visits to the site', $v['visits']],
                ['Pages opened', $v['unique_pages'] ? $v['unique_pages'] . ($v['views'] > $v['unique_pages'] ? ' (' . $v['views'] . ' views)' : '') : null],
                ['First visit to enquiry', $v['took']],
                ['Time on the form\'s page', $fmt($v['on_page'])],
            ], fn ($f) => filled($f[1]));
            $source = array_filter([
                ['Channel', $visitorLead->channelLabel()],
                ['Came from', $visitorLead->referrer ? \App\Services\LeadDashboard\LeadVisitor::path($visitorLead->referrer) : null],
                ['Form', $visitorLead->form_name],
                ['Campaign', $visitorLead->utm_campaign],
                ['UTM source / medium', collect([$visitorLead->utm_source, $visitorLead->utm_medium])->filter()->implode(' / ') ?: null],
                ['Keyword', $visitorLead->utm_term],
                ['Ad click', $visitorLead->gclid ? 'Google Ads (gclid)' : ($visitorLead->fbclid ? 'Meta (fbclid)' : (array_key_first($visitorLead->extra['click_ids'] ?? []) ?: null))],
            ], fn ($f) => filled($f[1]));
            $more = array_filter([
                ['First visit', $v['first_seen']?->format('j M Y, g:i a')],
                ['Screen', $v['screen'] ? str_replace('x', ' × ', $v['screen']) : null],
                ['Language', $v['language']],
                ['Time zone', $v['timezone'] ? str_replace('_', ' ', $v['timezone']) : null],
                ['Sent', $visitorLead->created_at?->timezone(config('app.timezone'))->format('j M Y, g:i a')],
            ], fn ($f) => filled($f[1]));
        @endphp
        <div class="fixed inset-0 z-50 flex items-end sm:items-center justify-center bg-black/40 p-0 sm:p-4" wire:keydown.escape.window="$set('visitorId', null)" wire:click.self="$set('visitorId', null)">
            <div class="bg-white w-full sm:max-w-2xl rounded-t-3xl sm:rounded-3xl p-6 max-h-[92vh] overflow-y-auto" role="dialog" aria-label="Visitor details">
                <div class="flex items-start justify-between gap-4 mb-5">
                    <div class="min-w-0">
                        <p class="text-[11px] font-bold uppercase tracking-wider text-[#7C8FAC]">Visitor details</p>
                        <h2 class="text-lg font-extrabold truncate">{{ $visitorLead->displayName() }}</h2>
                    </div>
                    <button type="button" wire:click="$set('visitorId', null)" class="text-[#7C8FAC] hover:text-[#2A3547] text-2xl leading-none" aria-label="Close">&times;</button>
                </div>

                @if ($facts)
                    <dl class="grid grid-cols-2 sm:grid-cols-3 gap-3">
                        @foreach ($facts as [$label, $value])
                            <div class="rounded-2xl bg-[#F6F8FB] px-4 py-3 {{ $label === 'Device' ? 'col-span-2 sm:col-span-3' : '' }}">
                                <dt class="text-[11px] font-semibold text-[#7C8FAC]">{{ $label }}</dt>
                                <dd class="text-sm font-bold text-[#2A3547] mt-0.5">{{ $value }}</dd>
                            </div>
                        @endforeach
                    </dl>
                @endif

                @if ($v['previous'])
                    <div class="mt-5 rounded-2xl border border-[#DCE6FF] bg-[#F4F7FF] px-4 py-3">
                        <p class="text-[11px] font-bold uppercase tracking-wider text-[#5D87FF]">Last page before the form</p>
                        <p class="text-sm font-bold text-[#2A3547] mt-1">{{ $v['previous']['title'] ?: $v['previous']['path'] }}</p>
                        @if ($v['previous']['title'])<a href="{{ $v['previous']['url'] }}" target="_blank" rel="noopener noreferrer" class="text-xs text-[#5A6A85] hover:underline break-all">{{ $v['previous']['path'] }}</a>@endif
                    </div>
                @endif

                <h3 class="text-sm font-bold mt-6 mb-0.5">Pages they opened</h3>
                @if ($v['pages']->isNotEmpty())
                    @php $ordinal = fn (int $n) => $n . (in_array($n % 100, [11, 12, 13], true) ? 'th' : ([1 => 'st', 2 => 'nd', 3 => 'rd'][$n % 10] ?? 'th')); @endphp
                    <p class="text-xs text-[#7C8FAC] mb-3">
                        In the order they opened them:
                        {{ $v['views'] }} {{ str('page view')->plural($v['views']) }} of {{ $v['unique_pages'] }} {{ str('page')->plural($v['unique_pages']) }}{{ $v['days'] > 1 ? ', over ' . $v['days'] . ' days' : '' }}.
                        @if ($v['views'] > $v['unique_pages']) A page opened again shows again. @endif
                    </p>
                    <ol class="relative border-l-2 border-[#E8EEF7] ml-2 space-y-3">
                        @foreach ($v['pages'] as $i => $page)
                            @php $isForm = $loop->last; @endphp
                            <li class="pl-4 relative">
                                <span class="absolute -left-[7px] top-1.5 w-3 h-3 rounded-full ring-2 ring-white {{ $isForm ? 'bg-emerald-500' : 'bg-[#5D87FF]' }}"></span>
                                <div class="flex flex-wrap items-baseline justify-between gap-x-3">
                                    <p class="text-sm font-semibold text-[#2A3547] min-w-0">{{ $page['title'] ?: $page['path'] }}
                                        @if ($page['nth'] > 1)<span class="ml-1 text-[10px] font-bold uppercase tracking-wide text-[#5D87FF] bg-[#ECF2FF] rounded px-1.5 py-0.5" title="They had opened this page before">Opened again · {{ $ordinal($page['nth']) }} time</span>@endif
                                        @if ($isForm)<span class="ml-1 text-[10px] font-bold uppercase tracking-wide text-emerald-700 bg-emerald-50 rounded px-1.5 py-0.5">Form sent here</span>@endif
                                    </p>
                                    @if (count($page['times']) > 1)
                                        <span class="text-[11px] text-[#7C8FAC] whitespace-nowrap" title="{{ collect($page['times'])->map(fn ($t) => $t->format('j M, g:i a'))->implode(', ') }}">{{ count($page['times']) }} times · {{ $page['times'][0]->format('j M, g:i a') }} – {{ last($page['times'])->format($page['times'][0]->isSameDay(last($page['times'])) ? 'g:i a' : 'j M, g:i a') }}</span>
                                    @elseif ($page['at'])
                                        <span class="text-[11px] text-[#7C8FAC] whitespace-nowrap">{{ $page['at']->format('j M, g:i a') }}</span>
                                    @endif
                                </div>
                                @if ($page['title'])<a href="{{ $page['url'] }}" target="_blank" rel="noopener noreferrer" class="text-xs text-[#7C8FAC] hover:underline break-all">{{ $page['path'] }}</a>@endif
                            </li>
                        @endforeach
                    </ol>
                @elseif ($v['form_page'])
                    <p class="text-sm"><span class="text-[#7C8FAC]">Form sent on</span> <a href="{{ $v['form_page'] }}" target="_blank" rel="noopener noreferrer" class="font-semibold hover:underline break-all">{{ \App\Services\LeadDashboard\LeadVisitor::path($v['form_page']) }}</a></p>
                    <p class="text-xs text-[#7C8FAC] mt-1">The pages opened before the form are recorded for leads sent after the lead script's update.</p>
                @else
                    <p class="text-sm text-[#7C8FAC]">Not known for this lead.</p>
                @endif
                @if ($v['pages']->isNotEmpty())<p class="text-[11px] text-[#9AA9C1] mt-3">Only pages that have the lead script are listed.</p>@endif

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-6 mt-6">
                    @foreach (['Where they came from' => $source, 'More about the visit' => $more] as $heading => $list)
                        @if ($list)
                            <div>
                                <h3 class="text-sm font-bold mb-2">{{ $heading }}</h3>
                                <dl class="space-y-1.5">
                                    @foreach ($list as [$label, $value])
                                        <div class="flex justify-between gap-3 text-sm"><dt class="text-[#7C8FAC] shrink-0">{{ $label }}</dt><dd class="font-semibold text-[#2A3547] text-right break-all">{{ $value }}</dd></div>
                                    @endforeach
                                </dl>
                            </div>
                        @endif
                    @endforeach
                </div>
            </div>
        </div>
    @endif

    {{-- Import --}}
    @if ($showImport)
        <div class="fixed inset-0 z-50 flex items-end sm:items-center justify-center bg-black/40 p-0 sm:p-4" wire:keydown.escape.window="closeImport">
            <div class="bg-white w-full sm:max-w-lg rounded-t-3xl sm:rounded-3xl p-6 max-h-[92vh] overflow-y-auto">
                <div class="flex items-center justify-between mb-3">
                    <h2 class="text-lg font-extrabold">Import leads</h2>
                    <button type="button" wire:click="closeImport" class="text-[#7C8FAC] hover:text-[#2A3547] text-2xl leading-none">&times;</button>
                </div>
                @if ($importResult)
                    <div class="rounded-2xl bg-emerald-50 text-emerald-800 p-4 text-sm space-y-1">
                        <p class="font-bold">{{ $importResult['imported'] }} {{ str('lead')->plural($importResult['imported']) }} imported</p>
                        @if ($importResult['duplicates'])<p>{{ $importResult['duplicates'] }} already on the dashboard, skipped.</p>@endif
                        @if ($importResult['skipped'])<p>{{ $importResult['skipped'] }} empty rows (no name, phone or email) skipped.</p>@endif
                        @foreach (array_slice($importResult['errors'], 0, 5) as $error)<p class="text-rose-700">{{ $error }}</p>@endforeach
                    </div>
                    <div class="flex justify-end mt-5"><button wire:click="closeImport" class="lp-btn lp-btn-primary">Done</button></div>
                @else
                    <p class="text-sm text-[#5A6A85] mb-4">Upload your Leads Tracking Sheet (Excel .xlsx) or a CSV. Columns are matched by their headings: {{ implode(', ', array_unique(LeadDashboardLead::SHEET_COLUMNS)) }}. Importing the same file again does not create duplicates.</p>
                    <form wire:submit="import" class="space-y-4">
                        <input wire:model="file" type="file" accept=".xlsx,.csv,text/csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" class="block w-full text-sm file:mr-3 file:py-2 file:px-4 file:rounded-xl file:border-0 file:bg-[#ECF2FF] file:text-[#5D87FF] file:font-bold">
                        <div wire:loading wire:target="file" class="text-xs text-[#7C8FAC]">Uploading…</div>
                        @error('file')<p class="text-sm text-rose-600 font-semibold">{{ $message }}</p>@enderror
                        <div class="flex justify-end gap-2">
                            <button type="button" wire:click="closeImport" class="lp-btn lp-btn-light">Cancel</button>
                            <button type="submit" class="lp-btn lp-btn-primary" wire:loading.attr="disabled" wire:target="file,import">
                                <span wire:loading.remove wire:target="import">Import</span><span wire:loading wire:target="import">Importing…</span>
                            </button>
                        </div>
                    </form>
                @endif
            </div>
        </div>
    @endif
</div>
