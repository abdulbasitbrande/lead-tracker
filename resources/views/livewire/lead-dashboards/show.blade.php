<?php

use App\Models\LeadDashboard;
use App\Models\LeadDashboardActivity;
use App\Models\LeadDashboardLead;
use App\Models\LeadDashboardUser;
use App\Services\LeadDashboard\DashboardInput;
use App\Services\LeadDashboard\LandingPageChecker;
use App\Services\LeadDashboard\LeadHistory;
use App\Services\LeadDashboard\LeadImporter;
use App\Services\LeadDashboard\NewLeadNotifier;
use Illuminate\Validation\Rules\Password;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Volt\Component;
use Livewire\WithFileUploads;

/**
 * The team's page for one client lead dashboard. Settings, client logins (add, disable, reset password),
 * how to connect landing pages (intake URL, snippet, HTML form, webhook), import, recent leads.
 */
new #[Layout('layouts.admin')] class extends Component {
    use WithFileUploads;

    #[Locked]
    public int $dashboardId;

    public string $tab = 'connect';

    // Settings
    public string $name = '';
    /** Members (RMs) responsible for this client: they see it in their list (admins change it) */
    public array $memberIds = [];
    public string $landingPages = '';
    public string $notifyEmails = '';
    public string $currency = 'AED';
    public bool $restrict = false;

    // Script for an existing form: [['field' => 'your-name', 'as' => 'name'], …]
    public array $fields = [];
    public string $formSelector = '';
    public bool $fieldsSaved = true;

    // Connect: the dashboard's landing pages, each read on request (its forms, their fields, the script)
    public string $checkUrl = '';           // "Add a landing page"
    /** @var array<int, array> page index (in the dashboard's landing pages) => LandingPageChecker result */
    #[Locked]
    public array $checks = [];

    /** What the last "add fields" button changed in the list, shown above the list */
    public ?string $usedFields = null;

    // Logins
    public bool $showAddLogin = false;
    public string $loginName = '';
    public string $loginRole = 'owner';
    public string $loginUsername = '';
    public string $loginEmail = '';
    public string $loginPassword = '';

    public ?int $resetUserId = null;
    public string $resetPassword = '';

    /** Shown once: ['username' => …, 'password' => …] */
    public ?array $credentials = null;

    // Import
    public $file;
    public ?array $importResult = null;

    public function mount(int $leadDashboard): void
    {
        abort_unless(\App\Services\LeadDashboard\LeadDashboardAccess::canManage(auth()->user()), 403);
        $dashboard = $this->dashboard($leadDashboard);
        $this->dashboardId = $dashboard->id;
        $this->fillSettings($dashboard);
    }

    private function dashboard(?int $id = null): LeadDashboard
    {
        abort_unless(\App\Services\LeadDashboard\LeadDashboardAccess::canManage(auth()->user()), 403);

        // Admins: any dashboard of their organization; members (RMs): only the ones they are given
        return LeadDashboard::visibleTo(auth()->user())->findOrFail($id ?? $this->dashboardId);
    }

    private function fillSettings(LeadDashboard $dashboard): void
    {
        $this->name = $dashboard->name;
        $this->memberIds = $dashboard->members()->pluck('users.id')->map(fn ($id) => (string) $id)->all();
        $this->landingPages = implode("\n", $dashboard->landing_pages ?? []);
        $this->notifyEmails = implode(', ', $dashboard->notify_emails ?? []);
        $this->currency = $dashboard->currency;
        $this->restrict = $dashboard->restrict_to_landing_pages;
        $this->fields = $dashboard->field_map ?: LeadDashboard::DEFAULT_FIELD_MAP;
        $this->formSelector = (string) $dashboard->form_selector;
        $this->fieldsSaved = ! empty($dashboard->field_map);
    }

    /** The dashboard's landing pages, in the order of Settings */
    private function pages(): array
    {
        return array_values($this->dashboard()->landing_pages ?? []);
    }

    /** Read one landing page: its forms, their fields, whether the script is on it */
    public function checkPage(int $page): void
    {
        $url = $this->pages()[$page] ?? null;
        abort_unless($url, 404);
        if (! $this->checkLimit()) {
            return;
        }
        $this->checks[$page] = LandingPageChecker::check($this->dashboard(), $url);
        $this->usedFields = null;
    }

    /** Read every landing page (at most 10 at once) */
    public function checkAllPages(): void
    {
        foreach (array_slice($this->pages(), 0, 10, true) as $page => $url) {
            if (! $this->checkLimit()) {
                break;
            }
            $this->checks[$page] = LandingPageChecker::check($this->dashboard(), $url);
        }
        $this->usedFields = null;
    }

    /** At most 20 page reads a minute per person (each one fetches a page from the internet) */
    private function checkLimit(): bool
    {
        $key = 'lead-dashboard-check:' . auth()->id();
        if (\Illuminate\Support\Facades\RateLimiter::tooManyAttempts($key, 20)) {
            $this->addError('checkUrl', 'Too many checks in a row. Try again in a minute.');

            return false;
        }
        \Illuminate\Support\Facades\RateLimiter::hit($key, 60);

        return true;
    }

    /** Add a landing page to the dashboard (the same list as Settings) and read it */
    public function addPage(): void
    {
        $dashboard = $this->dashboard();
        $this->validate(['checkUrl' => 'required|string|max:2000'], [], ['checkUrl' => 'landing page address']);
        $url = DashboardInput::urls($this->checkUrl)[0] ?? null;
        if (! $url) {
            $this->addError('checkUrl', 'Enter a landing page link like https://offer.example.com/page.');

            return;
        }
        $pages = $this->pages();
        $page = array_search($url, $pages, true);
        if ($page === false) {
            if (count($pages) >= 25) {
                $this->addError('checkUrl', 'A dashboard can have up to 25 landing pages.');

                return;
            }
            $pages[] = $url;
            $dashboard->update(['landing_pages' => $pages]);
            $this->landingPages = implode("\n", $pages);
            LeadHistory::record($dashboard, null, 'updated', 'Landing page added: ' . $url);
            $page = count($pages) - 1;
        }
        $this->checkUrl = '';
        $this->checkPage($page);
    }

    /** Take a landing page off the dashboard (the same list as Settings) */
    public function removePage(int $page): void
    {
        // Admins only: members (RMs) do not delete or disable anything
        abort_unless(\App\Services\LeadDashboard\LeadDashboardAccess::seesAll(auth()->user()), 403);
        $dashboard = $this->dashboard();
        $pages = $this->pages();
        abort_unless(isset($pages[$page]), 404);
        $url = $pages[$page];
        unset($pages[$page]);
        $dashboard->update(['landing_pages' => array_values($pages)]);
        $this->landingPages = implode("\n", array_values($pages));
        LeadHistory::record($dashboard, null, 'updated', 'Landing page removed: ' . $url);
        // Results follow their page's new position
        $checks = [];
        foreach ($this->checks as $i => $result) {
            if ($i !== $page) {
                $checks[$i > $page ? $i - 1 : $i] = $result;
            }
        }
        $this->checks = $checks;
    }

    /** Put one checked form's fields into the list */
    public function useCheckedFields(int $page, int $form): void
    {
        $suggested = collect($this->checks[$page]['forms'] ?? [])->first(fn ($f) => in_array($form, $f['numbers'], true))['suggested'] ?? null;
        abort_unless($suggested, 404);
        $this->addToList($suggested);
    }

    /** Put the fields of every lead form on every checked page into the list */
    public function useAllCheckedFields(): void
    {
        $suggested = collect($this->checks)->filter(fn ($c) => $c['ok'] ?? false)->pluck('forms')->flatten(1)
            ->filter(fn ($f) => $f['lead_form'])->pluck('suggested')->flatten(1)->all();
        abort_unless($suggested, 404);
        $this->addToList($suggested);
    }

    /**
     * Add rows to the field list, skipping names already there. The untouched example list (nothing saved, nothing
     * changed yet) is replaced instead, so the first form's fields do not sit beside "name", "phone"…
     */
    private function addToList(array $suggested): void
    {
        $current = collect($this->fields)->filter(fn ($f) => trim((string) ($f['field'] ?? '')) !== '')->values();
        $example = ! $this->dashboard()->field_map && $current->all() === array_values(LeadDashboard::DEFAULT_FIELD_MAP);
        $rows = $example ? collect() : $current;
        $added = 0;
        foreach ($suggested as $row) {
            if (! $rows->contains(fn ($f) => $f['field'] === $row['field'])) {
                $rows->push($row);
                $added++;
            }
        }
        $this->fields = $rows->take(30)->values()->all();
        $this->resetErrorBag('fields');
        if ($added || $example) {
            $this->fieldsSaved = false;
        }

        $this->usedFields = $added === 0 && ! $example
            ? 'Those fields are already in the list.'
            : 'Added ' . $added . ' ' . str('field')->plural($added) . ' to the list' . ($example ? ' (in place of the example)' : '') . '. Check what each one saves as, then press Save fields.';
        // The list is further down the page: show it
        $this->js("document.getElementById('field-list')?.scrollIntoView({ behavior: 'smooth', block: 'start' })");
    }

    // --- Script for an existing form ---

    public function addField(): void
    {
        if (count($this->fields) < 30) {
            $this->fields[] = ['field' => '', 'as' => 'extra'];
        }
        $this->fieldsSaved = false;
    }

    public function removeField(int $index): void
    {
        unset($this->fields[$index]);
        $this->fields = array_values($this->fields);
        $this->fieldsSaved = false;
    }

    public function updatedFields(): void
    {
        $this->fieldsSaved = false;
    }

    public function updatedFormSelector(): void
    {
        $this->fieldsSaved = false;
    }

    public function saveFields(): void
    {
        $dashboard = $this->dashboard();
        // Rows left empty are dropped rather than refused
        $this->fields = array_values(array_filter(
            array_map(fn ($f) => ['field' => trim((string) ($f['field'] ?? '')), 'as' => (string) ($f['as'] ?? 'extra')], $this->fields),
            fn ($f) => $f['field'] !== ''
        ));
        $this->formSelector = trim($this->formSelector);
        $this->validate([
            'fields' => 'array|max:30',
            'fields.*.field' => ['required', 'string', 'max:120', 'distinct', 'regex:/^[^\s"\'<>`]+$/'],
            'fields.*.as' => ['required', \Illuminate\Validation\Rule::in(array_keys(LeadDashboard::FIELD_TARGETS))],
            'formSelector' => ['nullable', 'string', 'max:255', 'regex:/^[^<>`]*$/'],
        ], [
            'fields.*.field.distinct' => 'This field is listed twice.',
            'fields.*.field.regex' => 'Copy the field\'s name="…" value exactly (no spaces or quotes).',
        ], ['fields.*.field' => 'field name', 'formSelector' => 'form selector']);

        // A field named like an email saved as Phone (or the other way round) makes every lead fail: the intake
        // refuses a phone number as an email address, and the landing page shows no error
        foreach ($this->fields as $i => $f) {
            $name = strtolower($f['field']);
            $looksEmail = (bool) preg_match('/e-?mail/', $name);
            $looksPhone = (bool) preg_match('/phone|mobile|whatsapp|(^|[^a-z])tel([^a-z]|$)/', $name);
            if ($looksEmail && ! $looksPhone && $f['as'] !== 'email' && in_array($f['as'], ['phone', 'name', 'first_name', 'last_name'], true)) {
                $this->addError('fields.' . $i . '.as', '"' . $f['field'] . '" looks like the email field: choose Email.');
            } elseif ($looksPhone && ! $looksEmail && $f['as'] === 'email') {
                $this->addError('fields.' . $i . '.as', '"' . $f['field'] . '" looks like the phone field: choose Phone.');
            }
        }
        if ($this->getErrorBag()->isNotEmpty()) {
            return;
        }

        $targets = array_column($this->fields, 'as');
        if ($this->fields && ! array_intersect($targets, ['phone', 'email'])) {
            $this->addError('fields', 'Include the phone or email field: a lead needs one of them.');

            return;
        }

        $dashboard->update(['field_map' => $this->fields ?: null, 'form_selector' => $this->formSelector ?: null]);
        LeadHistory::record($dashboard, null, 'updated', 'Landing page form fields set: ' . (implode(', ', array_column($this->fields, 'field')) ?: 'none'));
        $this->fieldsSaved = true;
        $this->dispatch('swal:success', title: 'Fields saved', message: 'The script on the landing page picks this up within a minute. No change to the page is needed.');
    }

    public function saveSettings(): void
    {
        $dashboard = $this->dashboard();
        $this->validate([
            'name' => 'required|string|max:190',
            'landingPages' => 'nullable|string|max:10000',
            'notifyEmails' => 'nullable|string|max:2000',
            'currency' => 'required|string|size:3',
            'memberIds' => 'array',
        ]);
        // Admins choose who is responsible; members (RMs) cannot hand clients around
        $members = \App\Services\LeadDashboard\LeadDashboardAccess::seesAll(auth()->user()) ? $this->memberChoices()->pluck('id') : null;
        if ($members && collect($this->memberIds)->map(fn ($id) => (int) $id)->diff($members)->isNotEmpty()) {
            $this->addError('memberIds', 'Choose members from the list.');

            return;
        }
        $urls = DashboardInput::urls($this->landingPages);
        if (trim($this->landingPages) !== '' && ! $urls) {
            $this->addError('landingPages', 'Enter landing page links like https://offer.example.com, one per line.');

            return;
        }
        if ($this->restrict && ! $urls) {
            $this->addError('restrict', 'Add the landing page links first, or leads would be refused from every site.');

            return;
        }
        $dashboard->update([
            'name' => trim($this->name),
            'landing_pages' => $urls,
            'notify_emails' => DashboardInput::emails($this->notifyEmails),
            'currency' => strtoupper($this->currency),
            'restrict_to_landing_pages' => $this->restrict,
        ]);
        if ($members) {
            $dashboard->members()->sync(array_map('intval', $this->memberIds));
        }
        LeadHistory::record($dashboard, null, 'updated', 'Settings saved');
        // Page checks are kept by position in the landing page list, which may have changed
        $this->checks = [];
        $this->fillSettings($dashboard->fresh());
        $this->dispatch('swal:success', title: 'Saved', message: 'Dashboard settings updated.');
    }

    /** Deletes this dashboard for good, with its logins, leads, history and tasks */
    public function deleteDashboard()
    {
        // Admins only: members (RMs) work their clients but do not delete them
        abort_unless(\App\Services\LeadDashboard\LeadDashboardAccess::seesAll(auth()->user()), 403);
        $dashboard = $this->dashboard();
        $leads = $dashboard->leads()->count();
        \App\Services\LeadDashboard\LeadAudit::record('deleted', 'Deleted the dashboard with its ' . $leads . ' ' . str('lead')->plural($leads), $dashboard);
        $dashboard->deleteWithEverything();
        \Illuminate\Support\Facades\Log::info('Lead dashboard deleted', ['id' => $dashboard->id, 'name' => $dashboard->name, 'leads' => $leads, 'by' => auth()->id()]);
        session()->flash('success', $dashboard->name . ' deleted');
        $this->skipRender(); // the dashboard is gone; nothing to draw before the redirect

        return $this->redirectRoute('lead-dashboards.index', navigate: true);
    }

    public function toggleActive(): void
    {
        // Admins only: members (RMs) do not delete or disable anything
        abort_unless(\App\Services\LeadDashboard\LeadDashboardAccess::seesAll(auth()->user()), 403);
        $dashboard = $this->dashboard();
        $dashboard->update(['is_active' => ! $dashboard->is_active]);
        LeadHistory::record($dashboard, null, 'updated', $dashboard->is_active ? 'Dashboard enabled' : 'Dashboard disabled');
    }

    public function regenerateToken(): void
    {
        // Admins only: members (RMs) do not delete or disable anything
        abort_unless(\App\Services\LeadDashboard\LeadDashboardAccess::seesAll(auth()->user()), 403);
        $dashboard = $this->dashboard();
        $dashboard->update(['intake_token' => LeadDashboard::newToken()]);
        LeadHistory::record($dashboard, null, 'updated', 'Landing page connection key changed');
        $this->dispatch('swal:success', title: 'New key created', message: 'Update the snippet or form on every landing page; the old one no longer works.');
    }

    // --- Logins ---

    public function openAddLogin(): void
    {
        $this->reset('loginName', 'loginUsername', 'loginEmail', 'loginRole');
        $this->loginPassword = DashboardInput::password();
        $this->resetErrorBag();
        $this->showAddLogin = true;
    }

    public function addLogin(): void
    {
        $dashboard = $this->dashboard();
        $this->loginUsername = mb_strtolower(trim($this->loginUsername));
        $this->loginName = trim($this->loginName);
        $this->validate([
            'loginName' => 'nullable|string|max:190',
            'loginRole' => ['required', \Illuminate\Validation\Rule::in(array_keys(LeadDashboardUser::ROLES))],
            // Unique within this dashboard only: each dashboard has its own sign-in page
            'loginUsername' => ['required', 'string', 'min:3', 'max:60', 'regex:/^[a-z0-9._@\-]+$/',
                \Illuminate\Validation\Rule::unique('lead_dashboard_users', 'username')->where('lead_dashboard_id', $dashboard->id)],
            'loginEmail' => 'nullable|email|max:190',
            'loginPassword' => ['required', 'string', Password::min(8)],
        ], ['loginUsername.regex' => 'Use letters, numbers, dots, dashes or @ only (no spaces).', 'loginUsername.unique' => 'This dashboard already has a login with that username.'],
            ['loginName' => 'name', 'loginUsername' => 'username', 'loginEmail' => 'email', 'loginPassword' => 'password']);

        $user = LeadDashboardUser::create([
            'lead_dashboard_id' => $dashboard->id,
            'name' => $this->loginName ?: $dashboard->name,
            'role' => $this->loginRole,
            'username' => $this->loginUsername,
            'email' => $this->loginEmail ?: null,
            'password' => $this->loginPassword,
        ]);
        LeadHistory::record($dashboard, null, 'updated', 'Login ' . $user->username . ' added');
        $this->credentials = ['username' => $user->username, 'password' => $this->loginPassword];
        $this->reset('loginName', 'loginUsername', 'loginEmail', 'loginPassword', 'loginRole');
        $this->showAddLogin = false;
    }

    public function startReset(int $userId): void
    {
        $this->resetUserId = $this->login($userId)->id;
        $this->resetPassword = DashboardInput::password();
        $this->resetErrorBag();
    }

    public function savePassword(): void
    {
        $this->validate(['resetPassword' => ['required', 'string', Password::min(8)]], [], ['resetPassword' => 'password']);
        $user = $this->login((int) $this->resetUserId);
        $user->forceFill(['password' => $this->resetPassword, 'remember_token' => \Illuminate\Support\Str::random(60)])->save();
        LeadHistory::record($this->dashboard(), null, 'updated', 'Password reset for ' . $user->username);
        $this->credentials = ['username' => $user->username, 'password' => $this->resetPassword];
        $this->resetUserId = null;
        $this->resetPassword = '';
    }

    public function toggleLogin(int $userId): void
    {
        // Admins only: members (RMs) do not delete or disable anything
        abort_unless(\App\Services\LeadDashboard\LeadDashboardAccess::seesAll(auth()->user()), 403);
        $user = $this->login($userId);
        $user->update(['is_active' => ! $user->is_active]);
        LeadHistory::record($this->dashboard(), null, 'updated', 'Login ' . $user->username . ($user->is_active ? ' enabled' : ' disabled'));
    }

    public function deleteLogin(int $userId): void
    {
        // Admins only: members (RMs) do not delete or disable anything
        abort_unless(\App\Services\LeadDashboard\LeadDashboardAccess::seesAll(auth()->user()), 403);
        $user = $this->login($userId);
        $user->notifications()->delete();
        $user->delete();
        LeadHistory::record($this->dashboard(), null, 'deleted', 'Login ' . $user->username . ' removed');
    }

    private function login(int $userId): LeadDashboardUser
    {
        return LeadDashboardUser::where('lead_dashboard_id', $this->dashboard()->id)->findOrFail($userId);
    }

    // --- Import ---

    public function import(): void
    {
        $this->validate(['file' => 'required|file|max:' . (int) config('lead_dashboards.import_max_kb', 10240)]);
        if (! in_array(strtolower($this->file->getClientOriginalExtension()), ['xlsx', 'csv', 'txt'], true)) {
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
    }

    /** Admin-only test: posts a sample lead through the real intake, so the client sees it arrive */
    public function sendTestLead(): void
    {
        $dashboard = $this->dashboard();
        // Like a visit from the first landing page link: its address is Lead Source (URL), its ?leadsource= tag Lead Source Channel (else "Lead-Tracker-Test")
        $page = collect($dashboard->landing_pages ?? [])->first();
        $result = \App\Services\LeadDashboard\LeadIntake::submit($dashboard, [
            'name' => 'Test Lead ' . now()->format('H:i:s'),
            'email' => 'test+' . now()->timestamp . '@example.com',
            'phone' => '+971500000000',
            'service' => 'Test from Lead Tracker',
            'message' => 'This is a test lead sent from Lead Tracker by ' . auth()->user()->name . '. You can delete it.',
            'utm_source' => 'lead-tracker-test',
            'utm_campaign' => 'connection-test',
            'leadsource' => \App\Services\LeadDashboard\LeadIntake::urlLeadSource($page) ?? 'Lead-Tracker-Test',
            '_form' => 'Test lead from Lead Tracker',
        ], ['referer' => $page]);
        \App\Services\LeadDashboard\LeadAudit::record('created', 'Sent a test lead', $dashboard);
        $this->dispatch('swal:success', title: 'Test lead sent', message: $result['status'] === 'created' ? 'It is on the client dashboard now.' : 'Not saved (' . $result['status'] . ').');
    }

    /** Members (RMs) of this organization */
    private function memberChoices()
    {
        return \App\Models\User::where('org_id', auth()->user()->org_id)->role(\App\Services\LeadDashboard\LeadDashboardAccess::MEMBER_ROLE)->orderBy('name')->get(['id', 'name', 'email']);
    }

    public function with(): array
    {
        $dashboard = $this->dashboard();
        $leads = LeadDashboardLead::where('lead_dashboard_id', $dashboard->id);

        return [
            'dashboard' => $dashboard,
            // Members (RMs) see no delete, disable or remove buttons
            'canDelete' => \App\Services\LeadDashboard\LeadDashboardAccess::seesAll(auth()->user()),
            'logins' => $dashboard->users()->orderBy('name')->get(),
            'memberChoices' => $this->tab === 'settings' && \App\Services\LeadDashboard\LeadDashboardAccess::seesAll(auth()->user()) ? $this->memberChoices() : null,
            'recent' => (clone $leads)->latest('id')->take(10)->get(),
            'activities' => LeadDashboardActivity::where('lead_dashboard_id', $dashboard->id)->with('lead')->latest('id')->take(15)->get(),
            'counts' => [
                'total' => (clone $leads)->count(),
                'month' => (clone $leads)->where('lead_date', '>=', now()->startOfMonth()->toDateString())->count(),
                'won' => (clone $leads)->where('converted', 'yes')->count(),
                'unseen' => (clone $leads)->whereNull('first_viewed_at')->where('origin', 'form')->count(),
            ],
            'mailOn' => NewLeadNotifier::mailConfigured(),
        ];
    }
}; ?>

