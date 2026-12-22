<?php

namespace Tests\Feature;

use App\Models\LeadDashboard;
use App\Models\LeadDashboardActivity;
use App\Models\LeadDashboardAudit;
use App\Models\LeadDashboardLead;
use App\Models\LeadDashboardTask;
use App\Models\LeadDashboardUser;
use App\Models\Organization;
use App\Models\User;
use App\Notifications\LeadDashboard\TeamAlert;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Livewire\Volt\Volt;
use Tests\TestCase;

/**
 * Buttons and filters the other test files do not press: on the team's pages (suggested passwords, the connection
 * key, removing a login, currency and "only these landing pages", activity filters) and on a client's dashboard
 * (the lead list's extra filters, sorting and page size, panels that open and close, the bell, email alerts).
 */
class LeadDashboardMoreActionsTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $admin;

    private LeadDashboard $dashboard;

    private LeadDashboardUser $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutDefer();
        Http::preventStrayRequests();
        Volt::mount([resource_path('views/livewire')]);

        $this->org = Organization::create(['name' => 'Brande', 'slug' => 'brande']);
        $this->admin = User::create(['name' => 'Maya Manager', 'email' => 'maya@brande.test', 'password' => 'secret-pass', 'org_id' => $this->org->id]);
        $this->admin->assignRole('Lead Dashboard Manager');
        $this->dashboard = LeadDashboard::create(['org_id' => $this->org->id, 'name' => 'Al Noor Clinic', 'landing_pages' => ['https://offer.alnoor.ae/implants']]);
        $this->owner = LeadDashboardUser::create(['lead_dashboard_id' => $this->dashboard->id, 'name' => 'Dr Noor', 'username' => 'alnoor', 'email' => 'noor@alnoor.ae', 'role' => 'owner', 'password' => 'secret-pass-1']);
    }

    private function lead(array $attributes = []): LeadDashboardLead
    {
        return LeadDashboardLead::create(['lead_dashboard_id' => $this->dashboard->id, 'lead_date' => today(), 'name' => 'Lead ' . uniqid(), 'phone' => '+971500000001', ...$attributes]);
    }

    private function asClient(?LeadDashboardUser $login = null): void
    {
        $this->actingAs($login ?? $this->owner, 'lead_dashboard');
    }

    // ---------------------------------------------------------------- the team's pages

    public function test_new_dashboard_form_suggests_passwords_and_keeps_the_contact_and_currency(): void
    {
        $this->actingAs($this->admin);

        $form = Volt::test('lead-dashboards.index')->call('openCreate')->assertSet('showCreate', true)->assertSet('currency', 'AED');
        $first = $form->get('password');
        $this->assertGreaterThanOrEqual(12, strlen($first), 'a password is suggested');
        $second = $form->call('newPassword')->get('password');
        $this->assertNotSame($first, $second);
        $this->assertGreaterThanOrEqual(12, strlen($second));

        // Closing forgets the password
        $form->call('closeCreate')->assertSet('showCreate', false)->assertSet('password', '')->assertSet('created', null);

        $form->call('openCreate')
            ->set('name', 'Desert Rose Real Estate')->set('username', 'desertrose')->set('password', 'Str0ng-pass!')
            ->set('contactName', 'Sana Qureshi')->set('contactEmail', 'sana@desertrose.ae')->set('currency', 'usd')
            ->call('create')->assertHasNoErrors();

        $created = LeadDashboard::where('name', 'Desert Rose Real Estate')->sole();
        $this->assertSame('USD', $created->currency);
        $login = $created->users()->sole();
        $this->assertSame(['Sana Qureshi', 'sana@desertrose.ae', 'owner'], [$login->name, $login->email, $login->role]);

        // A currency must be a three-letter code
        Volt::test('lead-dashboards.index')->call('openCreate')->set('name', 'X Co')->set('username', 'xco')->set('password', 'Str0ng-pass!')->set('currency', 'DIRHAM')
            ->call('create')->assertHasErrors('currency');
    }

    public function test_changing_the_connection_key_stops_the_old_one(): void
    {
        $this->actingAs($this->admin);
        $old = $this->dashboard->intake_token;
        $this->postJson(route('lead-intake.store', $old), ['name' => 'Before', 'phone' => '+971501111111'])->assertCreated();

        Volt::test('lead-dashboards.show', ['leadDashboard' => $this->dashboard->id])->call('regenerateToken')->assertDispatched('swal:success');

        $new = $this->dashboard->fresh()->intake_token;
        $this->assertNotSame($old, $new);
        $this->assertSame(40, strlen($new));
        $this->postJson(route('lead-intake.store', $old), ['name' => 'Old key', 'phone' => '+971502222222'])->assertNotFound();
        $this->postJson(route('lead-intake.store', $new), ['name' => 'New key', 'phone' => '+971503333333'])->assertCreated();
        $this->assertTrue(LeadDashboardActivity::where('description', 'Landing page connection key changed')->exists());
        $this->assertTrue(LeadDashboardAudit::where('user_id', $this->admin->id)->where('description', 'like', '%connection key changed%')->exists());

        // A member cannot change it
        $rami = User::create(['name' => 'Rami Member', 'email' => 'rami@brande.test', 'password' => 'secret-pass', 'org_id' => $this->org->id]);
        $rami->assignRole('Lead Dashboard Member');
        $this->dashboard->members()->attach($rami->id);
        $this->actingAs($rami);
        Volt::test('lead-dashboards.show', ['leadDashboard' => $this->dashboard->id])->call('regenerateToken')->assertForbidden();
        $this->assertSame($new, $this->dashboard->fresh()->intake_token);
    }

    public function test_a_login_is_added_with_a_role_and_email_and_removed_with_its_alerts(): void
    {
        $this->actingAs($this->admin);
        $page = fn () => Volt::test('lead-dashboards.show', ['leadDashboard' => $this->dashboard->id])->set('tab', 'logins');

        $page()->call('openAddLogin')->set('loginName', 'Sami Sales')->set('loginUsername', 'Sami')->set('loginRole', 'sales_manager')
            ->set('loginEmail', 'sami@alnoor.ae')->set('loginPassword', 'S4mi-pass-1')->call('addLogin')->assertHasNoErrors();
        $sami = LeadDashboardUser::where('username', 'sami')->sole();
        $this->assertSame(['Sami Sales', 'sales_manager', 'sami@alnoor.ae'], [$sami->name, $sami->role, $sami->email]);
        $this->assertTrue(Hash::check('S4mi-pass-1', $sami->password));

        // A role that does not exist, and an email that is not one, are refused
        $page()->call('openAddLogin')->set('loginUsername', 'boss')->set('loginRole', 'boss')->set('loginEmail', 'not-an-email')->set('loginPassword', 'S4mi-pass-1')
            ->call('addLogin')->assertHasErrors(['loginRole', 'loginEmail']);

        // Removing a login removes its alerts and leaves its leads with the dashboard
        TeamAlert::send($sami, 'Lead assigned to you', 'Omar', route('lead-portal.home', $this->dashboard->slug));
        $lead = $this->lead(['owner_id' => $sami->id]);
        $this->assertSame(1, $sami->notifications()->count());

        $page()->call('deleteLogin', $sami->id);
        $this->assertNull(LeadDashboardUser::find($sami->id));
        $this->assertSame(0, \DB::table('notifications')->where('notifiable_id', $sami->id)->where('notifiable_type', LeadDashboardUser::class)->count());
        $this->assertNotNull($lead->fresh());
        $this->assertNull($lead->fresh()->owner_id);
        $this->assertTrue(LeadDashboardActivity::where('description', 'Login sami removed')->exists());

        // Another dashboard's login cannot be removed from here
        $other = LeadDashboard::create(['org_id' => $this->org->id, 'name' => 'Other Clinic']);
        $foreign = LeadDashboardUser::create(['lead_dashboard_id' => $other->id, 'name' => 'Other', 'username' => 'other', 'password' => 'secret-pass-1']);
        try {
            $page()->call('deleteLogin', $foreign->id);
        } catch (\Throwable) {
            // refused
        }
        $this->assertNotNull(LeadDashboardUser::find($foreign->id));
    }

    public function test_settings_keep_the_currency_and_only_these_landing_pages(): void
    {
        $this->actingAs($this->admin);
        $page = fn () => Volt::test('lead-dashboards.show', ['leadDashboard' => $this->dashboard->id])->set('tab', 'settings');

        $page()->set('currency', 'eur')->set('restrict', true)->call('saveSettings')->assertHasNoErrors();
        $this->assertSame(['EUR', true], [$this->dashboard->fresh()->currency, (bool) $this->dashboard->fresh()->restrict_to_landing_pages]);

        // With "only these landing pages" on, another site's form is refused and the listed one accepted
        $post = fn (string $origin, string $phone) => $this->flushHeaders()->withHeaders(['Accept' => 'application/json', 'Origin' => $origin])
            ->post(route('lead-intake.store', $this->dashboard->intake_token), ['name' => 'Visitor', 'phone' => $phone]);
        $post('https://offer.alnoor.ae', '+971504444444')->assertCreated();
        $post('https://somewhere-else.example', '+971505555555')->assertForbidden();

        // It cannot be switched on with no landing pages, or leads would be refused from everywhere
        $page()->set('landingPages', '')->set('restrict', true)->call('saveSettings')->assertHasErrors('restrict');
        $page()->set('currency', 'EURO')->call('saveSettings')->assertHasErrors('currency');
        $this->assertSame('EUR', $this->dashboard->fresh()->currency);
    }

    public function test_the_users_form_suggests_a_new_password(): void
    {
        $this->actingAs($this->admin);

        $form = Volt::test('lead-dashboards.users')->call('openNew');
        $first = $form->get('password');
        $second = $form->call('newPassword')->get('password');
        $this->assertGreaterThanOrEqual(12, strlen($second));
        $this->assertNotSame($first, $second);
    }

    public function test_team_activity_is_filtered_by_client_and_period(): void
    {
        $other = LeadDashboard::create(['org_id' => $this->org->id, 'name' => 'Other Clinic']);
        $entry = fn (LeadDashboard $d, string $what, int $daysAgo) => LeadDashboardAudit::create(['org_id' => $this->org->id, 'user_id' => $this->admin->id, 'user_name' => $this->admin->name,
            'user_role' => 'admin', 'lead_dashboard_id' => $d->id, 'dashboard_name' => $d->name, 'action' => 'settings', 'description' => $what])
            ->forceFill(['created_at' => now()->subDays($daysAgo)])->save();
        $entry($this->dashboard, 'Noor settings today', 0);
        $entry($this->dashboard, 'Noor settings last month', 45);
        $entry($other, 'Other settings this week', 3);

        $this->actingAs($this->admin);
        $page = fn (array $set) => collect($set)->reduce(fn ($c, $v, $k) => $c->set($k, $v), Volt::test('lead-dashboards.activity'));

        // 30 days unless chosen
        $page([])->assertSee('Noor settings today')->assertSee('Other settings this week')->assertDontSee('Noor settings last month');
        $page(['period' => 'all'])->assertSee('Noor settings last month');
        $page(['period' => '1'])->assertSee('Noor settings today')->assertDontSee('Other settings this week');
        $page(['period' => '90'])->assertSee('Noor settings last month');
        $page(['period' => 'all', 'client' => (string) $other->id])->assertSee('Other settings this week')->assertDontSee('Noor settings today');
        $page(['period' => 'all', 'client' => (string) $this->dashboard->id])->assertSee('Noor settings last month')->assertDontSee('Other settings this week')
            ->call('clearFilters')->assertSet('period', '30')->assertSet('client', '')->assertSee('Other settings this week');
    }

    // ---------------------------------------------------------------- a client's dashboard

    public function test_the_lead_list_filters_by_source_and_landing_page_sorts_and_pages(): void
    {
        $this->lead(['name' => 'Cara Call', 'lead_source' => 'Phone Call', 'lead_date' => today()->subDays(2), 'landing_page_url' => 'https://offer.alnoor.ae/implants?utm=1']);
        $this->lead(['name' => 'Adam Form', 'lead_source' => 'Form Enquiry', 'lead_date' => today()->subDay(), 'landing_page_url' => 'https://offer.alnoor.ae/whitening']);
        $this->lead(['name' => 'Bea Form', 'lead_source' => 'Form Enquiry', 'lead_date' => today(), 'landing_page_url' => null]);
        $this->asClient();
        $list = fn (array $set) => collect($set)->reduce(fn ($c, $v, $k) => $c->set($k, $v), Volt::test('lead-portal.leads.index', ['slug' => $this->dashboard->slug]));

        $list(['source' => 'Phone Call'])->assertSee('Cara Call')->assertDontSee('Adam Form')->assertDontSee('Bea Form');
        $list(['source' => 'Form Enquiry'])->assertSee('Adam Form')->assertSee('Bea Form')->assertDontSee('Cara Call');
        $list(['landing' => 'whitening'])->assertSee('Adam Form')->assertDontSee('Cara Call')->assertDontSee('Bea Form');
        // Signs that mean "anything" in a search are taken as typed
        $list(['landing' => '%'])->assertDontSee('Adam Form')->assertDontSee('Cara Call');
        $list(['source' => 'Form Enquiry', 'landing' => 'implants'])->assertDontSee('Adam Form')->assertDontSee('Cara Call');

        $list([])->assertSeeInOrder(['Bea Form', 'Adam Form', 'Cara Call']);                    // newest first
        $list(['sort' => 'oldest'])->assertSeeInOrder(['Cara Call', 'Adam Form', 'Bea Form']);
        $list(['sort' => 'name'])->assertSeeInOrder(['Adam Form', 'Bea Form', 'Cara Call']);
        $list(['sort' => 'no-such-order'])->assertSeeInOrder(['Bea Form', 'Adam Form', 'Cara Call']);

        // The more-filters panel is open when one of its filters is in the address
        $this->get(route('lead-portal.leads.index', [$this->dashboard->slug, 'source' => 'Phone Call']))->assertOk()->assertSee('Cara Call')->assertDontSee('Adam Form')
            ->assertSee('Added by hand / imported');
        $this->get(route('lead-portal.leads.index', $this->dashboard->slug))->assertOk()->assertDontSee('Added by hand / imported');
        $list([])->assertSet('showFilters', false)->toggle('showFilters')->assertSet('showFilters', true);

        // Page size: 25 a page, the rest on page two; a size that is not offered falls back to 50
        foreach (range(1, 27) as $i) {
            $this->lead(['name' => 'Bulk ' . str_pad((string) $i, 2, '0', STR_PAD_LEFT), 'lead_date' => today()->subDays(10)]);
        }
        $list(['perPage' => 25])->assertViewHas('leads', fn ($leads) => $leads->count() === 25 && $leads->total() === 30 && $leads->lastPage() === 2);
        $list(['perPage' => 100])->assertViewHas('leads', fn ($leads) => $leads->count() === 30);
        $list(['perPage' => 7])->assertViewHas('leads', fn ($leads) => $leads->perPage() === 50);
    }

    public function test_a_new_lead_shows_when_the_list_overview_and_report_are_told_one_arrived(): void
    {
        $this->asClient();
        $slug = ['slug' => $this->dashboard->slug];
        $list = Volt::test('lead-portal.leads.index', $slug)->assertDontSee('Fresh Lead');
        $overview = Volt::test('lead-portal.overview', $slug);
        $report = Volt::test('lead-portal.reports', $slug);
        $feed = Volt::test('lead-portal.activity', $slug);

        $this->lead(['name' => 'Fresh Lead', 'lead_source' => 'Form Enquiry', 'origin' => 'form']);
        LeadDashboardActivity::create(['lead_dashboard_id' => $this->dashboard->id, 'type' => 'created', 'description' => 'Lead received from landing page offer.alnoor.ae', 'actor_name' => 'Landing page']);

        // The bell sends "lead-received"; each page listens and shows the new lead
        $list->dispatch('lead-received')->assertSee('Fresh Lead');
        $list->call('refreshList')->assertSee('Fresh Lead');
        $overview->dispatch('lead-received')->assertOk();
        $overview->call('refreshStats')->assertOk();
        $report->call('refreshReport')->assertOk()->assertSee('Form Enquiry');
        $report->dispatch('lead-received')->assertOk();
        $feed->dispatch('lead-received')->assertSee('Lead received from landing page offer.alnoor.ae');
    }

    public function test_the_import_panel_closes_clean(): void
    {
        $this->asClient();

        Volt::test('lead-portal.leads.index', ['slug' => $this->dashboard->slug])
            ->set('showImport', true)->assertSee('Import leads')
            ->set('importResult', ['imported' => 3, 'duplicates' => 1, 'skipped' => 0, 'errors' => []])->assertSee('3 leads imported')
            ->call('closeImport')
            ->assertSet('showImport', false)->assertSet('importResult', null)->assertSet('file', null)->assertHasNoErrors();
    }

    public function test_client_activity_is_filtered_by_kind(): void
    {
        $lead = $this->lead(['name' => 'Omar']);
        foreach (['created' => 'Lead received', 'call' => 'Called: answered', 'note' => 'Note: wants a quote', 'deleted' => 'Lead removed'] as $type => $text) {
            LeadDashboardActivity::create(['lead_dashboard_id' => $this->dashboard->id, 'lead_id' => $lead->id, 'type' => $type, 'description' => $text, 'actor_name' => 'Dr Noor']);
        }
        $this->asClient();
        $feed = fn (string $type) => Volt::test('lead-portal.activity', ['slug' => $this->dashboard->slug])->set('type', $type);

        $feed('')->assertSee('Lead received')->assertSee('Called: answered')->assertSee('Note: wants a quote')->assertSee('Lead removed');
        $feed('call')->assertSee('Called: answered')->assertDontSee('Lead received')->assertDontSee('Note: wants a quote');
        $feed('note')->assertSee('Note: wants a quote')->assertDontSee('Called: answered');
        $feed('deleted')->assertSee('Lead removed')->assertDontSee('Lead received');
        // A kind that does not exist shows everything
        $feed('anything')->assertSee('Lead received')->assertSee('Called: answered');
    }

    public function test_task_and_team_forms_open_and_close(): void
    {
        $this->asClient();

        Volt::test('lead-portal.tasks', ['slug' => $this->dashboard->slug])
            ->assertSet('showAdd', false)->toggle('showAdd')->assertSet('showAdd', true)
            ->set('newTask.title', 'Call Omar back')->set('newTask.due_at', now()->addDay()->format('Y-m-d\TH:i'))
            ->call('add')->assertHasNoErrors()->assertSet('showAdd', false)->assertSet('newTask.title', '');
        $this->assertSame('Call Omar back', LeadDashboardTask::sole()->title);

        // An empty task is refused and the form stays open
        Volt::test('lead-portal.tasks', ['slug' => $this->dashboard->slug])->set('showAdd', true)->call('add')->assertHasErrors('newTask.title')->assertSet('showAdd', true);

        $team = Volt::test('lead-portal.team', ['slug' => $this->dashboard->slug])->assertSet('showAdd', false)->call('openAdd')->assertSet('showAdd', true);
        $this->assertGreaterThanOrEqual(8, strlen($team->get('form.password')), 'a password is suggested');
        $team->set('form.name', 'Tina Team')->set('form.username', 'tina')->set('form.role', 'qualifier')->call('add')->assertHasNoErrors()->assertSet('showAdd', false);
        $this->assertSame('qualifier', LeadDashboardUser::where('username', 'tina')->sole()->role);

        // A sales manager has no team page to open the form on
        $sami = LeadDashboardUser::create(['lead_dashboard_id' => $this->dashboard->id, 'name' => 'Sami', 'username' => 'sami', 'role' => 'sales_manager', 'password' => 'secret-pass-1']);
        $this->asClient($sami);
        $this->get(route('lead-portal.team', $this->dashboard->slug))->assertForbidden();
    }

    public function test_a_client_switches_their_email_alerts_off_and_on(): void
    {
        $this->asClient();
        $account = fn () => Volt::test('lead-portal.account', ['slug' => $this->dashboard->slug]);

        $account()->assertSet('emailNewLeads', true)->set('emailNewLeads', false)->set('name', 'Dr Noor A')->call('saveProfile')->assertHasNoErrors();
        $this->assertSame(['Dr Noor A', false], [$this->owner->fresh()->name, (bool) $this->owner->fresh()->email_new_leads]);

        // The page opens with what was saved, and switching back on is kept too
        $account()->assertSet('emailNewLeads', false)->set('emailNewLeads', true)->call('saveProfile');
        $this->assertTrue((bool) $this->owner->fresh()->email_new_leads);

        $account()->set('email', 'not-an-email')->call('saveProfile')->assertHasErrors('email');
    }

    public function test_a_client_changes_their_own_password(): void
    {
        $this->asClient();
        $account = fn () => Volt::test('lead-portal.account', ['slug' => $this->dashboard->slug]);

        // The current password must be right, the new one long enough and typed twice the same
        $account()->set('currentPassword', 'not-my-password')->set('newPassword', 'N3w-secret-pass')->set('newPassword_confirmation', 'N3w-secret-pass')
            ->call('changePassword')->assertHasErrors('currentPassword');
        $account()->set('currentPassword', 'secret-pass-1')->set('newPassword', 'N3w-secret-pass')->set('newPassword_confirmation', 'something-else')
            ->call('changePassword')->assertHasErrors('newPassword');
        $account()->set('currentPassword', 'secret-pass-1')->set('newPassword', 'short')->set('newPassword_confirmation', 'short')
            ->call('changePassword')->assertHasErrors('newPassword');
        $account()->call('changePassword')->assertHasErrors(['currentPassword', 'newPassword']);
        $this->assertTrue(Hash::check('secret-pass-1', $this->owner->fresh()->password), 'unchanged so far');

        $account()->set('currentPassword', 'secret-pass-1')->set('newPassword', 'N3w-secret-pass')->set('newPassword_confirmation', 'N3w-secret-pass')
            ->call('changePassword')->assertHasNoErrors()->assertSet('currentPassword', '')->assertSet('newPassword', '');
        $this->assertTrue(Hash::check('N3w-secret-pass', $this->owner->fresh()->password));

        // The new password signs in at the dashboard's own page; the old one no longer does
        auth('lead_dashboard')->logout();
        $this->app['auth']->forgetGuards();
        $signIn = route('lead-portal.login.post', $this->dashboard->slug);
        $this->post($signIn, ['username' => 'alnoor', 'password' => 'secret-pass-1'])->assertSessionHasErrors();
        $this->post($signIn, ['username' => 'alnoor', 'password' => 'N3w-secret-pass'])->assertRedirect(route('lead-portal.home', $this->dashboard->slug));
    }

    public function test_the_bell_opens_an_alert_and_marks_all_read(): void
    {
        $lead = $this->lead(['name' => 'Omar']);
        $inside = route('lead-portal.leads.index', [$this->dashboard->slug, 'lead' => $lead->id]);
        TeamAlert::send($this->owner, 'Lead assigned to you: Omar', 'Form Enquiry', $inside);
        TeamAlert::send($this->owner, 'Task for you: Call back', 'Due tomorrow', 'https://elsewhere.example/phish');
        TeamAlert::send($this->owner, 'Lead assigned to you: Huda', 'Phone Call', $inside);
        $this->assertSame(3, $this->owner->unreadNotifications()->count());
        $byTitle = fn (string $title) => $this->owner->notifications()->get()->first(fn ($n) => $n->data['title'] === $title);

        $this->asClient();
        $bell = fn () => Volt::test('lead-portal.bell');
        $bell()->assertViewHas('unread', 3)->assertSee('Lead assigned to you: Omar');

        // Opening an alert marks it read and goes to its lead
        $bell()->call('open', $byTitle('Lead assigned to you: Omar')->id)->assertRedirect($inside);
        $this->assertSame(2, $this->owner->unreadNotifications()->count());

        // A link that leaves this dashboard is not followed (the alert is still marked read)
        $bell()->call('open', $byTitle('Task for you: Call back')->id)->assertNoRedirect();
        $this->assertSame(1, $this->owner->unreadNotifications()->count());

        // Someone else's alert, or one that does not exist, does nothing
        $other = LeadDashboardUser::create(['lead_dashboard_id' => $this->dashboard->id, 'name' => 'Sami', 'username' => 'sami', 'role' => 'sales_manager', 'password' => 'secret-pass-1']);
        TeamAlert::send($other, 'Lead assigned to you: Private', 'x', $inside);
        $bell()->call('open', $other->notifications()->sole()->id)->assertNoRedirect();
        $this->assertSame(1, $other->unreadNotifications()->count());
        $bell()->call('open', 'no-such-alert')->assertNoRedirect();

        $bell()->call('markAllRead')->assertViewHas('unread', 0);
        $this->assertSame(0, $this->owner->unreadNotifications()->count());
        $this->assertSame(1, $other->unreadNotifications()->count(), 'only their own');
    }
}