@php
    $input = 'w-full px-4 py-2.5 bg-white text-gray-900 border border-[var(--glass-border)] focus:border-blue-500 rounded-xl text-sm focus:ring-0';
    $label = 'block text-xs font-bold uppercase tracking-wider text-[var(--text-muted)] mb-1.5';
    $ajaxForm = strtr(file_get_contents(resource_path('lead-dashboard/ajax-form.html')), ['__INTAKE_URL__' => $dashboard->intakeUrl()]);
    $scriptTag = '<script src="' . $dashboard->snippetUrl() . '" async></script>';
    $snippet = '<script src="' . $dashboard->snippetUrl() . '" data-forms="all" async></script>';
    $firstPage = collect($dashboard->landing_pages ?? [])->first() ?: 'https://your-landing-page.com/thank-you';
    $htmlForm = '<form action="' . $dashboard->intakeUrl() . '" method="POST">' . "\n"
        . '  <input name="name" placeholder="Full name" required>' . "\n"
        . '  <input name="phone" type="tel" placeholder="Phone" required>' . "\n"
        . '  <input name="email" type="email" placeholder="Email">' . "\n"
        . '  <select name="service"><option>Service A</option><option>Service B</option></select>' . "\n"
        . '  <textarea name="message" placeholder="Message"></textarea>' . "\n"
        . '  <input type="text" name="_hp" style="display:none" tabindex="-1" autocomplete="off">' . "\n"
        . '  <input type="hidden" name="redirect_to" value="' . rtrim($firstPage, '/') . '/thank-you">' . "\n"
        . '  <button type="submit">Send</button>' . "\n"
        . '</form>';
    $curl = "curl -X POST '" . $dashboard->intakeUrl() . "' \\\n  -H 'Accept: application/json' -H 'Content-Type: application/json' \\\n  -d '{\"name\":\"Jane Doe\",\"phone\":\"+971501234567\",\"email\":\"jane@example.com\",\"service\":\"Implants\",\"utm_source\":\"google\",\"utm_campaign\":\"summer\",\"gclid\":\"abc\",\"landing_page_url\":\"" . $firstPage . "\"}'";
@endphp

<div class="p-4 sm:p-8 w-full">
    <a href="{{ route('lead-dashboards.index') }}" wire:navigate class="inline-flex items-center gap-1 text-sm font-semibold text-[var(--text-secondary)] hover:text-[var(--accent-color)] mb-4">
        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-width="2.5" d="M15 19l-7-7 7-7"/></svg>Lead dashboards
    </a>

    <div class="flex flex-col lg:flex-row justify-between items-start lg:items-center mb-6 gap-4">
        <div>
            <div class="flex items-center gap-3">
                <h1 class="text-3xl font-bold tracking-tight text-gray-900">{{ $dashboard->name }}</h1>
                <span class="px-2.5 py-1 rounded-lg text-[11px] font-bold border {{ $dashboard->is_active ? 'bg-emerald-50 text-emerald-700 border-emerald-200' : 'bg-gray-100 text-gray-500 border-gray-200' }}">{{ $dashboard->is_active ? 'Active' : 'Disabled' }}</span>
            </div>
            <p class="text-sm text-[var(--text-secondary)] mt-1">
                Created {{ $dashboard->created_at->format('d M Y') }}{{ $dashboard->creator ? ' by ' . $dashboard->creator->name : '' }}
            </p>
        </div>
        <div class="flex flex-wrap gap-2">
            <form method="POST" action="{{ route('lead-dashboards.open', $dashboard) }}" target="_blank">
                @csrf
                <button type="submit" class="px-4 py-2 rounded-xl bg-[var(--accent-color)] text-white text-sm font-bold">Open client dashboard ↗</button>
            </form>
            <button wire:click="sendTestLead" wire:confirm="Send a test lead to this dashboard? The client will see it (and get an alert)." @disabled(! $dashboard->is_active) class="px-4 py-2 rounded-xl border border-[var(--glass-border)] bg-white text-sm font-semibold hover:border-blue-400 disabled:opacity-50">Send test lead</button>
            @if ($canDelete)<button wire:click="toggleActive" wire:confirm="{{ $dashboard->is_active ? 'Disable this dashboard? The client cannot sign in and landing page leads are refused until you enable it.' : 'Enable this dashboard?' }}"
                class="px-4 py-2 rounded-xl border text-sm font-semibold {{ $dashboard->is_active ? 'border-rose-200 text-rose-600 bg-rose-50' : 'border-emerald-200 text-emerald-700 bg-emerald-50' }}">{{ $dashboard->is_active ? 'Disable' : 'Enable' }}</button>@endif
        </div>
    </div>

    <div class="grid grid-cols-2 lg:grid-cols-4 gap-4 mb-6">
        @foreach ([['Leads', $counts['total']], ['This month', $counts['month']], ['Converted', $counts['won']], ['Not opened by client', $counts['unseen']]] as [$l, $v])
            <div class="glass-card p-5"><p class="text-[11px] font-bold uppercase tracking-widest text-[var(--text-muted)]">{{ $l }}</p><p class="text-2xl font-bold mt-1 text-gray-900">{{ number_format($v) }}</p></div>
        @endforeach
    </div>

    @if ($credentials)
        <div class="glass-card p-5 mb-6 !border-emerald-300 bg-emerald-50/60" x-data>
            <div class="flex items-start justify-between gap-4">
                <div class="space-y-1 text-sm">
                    <p class="font-bold text-emerald-800">Send these to the client. The password is shown only now.</p>
                    <p>URL: <code class="font-mono">{{ $dashboard->loginUrl() }}</code></p>
                    <p>Username: <code class="font-mono font-bold">{{ $credentials['username'] }}</code></p>
                    <p>Password: <code class="font-mono font-bold">{{ $credentials['password'] }}</code></p>
                </div>
                <div class="flex flex-col gap-2 shrink-0">
                    @php
                        // Copy all / Download: the same text; the file is made in the browser, so the password never goes back to the server
                        $details = $dashboard->name . " lead dashboard\nDashboard URL: " . $dashboard->loginUrl() . "\nUsername: " . $credentials['username'] . "\nPassword: " . $credentials['password'] . "\n";
                    @endphp
                    <button x-on:click="navigator.clipboard.writeText(@js($details)); $el.textContent = 'Copied'" class="px-3 py-1.5 rounded-lg bg-white border text-xs font-semibold">Copy all</button>
                    <button x-on:click="const link = document.createElement('a'); link.href = URL.createObjectURL(new Blob([@js($details)], { type: 'text/plain' })); link.download = @js(\Illuminate\Support\Str::slug($dashboard->name) . '-' . $credentials['username'] . '-login.txt'); link.click(); setTimeout(() => URL.revokeObjectURL(link.href), 1000)" class="px-3 py-1.5 rounded-lg bg-white border text-xs font-semibold">Download</button>
                    <button wire:click="$set('credentials', null)" class="px-3 py-1.5 rounded-lg text-xs font-semibold text-gray-600">Hide</button>
                </div>
            </div>
        </div>
    @endif

    {{-- The strip scrolls sideways on phones; the 1px overlap sits on the inner row so it adds no vertical scrollbar --}}
    <div class="mb-6 border-b border-[var(--glass-border)]"><div class="flex gap-1 overflow-x-auto overflow-y-hidden -mb-px [scrollbar-width:none] [&::-webkit-scrollbar]:hidden" role="tablist" aria-label="Dashboard sections">
        @foreach (['connect' => 'Connect landing pages', 'logins' => 'Client logins', 'settings' => 'Settings', 'import' => 'Import', 'leads' => 'Recent leads', 'activity' => 'Activity'] as $key => $title)
            <button wire:click="$set('tab', '{{ $key }}')" role="tab" aria-selected="{{ $tab === $key ? 'true' : 'false' }}" class="px-4 py-2.5 text-sm font-semibold whitespace-nowrap border-b-2 transition {{ $tab === $key ? 'border-[var(--accent-color)] text-[var(--accent-color)]' : 'border-transparent text-[var(--text-secondary)] hover:text-gray-900' }}">{{ $title }}</button>
        @endforeach
    </div></div>

    @if ($tab === 'connect')
        <div class="space-y-6 max-w-4xl" x-data="{ copy(text, el) { navigator.clipboard.writeText(text); const t = el.textContent; el.textContent = 'Copied'; setTimeout(() => el.textContent = t, 1500) } }">
            {{-- Recommended: keep the landing page's own form; list its fields here --}}
            <div class="glass-card p-6 !border-[var(--accent-color)]">
                <div class="flex flex-wrap items-center gap-2">
                    <h2 class="font-bold text-gray-900">Use the landing page's own form</h2>
                    <span class="px-2 py-0.5 rounded-md text-[10px] font-bold uppercase tracking-wider bg-[var(--accent-color)] text-white">Recommended</span>
                </div>
                <p class="text-sm text-[var(--text-secondary)] mt-1">No new form needed. List the fields of the form that is already on the page, add one script line, and every time someone submits that form a copy of these fields comes to this dashboard. The form keeps working exactly as before (its own emails, thank-you page and so on).</p>

                {{-- 1. The landing pages: each one read on request, its forms and their fields --}}
                @php
                    $pages = array_values($dashboard->landing_pages ?? []);
                    // The untouched example list (nothing saved, nothing changed) is not a real list: no form counts as in it
                    $isExample = ! $dashboard->field_map && array_values($fields) === array_values(LeadDashboard::DEFAULT_FIELD_MAP);
                    $listed = $isExample ? collect() : collect($fields)->map(fn ($f) => trim((string) ($f['field'] ?? '')))->filter()->values();
                    $multiPage = count($pages) > 1;
                    // Every form found on the checked pages, and whether the list as it is now (saved or not) covers it
                    $found = [];
                    foreach ($checks as $p => $c) {
                        foreach (($c['ok'] ?? false) ? $c['forms'] : [] as $f) {
                            $names = array_column($f['fields'], 'name');
                            $covered = $listed->intersect($names)->isNotEmpty();
                            if (! $f['lead_form'] && ! $covered) {
                                continue;
                            }
                            $found[] = ['page' => $p, 'number' => $f['number'], 'names' => $names, 'covered' => $covered,
                                'missing' => collect($f['suggested'])->pluck('field')->diff($listed)->count(),
                                'name' => ($multiPage ? 'Page ' . ($p + 1) . ' · ' : '') . implode(' / ', $f['labels'] ?? ['Form ' . $f['number']])];
                        }
                    }
                    $uncovered = collect($found)->where('covered', false)->count();
                    $incomplete = collect($found)->where('covered', true)->where('missing', '>', 0)->count();
                    $usedBy = fn (string $field) => collect($found)->filter(fn ($f) => in_array($field, $f['names'], true))->pluck('name')->unique()->values();
                @endphp
                <div class="mt-5">
                    <div class="flex flex-wrap items-end justify-between gap-2">
                        <div>
                            <p class="text-sm font-semibold text-gray-900">1. Your landing pages</p>
                            <p class="text-xs text-[var(--text-muted)] mt-0.5">Check each page to see its forms and their fields. One field list (step 2) covers every page and every form on them.</p>
                        </div>
                        @if (count($pages) > 1)
                            <button type="button" wire:click="checkAllPages" wire:loading.attr="disabled" wire:target="checkAllPages,checkPage,addPage"
                                class="px-4 py-2 rounded-xl border border-[var(--accent-color)] text-[var(--accent-color)] text-xs font-bold hover:bg-[var(--accent-color)] hover:text-white whitespace-nowrap">
                                <span wire:loading.remove wire:target="checkAllPages">Check all pages</span><span wire:loading wire:target="checkAllPages">Checking…</span>
                            </button>
                        @endif
                    </div>

                    <div class="mt-3 rounded-2xl border border-[var(--glass-border)] divide-y divide-[var(--glass-border)] bg-white">
                        @forelse ($pages as $p => $url)
                            @php $c = $checks[$p] ?? null; @endphp
                            <div wire:key="page-{{ $p }}-{{ md5($url) }}" class="p-4">
                                <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
                                    <span class="text-[11px] font-bold uppercase tracking-wider text-[var(--text-muted)]">Page {{ $p + 1 }}</span>
                                    <a href="{{ $url }}" target="_blank" rel="noopener" class="font-mono text-sm text-gray-900 hover:text-[var(--accent-color)] truncate min-w-0 flex-1">{{ $url }}</a>
                                    @if (! $c)
                                        <span class="text-xs font-semibold text-[var(--text-muted)]">Not checked</span>
                                    @elseif (! $c['ok'])
                                        <span class="text-xs font-bold text-rose-700 bg-rose-50 rounded-md px-2 py-0.5">Could not read it</span>
                                    @else
                                        <span class="text-xs font-bold rounded-md px-2 py-0.5 {{ $c['snippet'] === 'installed' ? 'text-emerald-700 bg-emerald-50' : 'text-amber-800 bg-amber-50' }}">{{ $c['snippet'] === 'installed' ? 'Script on the page' : 'Script not found' }}</span>
                                    @endif
                                    <button type="button" wire:click="checkPage({{ $p }})" wire:loading.attr="disabled" wire:target="checkPage({{ $p }})"
                                        class="px-3 py-1.5 rounded-lg border border-[var(--glass-border)] text-xs font-semibold text-gray-700 hover:border-[var(--accent-color)] hover:text-[var(--accent-color)] whitespace-nowrap">
                                        <span wire:loading.remove wire:target="checkPage({{ $p }})">{{ $c ? 'Check again' : 'Check page' }}</span><span wire:loading wire:target="checkPage({{ $p }})">Checking…</span>
                                    </button>
                                    @if ($canDelete)<button type="button" wire:click="removePage({{ $p }})" wire:confirm="Remove {{ $url }} from this dashboard's landing pages? Its leads stay." title="Remove this landing page" aria-label="Remove this landing page"
                                        class="w-8 h-8 rounded-lg border border-[var(--glass-border)] text-gray-400 hover:text-rose-600 hover:border-rose-200 flex items-center justify-center">
                                        <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
                                    </button>@endif
                                </div>

                                @if ($c)
                                    <div class="mt-3 space-y-2 text-sm">
                                        @if (! $c['ok'])
                                            <p class="rounded-xl bg-rose-50 text-rose-700 px-3 py-2 text-xs font-semibold">{{ $c['error'] }}</p>
                                        @else
                                            @if ($c['snippet'] !== 'installed')
                                                <p class="rounded-xl px-3 py-2 text-xs font-semibold {{ $c['snippet'] === 'other_key' ? 'bg-rose-50 text-rose-700' : 'bg-amber-50 text-amber-800' }}">
                                                    {{ $c['snippet'] === 'other_key' ? 'This page has a lead script with a different key (another dashboard, or the key was changed). Replace it with the line in step 3.' : 'The script line (step 3) is not in this page\'s HTML yet. Added through Google Tag Manager, it will not show here.' }}
                                                </p>
                                            @endif
                                            @forelse ($c['forms'] as $form)
                                                @php
                                                    $names = array_column($form['fields'], 'name');
                                                    $covered = $listed->intersect($names)->isNotEmpty();
                                                    $missing = collect($form['suggested'])->pluck('field')->diff($listed)->values();
                                                    $label = implode(' / ', $form['labels'] ?? ['Form ' . $form['number']]);
                                                @endphp
                                                <div class="rounded-xl border border-[var(--glass-border)] overflow-hidden" wire:key="page-{{ $p }}-form-{{ $form['number'] }}">
                                                    <div class="flex flex-wrap items-center justify-between gap-2 px-3 py-2 bg-black/[0.015]">
                                                        <span>
                                                            <span class="font-semibold text-gray-900">{{ $label }}</span>
                                                            <span class="text-xs text-[var(--text-muted)]">· {{ count($names) }} {{ str('field')->plural(count($names)) }}{{ count($form['numbers']) > 1 ? ' · on the page ' . count($form['numbers']) . ' times' : '' }}</span>
                                                        </span>
                                                        @if ($covered && $missing->isNotEmpty())
                                                            <span class="flex flex-wrap items-center gap-2">
                                                                <span class="text-xs font-bold text-amber-800 bg-amber-50 rounded-md px-2 py-0.5" title="{{ $missing->implode(', ') }}">Its leads come here, but {{ $missing->count() }} {{ str('field')->plural($missing->count()) }} {{ $missing->count() === 1 ? 'is' : 'are' }} not in the list</span>
                                                                <button type="button" wire:click="useCheckedFields({{ $p }}, {{ $form['number'] }})" class="px-3 py-1 rounded-lg bg-[var(--accent-color)] text-white text-xs font-bold hover:opacity-90">Add the rest</button>
                                                            </span>
                                                        @elseif ($covered)
                                                            <span class="text-xs font-bold text-emerald-700 bg-emerald-50 rounded-md px-2 py-0.5">✓ In the field list: its leads come here</span>
                                                        @elseif ($form['lead_form'])
                                                            <span class="flex items-center gap-2">
                                                                <span class="text-xs font-bold text-amber-800 bg-amber-50 rounded-md px-2 py-0.5">Not in the field list yet</span>
                                                                <button type="button" wire:click="useCheckedFields({{ $p }}, {{ $form['number'] }})" class="px-3 py-1 rounded-lg bg-[var(--accent-color)] text-white text-xs font-bold hover:opacity-90">Add its fields</button>
                                                            </span>
                                                        @else
                                                            <span class="text-xs font-semibold text-[var(--text-muted)]">No phone or email field: not a lead form</span>
                                                        @endif
                                                    </div>
                                                    <div class="flex flex-wrap gap-1.5 px-3 py-2">
                                                        @foreach ($form['fields'] as $f)
                                                            <span class="inline-flex items-center gap-1 rounded-md border px-2 py-0.5 text-xs {{ $listed->contains($f['name']) ? 'border-emerald-200 bg-emerald-50/60' : 'border-[var(--glass-border)]' }}" title="{{ $f['type'] }}{{ $f['label'] ? ' · ' . $f['label'] : '' }}">
                                                                <code class="font-mono text-gray-900">{{ $f['name'] }}</code>
                                                                <span class="text-[var(--text-muted)]">→ {{ $f['suggest'] ? LeadDashboard::FIELD_TARGETS[$f['suggest']] : 'not needed' }}</span>
                                                            </span>
                                                        @endforeach
                                                    </div>
                                                </div>
                                            @empty
                                                <p class="rounded-xl bg-amber-50 text-amber-800 px-3 py-2 text-xs">No forms in this page's HTML. Forms a page builds with JavaScript after loading cannot be read here: add their field names to step 2 by hand (right-click the field → Inspect).</p>
                                            @endforelse
                                        @endif
                                    </div>
                                @endif
                            </div>
                        @empty
                            <p class="p-4 text-sm text-[var(--text-muted)]">No landing pages yet. Add the first one below.</p>
                        @endforelse
                    </div>

                    <form wire:submit="addPage" class="flex flex-col sm:flex-row gap-2 mt-3">
                        <input wire:model="checkUrl" type="text" inputmode="url" placeholder="Add a landing page: https://offer.example.com/page" aria-label="Add a landing page" class="{{ $input }} font-mono flex-1">
                        <button type="submit" class="px-5 py-2.5 rounded-xl border border-[var(--glass-border)] bg-white text-sm font-bold text-gray-800 hover:border-[var(--accent-color)] hover:text-[var(--accent-color)] whitespace-nowrap" wire:loading.attr="disabled" wire:target="addPage">
                            <span wire:loading.remove wire:target="addPage">+ Add and check</span><span wire:loading wire:target="addPage">Checking…</span>
                        </button>
                    </form>
                    @error('checkUrl')<p class="text-xs text-rose-600 mt-1">{{ $message }}</p>@enderror

                    @if ($uncovered || $incomplete)
                        <div class="mt-3 flex flex-wrap items-center justify-between gap-3 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3">
                            <p class="text-sm text-amber-900">
                                @if ($uncovered)<strong>{{ $uncovered }} {{ str('form')->plural($uncovered) }}</strong> found {{ $uncovered === 1 ? 'is' : 'are' }} not in the field list yet, so {{ $uncovered === 1 ? 'its' : 'their' }} leads would not come here.@endif
                                @if ($incomplete){{ $uncovered ? ' ' : '' }}<strong>{{ $incomplete }} {{ str('form')->plural($incomplete) }}</strong> {{ $incomplete === 1 ? 'has' : 'have' }} fields not in the list: those answers would not be kept.@endif
                            </p>
                            <button type="button" wire:click="useAllCheckedFields" class="px-4 py-2 rounded-xl bg-[var(--accent-color)] text-white text-sm font-bold hover:opacity-90 whitespace-nowrap">Add the fields of every form</button>
                        </div>
                    @elseif ($found)
                        <p class="mt-3 rounded-xl bg-emerald-50 text-emerald-800 px-4 py-3 text-sm font-semibold">✓ Every form found is in the field list.{{ $fieldsSaved ? '' : ' Press Save fields below to start using it.' }}</p>
                    @endif
                    <p class="text-[11px] text-[var(--text-muted)] mt-2">Each lead is marked with the form it came from (the names above, e.g. <em>Popup</em>), shown on the lead and in Reports. To choose a form's name, add <code>data-lead-form="Footer form"</code> to its <code>&lt;form&gt;</code>.</p>
                </div>

                {{-- 2. One field list for every page and form --}}
                <div class="mt-6" id="field-list" style="scroll-margin-top: 1.5rem">
                    <p class="text-sm font-semibold text-gray-900">2. The fields to send <span class="font-normal text-[var(--text-muted)]">(one list for every page and form)</span></p>
                    <p class="text-xs text-[var(--text-muted)] mt-0.5">Field name = the <code>name="…"</code> of the input on the page. Forms with different names for the same thing are fine: list both (<code>full_name</code> → Name and <code>your-name</code> → Name). Each form sends only the fields it has.</p>
                    @if ($usedFields)
                        <p class="mt-2 text-xs font-semibold text-emerald-700" role="status">✓ {{ $usedFields }}</p>
                    @elseif ($isExample)
                        <p class="mt-2 text-xs font-semibold text-amber-700">This is only an example. Check your landing pages above and add their forms' fields, or type the field names yourself.</p>
                    @endif

                    <div class="mt-3 space-y-2">
                        <div class="hidden sm:grid grid-cols-[1fr_1fr_auto] gap-2 px-1 text-[11px] font-semibold uppercase tracking-wider text-[var(--text-muted)]">
                            <span>Field name on the form</span><span>Saves as</span><span class="w-9"></span>
                        </div>
                        @foreach ($fields as $i => $row)
                            @php $rowName = $isExample ? '' : trim((string) ($row['field'] ?? '')); $rowForms = $rowName !== '' ? $usedBy($rowName) : collect(); @endphp
                            <div wire:key="field-{{ $i }}" class="grid grid-cols-[1fr_auto] sm:grid-cols-[1fr_1fr_auto] gap-2 items-start">
                                <div class="col-span-2 sm:col-span-1">
                                    <input wire:model.blur="fields.{{ $i }}.field" type="text" placeholder="e.g. your-name or form_fields[name]" aria-label="Field name on the form" class="{{ $input }} font-mono">
                                    @error('fields.' . $i . '.field')<p class="text-xs text-rose-600 mt-1">{{ $message }}</p>@enderror
                                    @if ($rowForms->isNotEmpty())
                                        <p class="text-[11px] text-[var(--text-muted)] mt-1 px-1">On: {{ $rowForms->implode(', ') }}</p>
                                    @elseif ($found && $rowName !== '')
                                        <p class="text-[11px] text-amber-700 mt-1 px-1">Not on any checked page</p>
                                    @endif
                                </div>
                                <div>
                                    <select wire:model.live="fields.{{ $i }}.as" aria-label="Saves as" class="{{ $input }} @error('fields.' . $i . '.as') !border-rose-400 @enderror">
                                        @foreach (LeadDashboard::FIELD_TARGETS as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach
                                    </select>
                                    @error('fields.' . $i . '.as')<p class="text-xs text-rose-600 mt-1">{{ $message }}</p>@enderror
                                </div>
                                <button type="button" wire:click="removeField({{ $i }})" class="w-9 h-[42px] rounded-xl border border-[var(--glass-border)] text-gray-400 hover:text-rose-600 hover:border-rose-200 flex items-center justify-center" title="Remove this field" aria-label="Remove this field">
                                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
                                </button>
                            </div>
                        @endforeach
                        @error('fields')<p class="text-xs text-rose-600">{{ $message }}</p>@enderror
                    </div>

                    <div class="flex flex-wrap items-center gap-3 mt-3">
                        <button type="button" wire:click="addField" class="px-4 py-2 rounded-xl border border-dashed border-[var(--glass-border)] text-sm font-semibold text-[var(--text-secondary)] hover:border-[var(--accent-color)] hover:text-[var(--accent-color)]">+ Add field</button>
                    </div>

                    <details class="mt-3 text-sm" @if ($formSelector) open @endif>
                        <summary class="cursor-pointer text-xs font-semibold text-[var(--text-secondary)]">Only send some of the forms? (advanced)</summary>
                        <div class="mt-2">
                            <input wire:model.blur="formSelector" type="text" placeholder="e.g. #contact-form, #modal form" class="{{ $input }} font-mono sm:max-w-sm">
                            <p class="text-xs text-[var(--text-muted)] mt-1">Usually leave this empty: every form that has a field from the list is sent (search and newsletter boxes without these fields are ignored). Fill it in only to send just the forms matching this CSS selector; list every lead form, separated by commas.</p>
                            @error('formSelector')<p class="text-xs text-rose-600 mt-1">{{ $message }}</p>@enderror
                        </div>
                    </details>

                    <div class="flex items-center gap-3 mt-4">
                        <button type="button" wire:click="saveFields" class="px-5 py-2.5 rounded-xl bg-[var(--accent-color)] text-white text-sm font-bold hover:opacity-90">Save fields</button>
                        @if ($fieldsSaved)
                            <span class="text-xs font-semibold text-emerald-600">Saved. The script uses these fields on every page.</span>
                        @else
                            <span class="text-xs font-semibold text-amber-600">Not saved yet</span>
                        @endif
                    </div>
                </div>

                <div class="mt-6">
                    <p class="text-sm font-semibold text-gray-900">3. Add this one line to every landing page</p>
                    <p class="text-xs text-[var(--text-muted)] mt-0.5">Before <code>&lt;/body&gt;</code>, or in Google Tag Manager as a Custom HTML tag. Once only: field changes above reach the page by themselves.</p>
                    <div class="relative mt-2">
                        <pre class="bg-gray-900 text-gray-100 text-xs rounded-xl p-4 pr-20 overflow-x-auto"><code>{{ $scriptTag }}</code></pre>
                        <button x-on:click="copy(@js($scriptTag), $el)" class="absolute top-2 right-2 px-2.5 py-1 rounded-lg bg-white/10 text-white text-xs font-semibold hover:bg-white/20">Copy</button>
                    </div>
                    <p class="text-xs text-[var(--text-muted)] mt-2">It also sends the visitor's UTM tags, gclid / fbclid (remembered for 90 days), the landing page and the referrer. Test it: submit the form on the page, then check Recent leads here.</p>
                </div>
            </div>

            <div class="glass-card p-6">
                <div class="flex flex-wrap items-center gap-2">
                    <h2 class="font-bold text-gray-900">Or: a new form that sends with AJAX</h2>
                </div>
                <p class="text-sm text-[var(--text-secondary)] mt-1">Paste this where the form should appear. When the visitor presses Send, the details go to this dashboard in the background (no page reload): the form shows a thank-you or error message in place and clears itself. It also sends the visitor's UTM tags and gclid / fbclid (remembered for 90 days), the landing page and the referrer. Rename the placeholders or add fields freely; field names are flexible (name / full_name, phone / mobile / whatsapp, email, service / interested_in, message / comments) and any extra field is kept on the lead. Keep the hidden <code>_hp</code> field: it catches spam bots.</p>
                <div class="relative mt-3">
                    <pre class="bg-gray-900 text-gray-100 text-xs rounded-xl p-4 pr-20 overflow-x-auto max-h-[28rem]"><code>{{ $ajaxForm }}</code></pre>
                    <button x-on:click="copy(@js($ajaxForm), $el)" class="absolute top-2 right-2 px-2.5 py-1 rounded-lg bg-white/10 text-white text-xs font-semibold hover:bg-white/20">Copy</button>
                </div>
                <p class="text-xs text-[var(--text-muted)] mt-3">Already have a form you want to keep? Point your own JavaScript at <code class="break-all">{{ $dashboard->intakeUrl() }}</code> with <code>fetch(url, { method: 'POST', headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' }, body: JSON.stringify(fields) })</code>. The answer is JSON: <code>{ "ok": true }</code>, or <code>{ "ok": false, "message": "…" }</code> to show the visitor.</p>
            </div>

            <details class="glass-card overflow-hidden group">
                <summary class="p-5 cursor-pointer select-none font-semibold text-gray-900 flex items-center justify-between">
                    Other ways to connect
                    <span class="text-xs font-medium text-[var(--text-muted)]">snippet without a field list, plain HTML form, webhook</span>
                </summary>
            <div class="p-5 border-t border-[var(--glass-border)]">
                <h3 class="font-bold text-gray-900">Snippet without a field list</h3>
                <p class="text-sm text-[var(--text-secondary)] mt-1">Only while no field list is saved above (with one, the same script sends just those fields). Paste before <code>&lt;/body&gt;</code> (or in Google Tag Manager as a Custom HTML tag). Every form on the page is sent here with its UTM tags, gclid / fbclid, landing page and referrer. To send only some forms, use <code>data-forms="form.lead-form"</code> or add <code>data-lead-dashboard</code> to those forms and drop <code>data-forms</code>. Page builders with their own form handling (Elementor, Webflow): add <code>data-mode="passive"</code> so the form still works as before and a copy comes here.</p>
                <div class="relative mt-3">
                    <pre class="bg-gray-900 text-gray-100 text-xs rounded-xl p-4 pr-20 overflow-x-auto"><code>{{ $snippet }}</code></pre>
                    <button x-on:click="copy(@js($snippet), $el)" class="absolute top-2 right-2 px-2.5 py-1 rounded-lg bg-white/10 text-white text-xs font-semibold hover:bg-white/20">Copy</button>
                </div>
            </div>

            <div class="p-5 border-t border-[var(--glass-border)]">
                <h3 class="font-bold text-gray-900">Plain HTML form (no JavaScript, the page reloads)</h3>
                <p class="text-sm text-[var(--text-secondary)] mt-1">Point the form's action at the intake URL. Field names are flexible (name / full_name, phone / mobile / whatsapp, email, service / interested_in, message / comments). Keep the hidden <code>_hp</code> field empty: it catches bots. <code>redirect_to</code> must be on one of the landing page domains; without it the visitor sees a thank-you page.</p>
                <div class="relative mt-3">
                    <pre class="bg-gray-900 text-gray-100 text-xs rounded-xl p-4 pr-20 overflow-x-auto"><code>{{ $htmlForm }}</code></pre>
                    <button x-on:click="copy(@js($htmlForm), $el)" class="absolute top-2 right-2 px-2.5 py-1 rounded-lg bg-white/10 text-white text-xs font-semibold hover:bg-white/20">Copy</button>
                </div>
            </div>

            <div class="p-5 border-t border-[var(--glass-border)]">
                <h3 class="font-bold text-gray-900">Webhook (Zapier, Make, Unbounce, WordPress plugins, server code)</h3>
                <p class="text-sm text-[var(--text-secondary)] mt-1">POST form fields or JSON to the intake URL. Send <code>Accept: application/json</code> to get a JSON answer.</p>
                <div class="flex items-center gap-2 mt-3">
                    <code class="flex-1 bg-gray-100 rounded-xl px-4 py-2.5 text-xs font-mono break-all">{{ $dashboard->intakeUrl() }}</code>
                    <button x-on:click="copy(@js($dashboard->intakeUrl()), $el)" class="px-3 py-2 rounded-xl border text-xs font-semibold">Copy</button>
                </div>
                <div class="relative mt-3">
                    <pre class="bg-gray-900 text-gray-100 text-xs rounded-xl p-4 pr-20 overflow-x-auto"><code>{{ $curl }}</code></pre>
                    <button x-on:click="copy(@js($curl), $el)" class="absolute top-2 right-2 px-2.5 py-1 rounded-lg bg-white/10 text-white text-xs font-semibold hover:bg-white/20">Copy</button>
                </div>
            </div>

            </details>

            <div class="glass-card p-6">
                <h2 class="font-bold text-gray-900">Security</h2>
                <ul class="text-sm text-[var(--text-secondary)] mt-2 space-y-1 list-disc pl-5">
                    <li>The key in the URL only allows adding leads to this dashboard. Max {{ (int) config('lead_dashboards.rate_limit_per_minute', 20) }} posts a minute per visitor; the same submission twice within {{ (int) config('lead_dashboards.dedupe_minutes', 30) }} minutes is saved once.</li>
                    <li>{{ $dashboard->restrict_to_landing_pages ? 'Only leads from the landing page domains are accepted (Settings).' : 'Leads are accepted from any website. To accept only the landing page domains, turn it on in Settings (webhooks without an Origin then need landing_page_url).' }}</li>
                    <li>New-lead alerts: always in the client dashboard (pop-up, no reload); {{ $mailOn ? 'and by email to logins with an email address and the extra addresses in Settings.' : 'email is off because no real mailer is configured (MAIL_MAILER in .env).' }}</li>
                </ul>
                @if ($canDelete)<button wire:click="regenerateToken" wire:confirm="Create a new key? The current snippet, forms and webhooks stop working until you update them." class="mt-4 px-4 py-2 rounded-xl border border-rose-200 text-rose-600 bg-rose-50 text-sm font-semibold">Change connection key</button>@endif
            </div>
        </div>
    @endif

    @if ($tab === 'logins')
        <div class="glass-card max-w-4xl">
            <div class="flex items-center justify-between p-5 border-b border-[var(--glass-border)]">
                <div>
                    <h2 class="font-bold text-gray-900">Client logins</h2>
                    <p class="text-xs text-[var(--text-muted)]">Each signs in at {{ $dashboard->loginUrl() }}</p>
                </div>
                <button wire:click="openAddLogin" class="px-4 py-2 rounded-xl bg-[var(--accent-color)] text-white text-sm font-bold">Add login</button>
            </div>
            @if ($showAddLogin)
                <form wire:submit="addLogin" class="p-5 border-b border-[var(--glass-border)] bg-blue-50/30 grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div><label class="{{ $label }}">Name <span class="normal-case font-medium">(optional)</span></label><input wire:model="loginName" placeholder="{{ $dashboard->name }}" class="{{ $input }}">@error('loginName')<p class="text-xs text-rose-600 mt-1">{{ $message }}</p>@enderror</div>
                    <div class="sm:col-span-2"><label class="{{ $label }}">Role</label>
                        <select wire:model="loginRole" class="{{ $input }}">@foreach (LeadDashboardUser::ROLES as $key => [$roleLabel, $what])<option value="{{ $key }}">{{ $roleLabel }}: {{ $what }}</option>@endforeach</select>
                        <p class="text-xs text-[var(--text-muted)] mt-1">The client's Owner can add the rest of their team themselves (Team page on their dashboard).</p></div>
                    <div><label class="{{ $label }}">Email (new-lead alerts)</label><input wire:model="loginEmail" type="email" class="{{ $input }}">@error('loginEmail')<p class="text-xs text-rose-600 mt-1">{{ $message }}</p>@enderror</div>
                    <div><label class="{{ $label }}">Username *</label><input wire:model="loginUsername" autocapitalize="none" autocomplete="off" class="{{ $input }} font-mono">@error('loginUsername')<p class="text-xs text-rose-600 mt-1">{{ $message }}</p>@enderror</div>
                    <div><label class="{{ $label }}">Password *</label><input wire:model="loginPassword" autocomplete="off" class="{{ $input }} font-mono">@error('loginPassword')<p class="text-xs text-rose-600 mt-1">{{ $message }}</p>@enderror</div>
                    <div class="sm:col-span-2 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                        <p class="text-xs text-[var(--text-muted)]">The login works only after you press <b>Add login</b>; the details to send the client are shown then.</p>
                        <div class="flex justify-end gap-2 shrink-0">
                            <button type="button" wire:click="$set('showAddLogin', false)" class="px-4 py-2 rounded-xl border text-sm font-semibold">Cancel</button>
                            <button type="submit" wire:loading.attr="disabled" wire:target="addLogin" class="px-4 py-2 rounded-xl bg-[var(--accent-color)] text-white text-sm font-bold">Add login</button>
                        </div>
                    </div>
                    @if ($errors->hasAny(['loginName', 'loginUsername', 'loginEmail', 'loginPassword']))
                        <p class="sm:col-span-2 rounded-xl bg-rose-50 border border-rose-200 text-rose-700 text-sm font-semibold px-4 py-2.5" role="alert">Not saved yet: {{ $errors->first('loginUsername') ?: ($errors->first('loginPassword') ?: ($errors->first('loginEmail') ?: $errors->first('loginName'))) }}</p>
                    @endif
                </form>
            @endif
            <div class="divide-y divide-[var(--glass-border)]">
                @forelse ($logins as $login)
                    <div class="p-5" wire:key="login-{{ $login->id }}">
                        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                            <div class="{{ $login->is_active ? '' : 'opacity-60' }}">
                                <p class="font-semibold text-gray-900">{{ $login->name }} <code class="ml-1 text-xs font-mono text-[var(--text-muted)]">{{ $login->username }}</code>
                                    <span class="ml-1 text-[10px] font-bold uppercase text-[var(--accent-color)] bg-[var(--accent-light)] rounded px-1.5 py-0.5">{{ $login->roleLabel() }}</span>
                                    @unless ($login->is_active)<span class="ml-1 text-[10px] font-bold uppercase text-gray-500 bg-gray-100 rounded px-1.5 py-0.5">Disabled</span>@endunless</p>
                                <p class="text-xs text-[var(--text-muted)]">{{ $login->email ?: 'No email' }} · {{ $login->last_login_at ? 'last signed in ' . $login->last_login_at->diffForHumans() : 'never signed in' }}</p>
                            </div>
                            <div class="flex items-center gap-3 text-xs font-semibold">
                                <button wire:click="startReset({{ $login->id }})" class="text-[var(--accent-color)] hover:underline">Reset password</button>
                                @if ($canDelete)<button wire:click="toggleLogin({{ $login->id }})" class="{{ $login->is_active ? 'text-amber-600' : 'text-emerald-600' }} hover:underline">{{ $login->is_active ? 'Disable' : 'Enable' }}</button>@endif
                                @if ($canDelete)<button wire:click="deleteLogin({{ $login->id }})" wire:confirm="Remove the login {{ $login->username }}?" class="text-rose-600 hover:underline">Remove</button>@endif
                            </div>
                        </div>
                        @if ($resetUserId === $login->id)
                            <form wire:submit="savePassword" class="mt-3 flex flex-col sm:flex-row gap-2">
                                <input wire:model="resetPassword" class="{{ $input }} font-mono sm:max-w-xs" aria-label="New password">
                                <button type="submit" class="px-4 py-2 rounded-xl bg-[var(--accent-color)] text-white text-sm font-bold">Set password</button>
                                <button type="button" wire:click="$set('resetUserId', null)" class="px-4 py-2 rounded-xl border text-sm font-semibold">Cancel</button>
                            </form>
                            @error('resetPassword')<p class="text-xs text-rose-600 mt-1">{{ $message }}</p>@enderror
                        @endif
                    </div>
                @empty
                    <p class="p-8 text-center text-sm text-[var(--text-muted)]">No logins. Add one so the client can sign in.</p>
                @endforelse
            </div>
        </div>
    @endif

    @if ($tab === 'settings')
        <form wire:submit="saveSettings" class="glass-card p-6 max-w-3xl space-y-5">
            <div><label class="{{ $label }}">Dashboard / client name</label><input wire:model="name" class="{{ $input }}">@error('name')<p class="text-xs text-rose-600 mt-1">{{ $message }}</p>@enderror</div>
            @if ($memberChoices !== null)
                <div><label class="{{ $label }}">Responsible members (RMs)</label>
                    <div class="rounded-xl border border-[var(--glass-border)] max-h-48 overflow-y-auto divide-y divide-[var(--glass-border)] bg-white">
                        @forelse ($memberChoices as $m)
                            <label class="flex items-center gap-3 px-4 py-2.5 cursor-pointer hover:bg-black/5" wire:key="rm-{{ $m->id }}">
                                <input type="checkbox" wire:model="memberIds" value="{{ $m->id }}">
                                <span class="text-sm text-gray-900">{{ $m->name }}</span>
                                <span class="text-xs text-[var(--text-muted)]">{{ $m->email }}</span>
                            </label>
                        @empty
                            <p class="px-4 py-3 text-sm text-[var(--text-muted)]">No members yet. Add them on the <a href="{{ route('lead-dashboards.users') }}" wire:navigate class="text-[var(--accent-color)] hover:underline">Users</a> page.</p>
                        @endforelse
                    </div>
                    <p class="text-xs text-[var(--text-muted)] mt-1">They see this client in their list. Admins see every client.</p>
                    @error('memberIds')<p class="text-xs text-rose-600 mt-1">{{ $message }}</p>@enderror</div>
            @endif
            <div><label class="{{ $label }}">Landing page links</label>
                <textarea wire:model="landingPages" rows="4" class="{{ $input }} font-mono"></textarea>
                <p class="text-xs text-[var(--text-muted)] mt-1">One per line.</p>
                @error('landingPages')<p class="text-xs text-rose-600 mt-1">{{ $message }}</p>@enderror</div>
            <label class="flex items-start gap-2">
                <input wire:model="restrict" type="checkbox" class="mt-1 rounded border-gray-300 text-[var(--accent-color)] focus:ring-0">
                <span class="text-sm">Only accept leads from the landing page domains (and their subdomains)<span class="block text-xs text-[var(--text-muted)]">Checked against the browser's Origin / Referer. Server-to-server webhooks must then send landing_page_url.</span></span>
            </label>
            @error('restrict')<p class="text-xs text-rose-600">{{ $message }}</p>@enderror
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div><label class="{{ $label }}">Also email new leads to</label><input wire:model="notifyEmails" class="{{ $input }}" placeholder="sales@client.com"></div>
                <div><label class="{{ $label }}">Currency</label>
                    <select wire:model="currency" class="{{ $input }}">@foreach (['AED', 'SAR', 'QAR', 'KWD', 'BHD', 'OMR', 'USD', 'EUR', 'GBP', 'INR', 'PKR'] as $c)<option value="{{ $c }}">{{ $c }}</option>@endforeach</select></div>
            </div>
            <div class="flex justify-end"><button type="submit" class="px-5 py-2.5 rounded-xl bg-[var(--accent-color)] text-white text-sm font-bold">Save settings</button></div>
        </form>

        @if (\App\Services\LeadDashboard\LeadDashboardAccess::seesAll(auth()->user()))
        <div class="glass-card p-6 max-w-3xl mt-6 !border-rose-200">
            <h2 class="font-bold text-gray-900">Delete this dashboard</h2>
            <p class="text-sm text-[var(--text-secondary)] mt-1">Removes it for good with its {{ $counts['total'] }} {{ str('lead')->plural($counts['total']) }}, {{ $logins->count() }} client {{ str('login')->plural($logins->count()) }}, history and tasks. The landing page script stops sending leads. To pause it instead, use Disable at the top. Export the leads first if you need them (Recent leads tab).</p>
            <button wire:click="deleteDashboard"
                wire:confirm.prompt="Delete {{ $dashboard->name }} for good? Its {{ $counts['total'] }} {{ str('lead')->plural($counts['total']) }}, client logins, history and tasks cannot be recovered.\n\nType DELETE to confirm|DELETE"
                class="mt-4 px-4 py-2 rounded-xl border border-rose-200 text-rose-600 bg-rose-50 text-sm font-semibold hover:bg-rose-100">Delete dashboard</button>
        </div>
        @endif
    @endif

    @if ($tab === 'import')
        <div class="glass-card p-6 max-w-3xl">
            <h2 class="font-bold text-gray-900">Import the client's existing leads</h2>
            <p class="text-sm text-[var(--text-secondary)] mt-1">Upload their Leads Tracking Sheet (.xlsx) or a CSV. Columns are matched by heading (Date, Name, Phone, Email ID, Lead Source, Interested in (Service Type), Any Other Comments, Assigned To (Sales Person), Leads Quality (MQL), SQL, Status or Comments from Sales, Converted (Yes No), Followup Required, 1st Followup Date, Status, 2nd Followup Date, Status). Empty template rows are skipped; importing the same file twice does not duplicate.</p>
            @if ($importResult)
                <div class="mt-4 rounded-xl bg-emerald-50 text-emerald-800 p-4 text-sm">
                    <p class="font-bold">{{ $importResult['imported'] }} imported · {{ $importResult['duplicates'] }} already there · {{ $importResult['skipped'] }} empty rows skipped</p>
                    @foreach (array_slice($importResult['errors'], 0, 5) as $e)<p class="text-rose-700">{{ $e }}</p>@endforeach
                </div>
            @endif
            <form wire:submit="import" class="mt-4 flex flex-col sm:flex-row gap-3 sm:items-center">
                <input wire:model="file" type="file" accept=".xlsx,.csv" class="text-sm">
                <button type="submit" wire:loading.attr="disabled" wire:target="file,import" class="px-5 py-2.5 rounded-xl bg-[var(--accent-color)] text-white text-sm font-bold">
                    <span wire:loading.remove wire:target="import">Import</span><span wire:loading wire:target="import">Importing…</span>
                </button>
            </form>
            @error('file')<p class="text-sm text-rose-600 mt-2">{{ $message }}</p>@enderror
        </div>
    @endif

    @if ($tab === 'leads')
        <div class="glass-card">
            <div class="flex items-center justify-between p-5 border-b border-[var(--glass-border)]">
                <h2 class="font-bold text-gray-900">Latest leads</h2>
                <div class="flex gap-3 text-xs font-semibold">
                    <a href="{{ route('lead-dashboards.export', [$dashboard->id, 'xlsx']) }}" class="text-[var(--accent-color)] hover:underline">Export Excel</a>
                    <a href="{{ route('lead-dashboards.export', [$dashboard->id, 'docx']) }}" class="text-[var(--accent-color)] hover:underline">Export Word</a>
                    <a href="{{ route('lead-dashboards.export', [$dashboard->id, 'csv']) }}" class="text-[var(--accent-color)] hover:underline">Export CSV</a>
                </div>
            </div>
            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead><tr class="border-b border-[var(--glass-border)] text-xs uppercase tracking-wider text-[var(--text-muted)]">
                        <th class="px-5 py-3">Date</th><th class="px-5 py-3">Lead</th><th class="px-5 py-3">Channel / source</th><th class="px-5 py-3">Leads Quality (MQL)</th><th class="px-5 py-3">SQL</th><th class="px-5 py-3">Converted</th>
                    </tr></thead>
                    <tbody class="divide-y divide-[var(--glass-border)]">
                        @forelse ($recent as $lead)
                            <tr>
                                <td class="px-5 py-3 whitespace-nowrap text-[var(--text-secondary)]">{{ $lead->lead_date?->format('d M Y') }}</td>
                                <td class="px-5 py-3"><span class="font-semibold text-gray-900">{{ $lead->displayName() }}</span><span class="block text-xs text-[var(--text-muted)]">{{ collect([$lead->phone, $lead->email])->filter()->implode(' · ') }}</span></td>
                                <td class="px-5 py-3 text-[var(--text-secondary)]"><span class="inline-flex px-2 py-0.5 rounded-md text-[11px] font-bold border {{ $lead->channelColour() }}">{{ $lead->channelLabel() }}</span> <span class="text-xs">{{ collect([$lead->channelDetail(), $lead->lead_source, $lead->url_lead_source])->filter()->implode(' · ') }}</span></td>
                                <td class="px-5 py-3">{{ LeadDashboardLead::label('quality', $lead->quality) ?: '–' }}</td>
                                <td class="px-5 py-3">{{ LeadDashboardLead::label('sql_status', $lead->sql_status) ?: '–' }}</td>
                                <td class="px-5 py-3">{{ LeadDashboardLead::label('converted', $lead->converted) ?: '–' }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="px-5 py-10 text-center text-[var(--text-muted)]">No leads yet. Use “Send test lead” to check the connection.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    @endif

    @if ($tab === 'activity')
        <div class="glass-card divide-y divide-[var(--glass-border)] max-w-4xl">
            @forelse ($activities as $activity)
                <div class="px-5 py-3 text-sm">
                    <p>@if ($activity->lead)<b>{{ $activity->lead->displayName() }}</b> · @endif{{ $activity->description }}</p>
                    <p class="text-xs text-[var(--text-muted)]">{{ $activity->actor_name ?: 'System' }} ({{ $activity->actor_type }}) · {{ $activity->created_at->format('d M Y, H:i') }}</p>
                </div>
            @empty
                <p class="p-8 text-center text-sm text-[var(--text-muted)]">Nothing yet.</p>
            @endforelse
        </div>
    @endif
</div>
