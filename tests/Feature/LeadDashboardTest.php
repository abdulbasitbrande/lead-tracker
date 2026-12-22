<?php

namespace Tests\Feature;

use App\Models\LeadDashboard;
use App\Models\LeadDashboardActivity;
use App\Models\LeadDashboardLead;
use App\Models\LeadDashboardUser;
use App\Models\Organization;
use App\Models\User;
use App\Notifications\LeadDashboard\NewLeadReceived;
use App\Services\LeadDashboard\LeadDateRange;
use App\Services\LeadDashboard\LeadImporter;
use App\Services\LeadDashboard\Spreadsheet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Livewire\Volt\Volt;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Client Lead Dashboards (docs/lead-dashboards.md): an admin creates a dashboard with a login, landing
 * pages post leads to its intake URL, and the client works the leads on their own dashboard.
 */
class LeadDashboardTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutDefer();
        Http::preventStrayRequests();
        Volt::mount([resource_path('views/livewire')]);

        $this->org = Organization::create(['name' => 'Brande', 'slug' => 'brande']);
        foreach (['Admin', 'SEO Tech'] as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }
        $this->admin = $this->staff('Olivia', 'Admin');
    }

    private function staff(string $name, string $role, ?int $orgId = null): User
    {
        $user = User::create(['name' => $name, 'email' => strtolower($name) . '@brande.ae', 'email_verified_at' => now(), 'password' => bcrypt('x'), 'org_id' => $orgId ?? $this->org->id]);
        $user->assignRole($role);

        return $user;
    }

    /** @return array{0: LeadDashboard, 1: LeadDashboardUser} */
    private function dashboard(string $name = 'Al Noor Clinic', array $attributes = []): array
    {
        $dashboard = LeadDashboard::create(['org_id' => $this->org->id, 'name' => $name, 'landing_pages' => ['https://offer.alnoor.ae/implants'], ...$attributes]);
        $user = LeadDashboardUser::create([
            'lead_dashboard_id' => $dashboard->id,
            'name' => $name . ' Owner',
            'username' => \Illuminate\Support\Str::slug($name, '.'),
            'email' => 'owner@' . \Illuminate\Support\Str::slug($name) . '.ae',
            'password' => 'secret-pass-1',
        ]);

        return [$dashboard, $user];
    }

    private function lead(LeadDashboard $dashboard, array $attributes = []): LeadDashboardLead
    {
        return LeadDashboardLead::create(['lead_dashboard_id' => $dashboard->id, 'lead_date' => today(), 'name' => 'Lead ' . uniqid(), 'phone' => '+971500000001', ...$attributes]);
    }

    private function intake(LeadDashboard $dashboard, array $data, array $headers = ['Accept' => 'application/json'])
    {
        return $this->flushHeaders()->withHeaders($headers)->post(route('lead-intake.store', $dashboard->intake_token), $data);
    }

    // ---------------------------------------------------------------- schema

    /** MySQL refuses index and foreign key names over 64 characters (SQLite, used by the tests, does not) */
    public function test_index_and_foreign_key_names_fit_mysql(): void
    {
        foreach (['lead_dashboards', 'lead_dashboard_users', 'lead_dashboard_leads', 'lead_dashboard_activities', 'lead_dashboard_tasks'] as $table) {
            foreach (\Illuminate\Support\Facades\Schema::getIndexes($table) as $index) {
                $this->assertLessThanOrEqual(64, strlen($index['name']), "$table index {$index['name']}");
            }
            foreach (\Illuminate\Support\Facades\Schema::getForeignKeys($table) as $foreign) {
                // Laravel's name for it on MySQL: {table}_{column}_foreign
                $name = $foreign['name'] ?: $table . '_' . implode('_', $foreign['columns']) . '_foreign';
                $this->assertLessThanOrEqual(64, strlen($name), "$table foreign key $name");
            }
        }
    }

    // ---------------------------------------------------------------- admin

    public function test_admin_creates_a_dashboard_from_scratch_with_a_login(): void
    {
        $this->actingAs($this->admin);
        $this->get(route('lead-dashboards.index'))->assertOk()->assertSee('Client Lead Dashboards');

        $component = Volt::test('lead-dashboards.index')
            ->call('openCreate')
            ->assertSee('New lead dashboard')
            ->assertDontSee('CRM client') // Lead Tracker has no CRM clients
            ->set('name', 'Desert Rose Real Estate')
            ->set('username', 'DesertRose')
            ->set('password', 'Str0ng-pass!')
            ->set('contactEmail', 'sales@desertrose.ae')
            ->set('landingPages', "offer.desertrose.ae\nhttps://desertrose.ae/landing/villas?x=1")
            ->set('notifyEmails', 'boss@desertrose.ae, not-an-email')
            ->call('create')
            ->assertHasNoErrors();

        $dashboard = LeadDashboard::sole();
        $this->assertSame('Desert Rose Real Estate', $dashboard->name);
        $this->assertNull($dashboard->client_id, 'only filled on dashboards imported from the CRM');
        $this->assertSame($this->org->id, $dashboard->org_id);
        $this->assertSame($this->admin->id, $dashboard->created_by);
        $this->assertSame(['https://offer.desertrose.ae', 'https://desertrose.ae/landing/villas?x=1'], $dashboard->landing_pages);
        $this->assertSame(['boss@desertrose.ae'], $dashboard->notify_emails);
        $this->assertMatchesRegularExpression('/^desert-rose-real-estate-[a-z0-9]{6}$/', $dashboard->slug);
        $this->assertSame(40, strlen($dashboard->intake_token));

        $login = LeadDashboardUser::sole();
        $this->assertSame('desertrose', $login->username, 'usernames are stored lower case');
        $this->assertTrue(Hash::check('Str0ng-pass!', $login->password));
        $this->assertSame($dashboard->id, $login->lead_dashboard_id);

        // The URL and password are shown once
        $created = $component->get('created');
        $this->assertSame(route('lead-portal.login', $dashboard->slug), $created['url']);
        $this->assertSame('Str0ng-pass!', $created['password']);
        // Copy all and Download give the client's details in one go (the file is made in the browser)
        $component->assertSee('Copy all')->assertSee('Download')->assertSee('desert-rose-real-estate-dashboard-login.txt');

        $this->get(route('lead-dashboards.show', $dashboard))->assertOk()
            ->assertSeeInOrder(["Use the landing page's own form", 'Recommended', 'Or: a new form that sends with AJAX', 'fetch(URL', 'Other ways to connect', $dashboard->snippetUrl()], false)
            ->assertSee("var URL = &#039;" . $dashboard->intakeUrl() . "&#039;", false);
    }

    public function test_the_list_is_searched_by_dashboard_name_login_and_contact_and_filtered_by_state(): void
    {
        $this->dashboard('Al Noor Clinic');
        [$rose, $roseLogin] = $this->dashboard('Desert Rose Real Estate', ['is_active' => false]);
        $roseLogin->update(['name' => 'Sana Qureshi']);
        // Another organization's dashboard never shows, whatever is searched
        $other = Organization::create(['name' => 'Other Agency', 'slug' => 'other-agency']);
        $hidden = LeadDashboard::create(['org_id' => $other->id, 'name' => 'Rose Garden Spa']);
        LeadDashboardUser::create(['lead_dashboard_id' => $hidden->id, 'name' => 'Sana Qureshi', 'username' => 'rosegarden', 'password' => 'secret-pass-1']);

        $this->actingAs($this->admin);
        $list = fn (array $set) => collect($set)->reduce(fn ($c, $v, $k) => $c->set($k, $v), Volt::test('lead-dashboards.index'));

        $list([])->assertSee('Al Noor Clinic')->assertSee('Desert Rose Real Estate')->assertDontSee('Rose Garden Spa');
        // By name
        $list(['search' => 'noor'])->assertSee('Al Noor Clinic')->assertDontSee('Desert Rose Real Estate');
        // By a login's username, and by the contact's name
        $list(['search' => 'desert.rose'])->assertSee('Desert Rose Real Estate')->assertDontSee('Al Noor Clinic');
        $list(['search' => 'qureshi'])->assertSee('Desert Rose Real Estate')->assertDontSee('Al Noor Clinic')->assertDontSee('Rose Garden Spa');
        $list(['search' => 'rose'])->assertSee('Desert Rose Real Estate')->assertDontSee('Rose Garden Spa');
        $list(['search' => 'nothing-like-this'])->assertDontSee('Al Noor Clinic')->assertDontSee('Desert Rose Real Estate');

        $list(['state' => 'active'])->assertSee('Al Noor Clinic')->assertDontSee('Desert Rose Real Estate');
        $list(['state' => 'disabled'])->assertSee('Desert Rose Real Estate')->assertDontSee('Al Noor Clinic');
        $list(['search' => 'rose', 'state' => 'active'])->assertDontSee('Desert Rose Real Estate');

        // The address a search leaves in the browser opens the same result
        $this->get(route('lead-dashboards.index', ['search' => 'noor']))->assertOk()->assertSee('Al Noor Clinic')->assertDontSee('Desert Rose Real Estate');

        // A member searches only the dashboards given to them
        $rami = $this->staff('Rami', 'Lead Dashboard Member');
        $rose->members()->attach($rami->id);
        $this->actingAs($rami);
        $list(['search' => 'clinic'])->assertDontSee('Al Noor Clinic');
        $list(['search' => 'rose'])->assertSee('Desert Rose Real Estate');
    }

    public function test_lead_dashboard_manager_role_runs_lead_dashboards(): void
    {
        // Created by its migration
        $this->assertTrue(Role::where('name', 'Lead Dashboard Manager')->where('guard_name', 'web')->exists());

        [$dashboard] = $this->dashboard();
        $this->lead($dashboard, ['name' => 'Existing Lead']);
        $maya = $this->staff('Maya', 'Lead Dashboard Manager');
        $this->actingAs($maya);

        // The home page is Lead Dashboards; the CRM's other pages do not exist here
        $this->get('/')->assertRedirect('/lead-dashboards');
        $this->get('/clients')->assertNotFound();
        $this->get('/leads')->assertNotFound();
        $this->get(route('profile'))->assertOk();

        // Full access to the Lead Dashboards pages
        $this->get(route('lead-dashboards.index'))->assertOk()->assertSee('Client Lead Dashboards')->assertSee('Lead Dashboards')
            ->assertSeeInOrder(['USEO Lead Tracker', 'Powered by Humyn']);   // the product's name in the sidebar
        Volt::test('lead-dashboards.index')
            ->call('openCreate')->set('name', 'Palm Dental')->set('username', 'palmdental')->set('password', 'Str0ng-pass!')
            ->call('create')->assertHasNoErrors();
        $created = LeadDashboard::where('name', 'Palm Dental')->sole();
        $this->assertSame($maya->id, $created->created_by);
        $this->get(route('lead-dashboards.show', $dashboard))->assertOk()->assertSee('Al Noor Clinic');
        Volt::test('lead-dashboards.show', ['leadDashboard' => $dashboard->id])->call('sendTestLead')->assertHasNoErrors();
        $this->get(route('lead-dashboards.export', [$dashboard, 'csv']))->assertOk();

        // Someone with a role that is not a Lead Tracker role cannot use the pages
        $other = $this->staff('Bilal', 'SEO Tech');
        $this->actingAs($other);
        $this->get(route('lead-dashboards.index'))->assertForbidden();
        $this->get(route('profile'))->assertForbidden();
        $this->get(route('lead-dashboards.export', [$dashboard, 'csv']))->assertForbidden();

        // A super admin (the role CRM admins had) runs everything, like a Lead Dashboard Manager
        $this->actingAs($this->admin);
        $this->assertFalse(\App\Services\LeadDashboard\LeadDashboardAccess::only($this->admin));
        $this->assertTrue(\App\Services\LeadDashboard\LeadDashboardAccess::seesAll($this->admin));
        $this->get(route('lead-dashboards.index'))->assertOk();
    }

    public function test_admin_create_validates_username_and_password(): void
    {
        [, $existing] = $this->dashboard();
        $this->actingAs($this->admin);

        Volt::test('lead-dashboards.index')
            ->call('openCreate')
            ->set('name', 'Other')
            ->set('username', $existing->username)   // another dashboard's username is fine (unique per dashboard)
            ->set('password', 'short')
            ->call('create')
            ->assertHasErrors(['password'])
            ->assertHasNoErrors('username');

        Volt::test('lead-dashboards.index')
            ->call('openCreate')
            ->set('name', 'Other')
            ->set('username', 'has space')
            ->set('password', 'long-enough-1')
            ->set('landingPages', 'not a url')
            ->call('create')
            ->assertHasErrors(['username' => 'regex']);

        $this->assertSame(1, LeadDashboard::count());
    }

    public function test_only_admins_of_the_same_organisation_manage_dashboards(): void
    {
        [$dashboard] = $this->dashboard();

        $this->actingAs($this->staff('Tom', 'SEO Tech'));
        $this->get(route('lead-dashboards.index'))->assertForbidden();
        $this->get(route('lead-dashboards.show', $dashboard))->assertForbidden();
        $this->get(route('lead-dashboards.export', [$dashboard, 'csv']))->assertForbidden();

        $otherOrg = Organization::create(['name' => 'Other', 'slug' => 'other']);
        $this->actingAs($this->staff('Mallory', 'Admin', $otherOrg->id));
        $this->get(route('lead-dashboards.show', $dashboard))->assertNotFound();
        $this->get(route('lead-dashboards.export', [$dashboard, 'csv']))->assertForbidden();
        $this->get(route('lead-dashboards.index'))->assertOk()->assertDontSee('Al Noor Clinic');
    }

    public function test_admin_deletes_a_dashboard_with_everything_in_it(): void
    {
        [$dashboard, $login] = $this->dashboard();
        [$other, $otherLogin] = $this->dashboard('Other Clinic');
        $lead = $this->lead($dashboard);
        $this->lead($other, ['name' => 'Keep Me']);
        \App\Models\LeadDashboardTask::create(['lead_dashboard_id' => $dashboard->id, 'lead_id' => $lead->id, 'title' => 'Call back']);
        \App\Services\LeadDashboard\LeadHistory::record($dashboard, $lead, 'note', 'A note');
        $login->notifyNow(new NewLeadReceived($lead, ['database']));
        $otherLogin->notifyNow(new NewLeadReceived(LeadDashboardLead::where('name', 'Keep Me')->sole(), ['database']));

        // Not for non-admins, nor for another organisation's admin
        $this->actingAs($this->staff('Tom', 'SEO Tech'));
        Volt::test('lead-dashboards.index')->assertForbidden();   // the page itself is admin-only
        $outsider = Organization::create(['name' => 'Elsewhere', 'slug' => 'elsewhere']);
        $this->actingAs($this->staff('Mallory', 'Admin', $outsider->id));
        $this->expectsModelNotFound(fn () => Volt::test('lead-dashboards.index')->call('deleteDashboard', $dashboard->id));
        $this->assertModelExists($dashboard);

        // From the list
        $this->actingAs($this->admin);
        $this->get(route('lead-dashboards.index'))->assertSee('Type DELETE to confirm');
        Volt::test('lead-dashboards.index')->call('deleteDashboard', $dashboard->id)->assertDispatched('toast');

        $this->assertModelMissing($dashboard);
        $this->assertSame(0, LeadDashboardUser::where('lead_dashboard_id', $dashboard->id)->count());
        $this->assertSame(0, LeadDashboardLead::withTrashed()->where('lead_dashboard_id', $dashboard->id)->count());
        $this->assertSame(0, LeadDashboardActivity::where('lead_dashboard_id', $dashboard->id)->count());
        $this->assertSame(0, \App\Models\LeadDashboardTask::where('lead_dashboard_id', $dashboard->id)->count());
        $this->assertSame(0, \Illuminate\Support\Facades\DB::table('notifications')->where('notifiable_type', LeadDashboardUser::class)->where('notifiable_id', $login->id)->count());
        // Its intake key and sign-in link are gone (unknown keys and links answer 404: see the intake and login tests)
        $this->assertFalse(LeadDashboard::where('intake_token', $dashboard->intake_token)->orWhere('slug', $dashboard->slug)->exists());

        // The other dashboard is untouched
        $this->assertSame(1, LeadDashboardLead::where('lead_dashboard_id', $other->id)->count());
        $this->assertSame(1, $otherLogin->notifications()->count());

        // From the dashboard's own page
        Volt::test('lead-dashboards.show', ['leadDashboard' => $other->id])->call('deleteDashboard')->assertRedirect(route('lead-dashboards.index'));
        $this->assertModelMissing($other);
        $this->get(route('lead-dashboards.index'))->assertSee('Other Clinic deleted');
    }

    public function test_admin_resets_password_and_disables_logins_and_dashboards(): void
    {
        [$dashboard, $login] = $this->dashboard();
        $this->actingAs($this->admin);

        $component = Volt::test('lead-dashboards.show', ['leadDashboard' => $dashboard->id])
            ->call('startReset', $login->id)
            ->set('resetPassword', 'brand-new-pass')
            ->call('savePassword')
            ->assertHasNoErrors();
        $this->assertTrue(Hash::check('brand-new-pass', $login->fresh()->password));
        $this->assertSame('brand-new-pass', $component->get('credentials')['password']);
        $component->assertSee('Copy all')->assertSee('Download');

        $component->call('sendTestLead')->assertDispatched('swal:success');
        $this->assertSame('lead-tracker-test', LeadDashboardLead::sole()->utm_source);
        $this->assertSame(1, $login->notifications()->count());

        $component->call('toggleLogin', $login->id);
        $this->assertFalse($login->fresh()->is_active);

        $component->call('toggleActive');
        $this->assertFalse($dashboard->fresh()->is_active);
        $this->intake($dashboard, ['name' => 'X', 'email' => 'x@example.com'])->assertNotFound();
    }

    // ---------------------------------------------------------------- client login and isolation

    private function signIn(LeadDashboard $dashboard, string $username, string $password)
    {
        return $this->from(route('lead-portal.login', $dashboard->slug))
            ->post(route('lead-portal.login.post', $dashboard->slug), ['username' => $username, 'password' => $password, 'remember' => '1']);
    }

    public function test_client_signs_in_with_username_and_password(): void
    {
        [$dashboard, $login] = $this->dashboard();

        $this->get(route('lead-portal.home', $dashboard->slug))->assertRedirect(route('lead-portal.login', $dashboard->slug));
        $this->get(route('lead-portal.login', $dashboard->slug))->assertOk()->assertSee('Al Noor Clinic')
            ->assertSee('action="' . route('lead-portal.login.post', $dashboard->slug) . '"', false);

        // Wrong password: back to the form with the reason and the username kept
        $this->signIn($dashboard, 'AL.NOOR.CLINIC', 'wrong')
            ->assertRedirect(route('lead-portal.login', $dashboard->slug))
            ->assertSessionHasErrors('username');
        $this->assertGuest('lead_dashboard');
        $this->get(route('lead-portal.login', $dashboard->slug))->assertSee('do not match this dashboard')->assertSee('value="AL.NOOR.CLINIC"', false);

        // A normal form post (not Livewire), so the session cookie survives the host
        $this->signIn($dashboard, 'AL.NOOR.CLINIC', 'secret-pass-1')
            ->assertRedirect(route('lead-portal.home', $dashboard->slug));
        $this->assertAuthenticatedAs($login, 'lead_dashboard');
        $this->assertNotNull($login->fresh()->last_login_at);
        $this->get(route('lead-portal.login', $dashboard->slug))->assertRedirect(route('lead-portal.home', $dashboard->slug));
    }

    public function test_sign_in_goes_back_to_the_page_asked_for_but_only_on_this_dashboard(): void
    {
        [$dashboard] = $this->dashboard();
        $this->get(route('lead-portal.activity', $dashboard->slug))->assertRedirect(route('lead-portal.login', $dashboard->slug));
        $this->signIn($dashboard, 'al.noor.clinic', 'secret-pass-1')->assertRedirect(route('lead-portal.activity', $dashboard->slug));

        auth('lead_dashboard')->logout();
        $this->withSession(['url.intended' => 'https://evil.example/phish']);
        $this->signIn($dashboard, 'al.noor.clinic', 'secret-pass-1')->assertRedirect(route('lead-portal.home', $dashboard->slug));
    }

    public function test_a_login_cannot_sign_in_to_another_dashboard(): void
    {
        [$a] = $this->dashboard('Clinic A');
        [$b] = $this->dashboard('Clinic B');

        $this->signIn($b, 'clinic.a', 'secret-pass-1')->assertSessionHasErrors('username');
        $this->assertGuest('lead_dashboard');
    }

    public function test_sign_in_is_rate_limited(): void
    {
        [$dashboard] = $this->dashboard();
        foreach (range(1, 5) as $i) {
            $this->signIn($dashboard, 'al.noor.clinic', 'wrong-' . $i);
        }
        $this->signIn($dashboard, 'al.noor.clinic', 'secret-pass-1')->assertSessionHasErrors('username');
        $this->assertStringStartsWith('Too many attempts.', session('errors')->first('username'));
        $this->assertGuest('lead_dashboard');
    }

    public function test_admin_adds_a_login_that_can_then_sign_in(): void
    {
        [$dashboard] = $this->dashboard('Humyn Website', ['slug' => 'humyn-website-x1']);
        $dashboard->users()->delete();
        [$other] = $this->dashboard('Other Client');
        LeadDashboardUser::create(['lead_dashboard_id' => $other->id, 'name' => 'Other', 'username' => 'humyn', 'password' => 'other-pass-1']);
        $this->actingAs($this->admin);

        $component = Volt::test('lead-dashboards.show', ['leadDashboard' => $dashboard->id])->call('openAddLogin');
        $password = $component->get('loginPassword');
        $this->assertSame(12, strlen($password));

        // Name left empty (as in the bug report): saved anyway, named after the dashboard. The same username on another
        // client's dashboard is fine.
        $component->set('loginUsername', ' Humyn ')
            ->call('addLogin')
            ->assertHasNoErrors()
            ->assertSet('showAddLogin', false)
            ->assertSet('credentials', ['username' => 'humyn', 'password' => $password]);

        $login = LeadDashboardUser::where('lead_dashboard_id', $dashboard->id)->sole();
        $this->assertSame(['Humyn Website', 'humyn'], [$login->name, $login->username]);
        $this->get(route('lead-dashboards.show', $dashboard))->assertOk();

        // The same username twice on one dashboard is refused, with a message by the button
        Volt::test('lead-dashboards.show', ['leadDashboard' => $dashboard->id])->set('tab', 'logins')->call('openAddLogin')
            ->set('loginUsername', 'humyn')->call('addLogin')
            ->assertHasErrors(['loginUsername' => 'unique'])
            ->assertSee('Not saved yet: This dashboard already has a login with that username.');

        // Each humyn signs in to its own dashboard only
        auth()->logout();
        $this->signIn($dashboard, 'humyn', $password)->assertRedirect(route('lead-portal.home', $dashboard->slug));
        $this->assertAuthenticatedAs($login, 'lead_dashboard');
        auth('lead_dashboard')->logout();
        $this->signIn($other, 'humyn', $password)->assertSessionHasErrors('username');
        $this->signIn($other, 'humyn', 'other-pass-1')->assertRedirect(route('lead-portal.home', $other->slug));
    }

    public function test_clients_only_see_their_own_dashboard_and_leads(): void
    {
        [$a, $loginA] = $this->dashboard('Clinic A');
        [$b] = $this->dashboard('Clinic B');
        $leadA = $this->lead($a, ['name' => 'Alice From A', 'email' => 'alice@a.test']);
        $leadB = $this->lead($b, ['name' => 'Bob From B', 'email' => 'bob@b.test']);

        $this->actingAs($loginA, 'lead_dashboard');

        // The overview lists no leads (no "Newest leads"); it counts only this dashboard's
        $this->get(route('lead-portal.home', $a->slug))->assertOk()->assertDontSee('Bob From B')->assertDontSee('Newest leads')->assertDontSee('See these leads');
        $this->get(route('lead-portal.leads.index', $a->slug))->assertOk()->assertSee('Alice From A')->assertDontSee('Bob From B');
        // No lead page: a link to a lead opens the sheet showing just that lead
        $this->get(route('lead-portal.leads.show', [$a->slug, $leadA->id]))->assertRedirect(route('lead-portal.leads.index', [$a->slug, 'lead' => $leadA->id]));
        $this->get(route('lead-portal.leads.index', [$a->slug, 'lead' => $leadA->id]))->assertOk()->assertSee('Alice From A')->assertSee('Showing one lead');
        $this->get(route('lead-portal.activity', $a->slug))->assertOk();
        $this->get(route('lead-portal.account', $a->slug))->assertOk()->assertSee($loginA->username);

        // B's lead through A's URL, and anything at B's URL
        $this->get(route('lead-portal.leads.index', [$a->slug, 'lead' => $leadB->id]))->assertOk()->assertDontSee('Bob From B');
        $this->get(route('lead-portal.home', $b->slug))->assertRedirect(route('lead-portal.login', $b->slug));
        $this->get(route('lead-portal.leads.show', [$b->slug, $leadB->id]))->assertRedirect(route('lead-portal.login', $b->slug));
        $this->get(route('lead-portal.export', [$b->slug, 'csv']))->assertRedirect(route('lead-portal.login', $b->slug));

        // Livewire actions with B's lead id
        $list = Volt::test('lead-portal.leads.index', ['slug' => $a->slug]);
        $this->expectsModelNotFound(fn () => $list->call('saveCell', $leadB->id, 'converted', 'yes'));
        $list->set('selected', [(string) $leadB->id])->call('bulkSet', 'converted', 'no')->call('bulkDelete');
        $this->assertNull($leadB->fresh()->converted);
        $this->assertNotNull(LeadDashboardLead::find($leadB->id));

        // Export holds only A's leads
        $csv = $this->get(route('lead-portal.export', [$a->slug, 'csv']))->assertOk()->streamedContent();
        $this->assertStringContainsString('Alice From A', $csv);
        $this->assertStringNotContainsString('Bob From B', $csv);

        // Notifications of A's login are A's
        $this->assertSame([], \Illuminate\Support\Facades\DB::table('notifications')->where('notifiable_type', LeadDashboardUser::class)->where('notifiable_id', '!=', $loginA->id)->pluck('id')->all());
    }

    private function expectsModelNotFound(callable $fn): void
    {
        try {
            $fn();
            $this->fail('Expected the lead not to be found');
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException|\Symfony\Component\HttpKernel\Exception\NotFoundHttpException) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_disabled_login_or_dashboard_is_signed_out(): void
    {
        [$dashboard, $login] = $this->dashboard();
        $this->actingAs($login, 'lead_dashboard');
        $this->get(route('lead-portal.home', $dashboard->slug))->assertOk();

        $dashboard->update(['is_active' => false]);
        $this->get(route('lead-portal.home', $dashboard->slug))->assertRedirect(route('lead-portal.login', $dashboard->slug));
        $this->assertGuest('lead_dashboard');
    }

    // ---------------------------------------------------------------- intake

    public function test_landing_page_lead_is_saved_with_attribution_and_the_client_is_alerted(): void
    {
        [$dashboard, $login] = $this->dashboard();

        $this->intake($dashboard, [
            'Full Name' => 'Priya Sharma',
            'your-email' => 'Priya@Example.com',
            'Mobile' => '+971 50 123 4567',
            'interested_in' => ['Implants', 'Whitening'],
            'message' => 'Need a quote',
            'budget' => '10-20k',
            'utm_source' => 'google',
            'utm_medium' => 'cpc',
            'utm_campaign' => 'implants-dubai',
            'utm_term' => 'dental implants',
            'utm_content' => 'ad-1',
            'gclid' => 'Cj0KCQ-test',
            'fbclid' => 'IwAR-test',
            'msclkid' => 'ms-1',
            'landing_page_url' => 'https://offer.alnoor.ae/implants?utm_source=google',
            'referrer' => 'https://www.google.com/',
            '_hp' => '',
            '_format' => 'json',
        ])->assertCreated()->assertJson(['ok' => true, 'duplicate' => false])->assertHeader('Access-Control-Allow-Origin', '*');

        $lead = LeadDashboardLead::sole();
        $this->assertSame($dashboard->id, $lead->lead_dashboard_id);
        $this->assertSame('Priya Sharma', $lead->name);
        $this->assertSame('priya@example.com', $lead->email);
        $this->assertSame('+971 50 123 4567', $lead->phone);
        $this->assertSame('Implants, Whitening', $lead->service_interest);
        $this->assertSame('Need a quote', $lead->comments);
        $this->assertSame('Form Enquiry', $lead->lead_source);
        $this->assertSame('new', $lead->status);
        $this->assertSame('form', $lead->origin);
        $this->assertTrue($lead->lead_date->isToday());
        $this->assertSame(['google', 'cpc', 'implants-dubai', 'dental implants', 'ad-1', 'Cj0KCQ-test', 'IwAR-test'],
            [$lead->utm_source, $lead->utm_medium, $lead->utm_campaign, $lead->utm_term, $lead->utm_content, $lead->gclid, $lead->fbclid]);
        $this->assertSame('https://offer.alnoor.ae/implants?utm_source=google', $lead->landing_page_url);
        $this->assertSame('https://www.google.com/', $lead->referrer);
        $this->assertSame(['msclkid' => 'ms-1'], $lead->extra['click_ids']);
        $this->assertSame(['budget' => '10-20k'], $lead->extra['fields']);
        $this->assertNotNull($dashboard->fresh()->last_lead_at);

        $this->assertSame('created', LeadDashboardActivity::where('lead_id', $lead->id)->sole()->type);

        // In-app alert (polled by the bell; no reload)
        $notification = $login->notifications()->sole();
        $this->assertSame(NewLeadReceived::class, $notification->type);
        $this->assertSame('New lead: Priya Sharma', $notification->data['title']);
        $this->assertSame(route('lead-portal.leads.index', [$dashboard->slug, 'lead' => $lead->id]), $notification->data['url']);

        $this->actingAs($login, 'lead_dashboard');
        Volt::test('lead-portal.bell')->assertSee('New lead: Priya Sharma');
    }

    public function test_bell_pops_up_leads_that_arrive_while_the_dashboard_is_open(): void
    {
        [$dashboard, $login] = $this->dashboard();
        $this->actingAs($login, 'lead_dashboard');
        $bell = Volt::test('lead-portal.bell');

        $this->travel(2)->seconds();
        $this->intake($dashboard, ['name' => 'Late Arrival', 'phone' => '+971500000009'])->assertCreated();

        $bell->call('check')->assertDispatched('lead-toast')->assertDispatched('lead-received');
        $bell->call('check')->assertNotDispatched('lead-toast');
    }

    /** What a browser sends before fetch() with Content-Type: application/json */
    private function preflight(LeadDashboard $dashboard, string $origin)
    {
        return $this->call('OPTIONS', route('lead-intake.store', $dashboard->intake_token), [], [], [], [
            'HTTP_ORIGIN' => $origin,
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
            'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'content-type,accept',
        ]);
    }

    private function ajax(LeadDashboard $dashboard, array $data, string $origin = 'https://offer.alnoor.ae', ?string $token = null)
    {
        return $this->flushHeaders()->withHeaders(['Origin' => $origin])
            ->postJson(route('lead-intake.store', $token ?? $dashboard->intake_token), $data);
    }

    public function test_ajax_form_posts_json_from_the_landing_page_and_reads_the_answer(): void
    {
        [$dashboard, $login] = $this->dashboard();

        $this->preflight($dashboard, 'https://offer.alnoor.ae')->assertNoContent()
            ->assertHeader('Access-Control-Allow-Origin', '*')
            ->assertHeader('Access-Control-Allow-Methods', 'POST, OPTIONS')
            ->assertHeader('Access-Control-Allow-Headers', 'Content-Type, Accept, X-Requested-With');

        // What the copy-paste AJAX form sends
        $data = [
            'name' => 'Ajax Person', 'phone' => '+971 50 222 3333', 'email' => 'ajax@example.com', 'service' => 'Implants',
            'message' => 'Hi', '_hp' => '', 'utm_source' => 'google', 'utm_campaign' => 'implants-dubai', 'gclid' => 'Cj0-ajax',
            'landing_page_url' => 'https://offer.alnoor.ae/implants?utm_source=google', 'referrer' => 'https://www.google.com/',
        ];
        $this->ajax($dashboard, $data)->assertCreated()
            ->assertExactJson(['ok' => true, 'message' => 'Thank you. We will be in touch shortly.', 'duplicate' => false])
            ->assertHeader('Access-Control-Allow-Origin', '*');

        $lead = LeadDashboardLead::sole();
        $this->assertSame(['Ajax Person', '+971 50 222 3333', 'ajax@example.com', 'Implants', 'Hi', 'google', 'implants-dubai', 'Cj0-ajax', 'https://offer.alnoor.ae/implants?utm_source=google', 'https://www.google.com/'],
            [$lead->name, $lead->phone, $lead->email, $lead->service_interest, $lead->comments, $lead->utm_source, $lead->utm_campaign, $lead->gclid, $lead->landing_page_url, $lead->referrer]);
        $this->assertNull($lead->extra, 'nothing left over');
        $this->assertSame(1, $login->notifications()->count());

        // Pressing Send twice: saved once, still a readable success
        $this->ajax($dashboard, $data)->assertOk()->assertJson(['ok' => true, 'duplicate' => true])->assertHeader('Access-Control-Allow-Origin', '*');
        // Validation message the form can show
        $this->ajax($dashboard, ['name' => 'No contact'])->assertStatus(422)
            ->assertJson(['ok' => false, 'message' => 'Enter an email address or phone number.'])
            ->assertHeader('Access-Control-Allow-Origin', '*');
        // Bot filled the hidden field: same answer, nothing saved
        $this->ajax($dashboard, [...$data, 'email' => 'bot@spam.test', '_hp' => 'spam'])->assertCreated()->assertJson(['ok' => true]);
        $this->assertSame(1, LeadDashboardLead::count());

        // Unknown key and rate limit answers are readable by the page too
        $this->ajax($dashboard, $data, token: str_repeat('a', 40))->assertNotFound()->assertHeader('Access-Control-Allow-Origin', '*');
        config(['lead_dashboards.rate_limit_per_minute' => 1]);
        \Illuminate\Support\Facades\RateLimiter::clear(md5('lead-intake' . '127.0.0.1|' . $dashboard->intake_token));
        $this->ajax($dashboard, [...$data, 'email' => 'second@example.com']);
        $this->ajax($dashboard, [...$data, 'email' => 'third@example.com'])->assertStatus(429)->assertHeader('Access-Control-Allow-Origin', '*');
    }

    public function test_restricted_dashboard_allows_ajax_only_from_its_landing_page_origins(): void
    {
        [$dashboard] = $this->dashboard('Clinic', ['restrict_to_landing_pages' => true]);

        $this->preflight($dashboard, 'https://offer.alnoor.ae')->assertNoContent()
            ->assertHeader('Access-Control-Allow-Origin', 'https://offer.alnoor.ae')
            ->assertHeader('Vary', 'Origin');
        $this->preflight($dashboard, 'https://evil.example')->assertNoContent()->assertHeaderMissing('Access-Control-Allow-Origin');

        $this->ajax($dashboard, ['name' => 'Evil', 'email' => 'e@example.com'], 'https://evil.example')
            ->assertForbidden()->assertHeaderMissing('Access-Control-Allow-Origin');
        $this->ajax($dashboard, ['name' => 'Good', 'email' => 'g@example.com'], 'https://www.offer.alnoor.ae')
            ->assertCreated()->assertHeader('Access-Control-Allow-Origin', 'https://www.offer.alnoor.ae');

        $this->assertSame(['Good'], LeadDashboardLead::pluck('name')->all());
    }

    public function test_only_web_addresses_are_kept_as_landing_page_and_referrer(): void
    {
        [$dashboard, $login] = $this->dashboard();
        $this->intake($dashboard, ['name' => 'X', 'email' => 'x@example.com', 'landing_page_url' => 'javascript:alert(1)', 'referrer' => 'data:text/html,hi'])->assertCreated();

        $lead = LeadDashboardLead::sole();
        $this->assertNull($lead->landing_page_url);
        $this->assertNull($lead->referrer);

        // Older rows or imports with something odd are shown as text, never as a link
        $lead->forceFill(['landing_page_url' => 'javascript:alert(1)'])->saveQuietly();
        $this->actingAs($login, 'lead_dashboard');
        $this->get(route('lead-portal.leads.index', [$dashboard->slug, 'lead' => $lead->id]))->assertOk()->assertDontSee('href="javascript:', false);
    }

    public function test_intake_requires_an_email_or_phone_and_validates_them(): void
    {
        [$dashboard] = $this->dashboard();

        $this->intake($dashboard, ['name' => 'No Contact'])->assertStatus(422)->assertJsonPath('ok', false)->assertJsonPath('message', 'Enter an email address or phone number.');
        $this->intake($dashboard, ['name' => 'Bad', 'email' => 'not-an-email'])->assertStatus(422)->assertJsonValidationErrors('email');
        $this->intake($dashboard, ['name' => 'Bad', 'phone' => 'call me'])->assertStatus(422)->assertJsonValidationErrors('phone');
        $this->assertSame(0, LeadDashboardLead::count());

        // A plain HTML form is sent to the thank-you page with the reason
        $this->intake($dashboard, ['name' => 'No Contact'], [])
            ->assertRedirect(route('lead-intake.thanks', ['token' => $dashboard->intake_token, 'error' => 'Enter an email address or phone number.']));
        $this->get(route('lead-intake.thanks', ['token' => $dashboard->intake_token, 'error' => 'Enter an email address or phone number.']))
            ->assertOk()->assertSee('Please check your details');
    }

    public function test_honeypot_submissions_are_answered_but_dropped(): void
    {
        [$dashboard, $login] = $this->dashboard();

        $this->intake($dashboard, ['name' => 'Bot', 'email' => 'bot@spam.test', '_hp' => 'http://spam.test'])->assertCreated()->assertJson(['ok' => true]);
        $this->intake($dashboard, ['name' => 'Bot', 'email' => 'bot@spam.test', 'website_url' => 'x'])->assertCreated();

        $this->assertSame(0, LeadDashboardLead::count());
        $this->assertSame(0, $login->notifications()->count());
    }

    public function test_double_submits_are_saved_once(): void
    {
        [$dashboard, $login] = $this->dashboard();
        $data = ['name' => 'Omar', 'email' => 'omar@example.com', 'phone' => '+971501112233', 'message' => 'Hello'];

        $this->intake($dashboard, $data)->assertCreated()->assertJsonPath('duplicate', false);
        $this->intake($dashboard, $data)->assertOk()->assertJsonPath('duplicate', true);
        // Same person, different formatting and case: still the same submission
        $this->intake($dashboard, ['name' => 'OMAR', 'email' => 'Omar@Example.com', 'phone' => '+971 50 111 2233', 'message' => 'Hello'])->assertJsonPath('duplicate', true);
        $this->assertSame(1, LeadDashboardLead::count());
        $this->assertSame(1, $login->notifications()->count());

        // A different message is a new lead
        $this->intake($dashboard, [...$data, 'message' => 'Second question'])->assertCreated();
        $this->assertSame(2, LeadDashboardLead::count());

        // After the window the same submission counts again
        \Illuminate\Support\Facades\Cache::flush();
        $this->travel(31)->minutes();
        $this->intake($dashboard, $data)->assertCreated();
        $this->assertSame(3, LeadDashboardLead::count());
    }

    public function test_the_same_enquiry_sent_again_updates_the_first_lead(): void
    {
        [$dashboard] = $this->dashboard();
        // The landing page refused the number (no full number yet): the script sends what was typed
        $this->intake($dashboard, ['name' => 'Shellah', 'email' => 'shellah@example.com', 'phone' => '+97177123', 'message' => 'I want customers'])->assertCreated();
        // Fixed and sent again: the same lead, now with the right number
        $this->intake($dashboard, ['name' => 'Shellah', 'email' => 'shellah@example.com', 'phone' => '+971501234571', 'message' => 'I want customers', 'leadsource' => 'ChatGPT-Ads'])
            ->assertOk()->assertJsonPath('duplicate', true);
        $lead = LeadDashboardLead::sole();
        $this->assertSame('+971501234571', $lead->phone);
        $this->assertSame('ChatGPT-Ads', $lead->url_lead_source);
        $this->assertSame('Sent the form again: Phone, Lead source channel updated', LeadDashboardActivity::where('lead_id', $lead->id)->latest('id')->value('description'));

        // Once someone has updated the lead, a resend only fills its blanks
        $lead->forceFill(['first_viewed_at' => now(), 'phone' => '+971 50 000 0000'])->saveQuietly();
        $this->intake($dashboard, ['name' => 'Shellah N', 'email' => 'shellah@example.com', 'phone' => '+971509999999', 'message' => 'I want customers', 'service' => 'SEO'])->assertOk();
        $lead->refresh();
        $this->assertSame(['+971 50 000 0000', 'Shellah', 'SEO'], [$lead->phone, $lead->name, $lead->service_interest]);
        $this->assertSame(1, LeadDashboardLead::count());

        // Without a phone list entry filled, the script falls back to the phone box (with its country code)
        $this->get($dashboard->snippetUrl())->assertSee('iti__selected-dial-code', false)->assertSee('function telNumber', false);

        // HubSpot forms draw inside an iframe: the script reads HubSpot's own "submitted" message instead
        $this->get($dashboard->snippetUrl())->assertSee("m.type !== 'hsFormCallback'", false)->assertSee("m.eventName !== 'onFormSubmit'", false);
    }

    public function test_intake_keeps_the_visitors_journey_and_the_sheet_shows_it(): void
    {
        [$dashboard, $login] = $this->dashboard();
        $now = now()->getTimestampMs();
        $visit = [
            'first_seen' => $now - 600000, 'first_page' => 'https://offer.alnoor.ae/', 'visits' => 2,
            'pages' => [
                ['url' => 'https://offer.alnoor.ae/', 'title' => 'Al Noor Clinic', 'at' => $now - 600000],
                ['url' => 'https://offer.alnoor.ae/prices', 'title' => 'Implant prices <b>2026</b>', 'at' => $now - 120000],
                ['url' => 'javascript:alert(1)', 'title' => 'Bad'],
                ['url' => 'https://offer.alnoor.ae/implants', 'title' => 'Implants', 'at' => $now - 5000],
            ],
            'on_page' => 95, 'screen' => '390x844', 'language' => 'en-AE', 'timezone' => 'Asia/Dubai', 'extra_key' => 'dropped',
        ];
        $this->intake($dashboard, ['name' => 'Rana', 'phone' => '+971501112233', '_visit' => json_encode($visit)], ['Accept' => 'application/json',
            'User-Agent' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Mobile/15E148 Safari/604.1'])->assertCreated();

        $lead = LeadDashboardLead::sole();
        $kept = $lead->extra['visit'];
        $this->assertSame(['https://offer.alnoor.ae/', 'https://offer.alnoor.ae/prices', 'https://offer.alnoor.ae/implants'], array_column($kept['pages'], 'url'));
        $this->assertSame('Implant prices 2026', $kept['pages'][1]['title']);
        $this->assertSame([2, 95, '390x844', 'Asia/Dubai'], [$kept['visits'], $kept['on_page'], $kept['screen'], $kept['timezone']]);
        $this->assertArrayNotHasKey('extra_key', $kept);
        $this->assertArrayNotHasKey('fields', $lead->extra);   // never kept as a form answer
        $this->assertSame(['device' => 'Mobile', 'browser' => 'Safari', 'os' => 'iOS'], \App\Services\LeadDashboard\LeadVisitor::device($lead->user_agent));
        $this->assertNull(\App\Services\LeadDashboard\LeadVisitor::clean('not json'));

        // The sheet: a Visitor column, and the details with the page before the form
        $this->actingAs($login, 'lead_dashboard');
        $this->get(route('lead-portal.leads.index', $dashboard->slug))->assertOk()->assertSee('Visitor')->assertSee('Mobile · 3 pages');
        Volt::test('lead-portal.leads.index', ['slug' => $dashboard->slug])->call('showVisitor', $lead->id)
            ->assertSeeInOrder(['Visitor details', 'Rana', 'Mobile', 'iOS', 'Safari', 'Last page before the form', 'Implant prices 2026', 'Pages they opened', 'Al Noor Clinic', 'Implants', 'Form sent here'])
            ->assertSee('10 minutes')->assertSee('1 min 35 sec');

        // Another dashboard's login cannot open it
        [$other, $otherLogin] = $this->dashboard('Other Clinic');
        $this->actingAs($otherLogin, 'lead_dashboard');
        Volt::test('lead-portal.leads.index', ['slug' => $other->slug])->call('showVisitor', $lead->id)->assertSet('visitorId', null)->assertDontSee('Implant prices');
    }

    public function test_intake_rejects_unknown_tokens_and_is_rate_limited(): void
    {
        [$dashboard] = $this->dashboard();
        $this->postJson('/lead-intake/' . str_repeat('a', 40), ['name' => 'X', 'email' => 'x@example.com'])->assertNotFound();

        config(['lead_dashboards.rate_limit_per_minute' => 2]);
        $this->intake($dashboard, ['name' => 'One', 'email' => 'one@example.com'])->assertCreated();
        $this->intake($dashboard, ['name' => 'Two', 'email' => 'two@example.com'])->assertCreated();
        $this->intake($dashboard, ['name' => 'Three', 'email' => 'three@example.com'])->assertStatus(429);
        $this->assertSame(2, LeadDashboardLead::count());
    }

    public function test_dashboard_can_accept_leads_only_from_its_landing_pages(): void
    {
        [$dashboard] = $this->dashboard('Clinic', ['restrict_to_landing_pages' => true]);

        $this->intake($dashboard, ['name' => 'X', 'email' => 'x@example.com'], ['Accept' => 'application/json', 'Origin' => 'https://evil.example'])->assertForbidden();
        $this->intake($dashboard, ['name' => 'Y', 'email' => 'y@example.com'], ['Accept' => 'application/json', 'Origin' => 'https://www.offer.alnoor.ae'])->assertCreated();
        $this->intake($dashboard, ['name' => 'Z', 'email' => 'z@example.com', 'landing_page_url' => 'https://sub.offer.alnoor.ae/x'])->assertCreated();
        $this->assertSame(2, LeadDashboardLead::count());
    }

    public function test_plain_form_redirects_only_to_its_landing_pages(): void
    {
        [$dashboard] = $this->dashboard();

        $this->intake($dashboard, ['name' => 'A', 'email' => 'a@example.com', 'redirect_to' => 'https://offer.alnoor.ae/thank-you'], [])
            ->assertRedirect('https://offer.alnoor.ae/thank-you');
        $this->intake($dashboard, ['name' => 'B', 'email' => 'b@example.com', 'redirect_to' => 'https://evil.example/phish'], [])
            ->assertRedirect(route('lead-intake.thanks', $dashboard->intake_token));
        $this->get(route('lead-intake.thanks', $dashboard->intake_token))->assertOk()->assertSee('Thank you');
    }

    public function test_admin_lists_the_existing_form_fields_and_the_script_uses_them(): void
    {
        [$dashboard] = $this->dashboard();
        $this->actingAs($this->admin);

        $component = Volt::test('lead-dashboards.show', ['leadDashboard' => $dashboard->id])
            // A new dashboard starts with a suggested list, not yet saved
            ->assertSet('fields', LeadDashboard::DEFAULT_FIELD_MAP)
            ->assertSet('fieldsSaved', false)
            ->set('fields', [
                ['field' => 'form_fields[name]', 'as' => 'name'],
                ['field' => 'form_fields[email]', 'as' => 'email'],
                ['field' => 'form_fields[budget]', 'as' => 'extra'],
            ])
            ->call('addField')
            ->set('fields.3.field', 'mobile')
            ->set('fields.3.as', 'phone')
            ->call('addField')                       // left empty: dropped on save
            ->call('removeField', 1)                 // email removed
            ->call('saveFields')
            ->assertHasNoErrors()
            ->assertSet('fieldsSaved', true);

        $this->assertSame([
            ['field' => 'form_fields[name]', 'as' => 'name'],
            ['field' => 'form_fields[budget]', 'as' => 'extra'],
            ['field' => 'mobile', 'as' => 'phone'],
        ], $dashboard->fresh()->field_map);

        // The one-line script on the landing page carries the list (no change to the page needed)
        $this->get($dashboard->snippetUrl())->assertOk()
            ->assertSee('var FIELDS = [{"field":"form_fields[name]","as":"name"},{"field":"form_fields[budget]","as":"extra"},{"field":"mobile","as":"phone"}], FORM = "";', false)
            ->assertHeader('Cache-Control', 'max-age=60, public');
        $this->get(route('lead-dashboards.show', $dashboard))->assertOk()
            ->assertSeeInOrder(["Use the landing page's own form", 'Recommended', 'Save fields', '<script src=&quot;' . $dashboard->snippetUrl() . '&quot; async></script>'], false);

        // What the script then sends for that form
        // (the script names other answers after the field's inner name: form_fields[budget] → budget)
        $this->intake($dashboard, ['name' => 'Rania', 'phone' => '+971500001111', 'extra' => ['budget' => '2M+', 'number' => '3 bedrooms']])->assertCreated();
        $lead = LeadDashboardLead::sole();
        $this->assertSame(['Rania', '+971500001111'], [$lead->name, $lead->phone]);
        $this->assertSame(['budget' => '2M+', 'number' => '3 bedrooms'], $lead->extra['fields'], 'other answers keep their own names, never become phone etc.');

        // Clearing the list puts the script back to its no-list behaviour
        $component->set('fields', [])->call('saveFields')->assertHasNoErrors();
        $this->assertNull($dashboard->fresh()->field_map);
        $this->get($dashboard->snippetUrl())->assertSee('var FIELDS = [], FORM = "";', false);
    }

    public function test_admin_checks_a_landing_page_and_fills_the_field_list_from_its_form(): void
    {
        [$dashboard] = $this->dashboard('Convertly', ['landing_pages' => [], 'field_map' => [['field' => 'audit-name', 'as' => 'name'], ['field' => 'audit-email', 'as' => 'email']]]);
        $this->actingAs($this->admin);
        \App\Services\LeadDashboard\LandingPageChecker::$resolver = fn (string $host) => match ($host) {
            'lp.convertly.test' => ['93.184.216.34'],
            'sneaky.test' => ['10.0.0.5'],
            default => [],
        };

        // Like convertly.ae's page: the same form twice, its own spam trap, a visible phone and a full one with the country code
        $form = fn (int $n) => '<form action="thankyou.php" method="post" class="contact-form"><input type="hidden" name="leadsource" value="">'
            . '<input type="text" name="website" style="display:none;" tabindex="-1"><input type="text" name="full_name" required>'
            . '<input type="text" name="email" required><input type="tel" id="phone' . $n . '" name="phone_number" required>'
            . '<input type="hidden" name="full_phone_number" value=""><textarea name="message" required></textarea>'
            . '<button type="submit">Submit</button></form>';
        $page = '<html><body><form role="search"><input name="q"></form>' . $form(1) . $form(2)
            . '<script src="https://crm.test/lead-intake/' . $dashboard->intake_token . '/snippet.js" async></script></body></html>';
        Http::fake([
            'http://lp.convertly.test/offer' => Http::response('', 301, ['Location' => '/offer/']),
            'http://lp.convertly.test/offer/' => Http::response($page, 200, ['Content-Type' => 'text/html; charset=UTF-8']),
        ]);

        // Added as a landing page of the dashboard (redirect followed) and checked
        $component = Volt::test('lead-dashboards.show', ['leadDashboard' => $dashboard->id])
            ->set('checkUrl', 'http://lp.convertly.test/offer')->call('addPage')->assertHasNoErrors();
        $this->assertSame(['http://lp.convertly.test/offer'], $dashboard->fresh()->landing_pages);
        $check = $component->get('checks')[0];
        $this->assertTrue($check['ok']);
        $this->assertSame('http://lp.convertly.test/offer/', $check['url'], 'redirect followed');
        $this->assertSame('installed', $check['snippet']);
        $this->assertSame(['audit-name', 'audit-email'], $check['missing']);

        [$search, $contact] = $check['forms'];
        $this->assertFalse($search['lead_form']);
        $this->assertSame([2, 3], $contact['numbers'], 'the repeated form is shown once');
        $this->assertFalse($contact['matches'], 'the saved list does not fit: nothing would be sent');
        $this->assertSame([
            ['field' => 'full_name', 'as' => 'name'],
            ['field' => 'email', 'as' => 'email'],
            ['field' => 'full_phone_number', 'as' => 'phone'],
            ['field' => 'message', 'as' => 'message'],
        ], $contact['suggested'], 'no spam trap, no hidden lead source, the phone with its country code');
        $component->assertSee('Not in the field list yet')->assertSee('1 form</strong> found is not in the field list yet', false)
            ->assertSee('1. Your landing pages')->assertSee('2. The fields to send');

        // Added to the list (another page's rows stay), saved, and the script carries it
        $component->call('useCheckedFields', 0, 2)->assertSet('fieldsSaved', false)->assertSee('Added 4 fields to the list')
            ->call('saveFields')->assertHasNoErrors();
        $this->assertSame(['audit-name', 'audit-email', 'full_name', 'email', 'full_phone_number', 'message'], array_column($dashboard->fresh()->field_map, 'field'));
        $component->assertSee('In the field list: its leads come here')->assertSee('Every form found is in the field list.')
            ->assertSee('On: Form 1')->assertSee('Not on any checked page');
        $this->assertTrue($component->call('checkPage', 0)->get('checks')[0]['forms'][1]['matches']);

        // A second page with another dashboard's script; Check all pages reads both
        Http::fake(['http://lp.convertly.test/other' => Http::response('<form><input name="email" type="email"></form><script src="/lead-intake/' . str_repeat('a', 40) . '/snippet.js"></script>', 200, ['Content-Type' => 'text/html'])]);
        $component->set('checkUrl', 'http://lp.convertly.test/other')->call('addPage');
        $this->assertSame('other_key', $component->get('checks')[1]['snippet']);
        $component->call('checkAllPages');
        $this->assertCount(2, $component->get('checks'));
        $component->assertSee('Page 1 · Form 1');

        // Removing a page takes it off the dashboard; the other page's result moves up
        $component->call('removePage', 0);
        $this->assertSame(['http://lp.convertly.test/other'], $dashboard->fresh()->landing_pages);
        $this->assertSame('other_key', $component->get('checks')[0]['snippet']);

        // Addresses that are not public websites are never fetched
        foreach (['http://127.0.0.1/admin', 'http://localhost/', 'http://sneaky.test/', 'http://lp.convertly.test:8080/', 'ftp://lp.convertly.test/', 'http://nowhere.test/'] as $url) {
            $this->assertFalse(\App\Services\LeadDashboard\LandingPageChecker::check($dashboard, $url)['ok'], $url);
        }
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '127.0.0.1') || str_contains($request->url(), 'sneaky') || str_contains($request->url(), 'localhost'));
        \App\Services\LeadDashboard\LandingPageChecker::$resolver = null;
    }

    public function test_field_list_is_validated(): void
    {
        [$dashboard] = $this->dashboard();
        $this->actingAs($this->admin);
        $component = Volt::test('lead-dashboards.show', ['leadDashboard' => $dashboard->id]);

        $component->set('fields', [['field' => 'name', 'as' => 'name'], ['field' => 'notes', 'as' => 'message']])
            ->call('saveFields')->assertHasErrors('fields');
        $component->set('fields', [['field' => 'email', 'as' => 'email'], ['field' => 'email', 'as' => 'extra']])
            ->call('saveFields')->assertHasErrors('fields.1.field');
        $component->set('fields', [['field' => 'em"ail</script>', 'as' => 'email']])
            ->call('saveFields')->assertHasErrors('fields.0.field');
        $component->set('fields', [['field' => 'email', 'as' => 'password']])
            ->call('saveFields')->assertHasErrors('fields.0.as');
        $component->set('fields', [['field' => 'email', 'as' => 'email']])->set('formSelector', '<script>')
            ->call('saveFields')->assertHasErrors('formSelector');
        $component->set('formSelector', '');

        // Email and phone swapped (as happened on a live page): every lead would be refused, so it is not saved
        $component->set('fields', [['field' => 'full_name', 'as' => 'name'], ['field' => 'email', 'as' => 'phone'], ['field' => 'full_phone_number', 'as' => 'email']])
            ->call('saveFields')->assertHasErrors(['fields.1.as', 'fields.2.as'])->assertSee('looks like the email field');
        $component->set('fields', [['field' => 'your-email', 'as' => 'name'], ['field' => 'whatsapp', 'as' => 'phone']])
            ->call('saveFields')->assertHasErrors('fields.0.as');
        // Names that only look alike are fine
        $component->set('fields', [['field' => 'email', 'as' => 'email'], ['field' => 'hotel', 'as' => 'extra'], ['field' => 'email_or_phone', 'as' => 'email']])
            ->call('saveFields')->assertHasNoErrors();
        $dashboard->update(['field_map' => null]);

        $this->assertNull($dashboard->fresh()->field_map);
    }

    public function test_snippet_is_served_for_active_dashboards(): void
    {
        [$dashboard] = $this->dashboard();

        $this->get($dashboard->snippetUrl())->assertOk()
            ->assertHeader('Content-Type', 'application/javascript; charset=utf-8')
            ->assertSee(json_encode($dashboard->intakeUrl(), JSON_UNESCAPED_SLASHES), false)
            ->assertSee('"gclid"', false)
            ->assertDontSee('__ENDPOINT__', false);
        $this->call('OPTIONS', route('lead-intake.store', $dashboard->intake_token))->assertNoContent()->assertHeader('Access-Control-Allow-Origin', '*');

        $dashboard->update(['is_active' => false]);
        $this->get($dashboard->snippetUrl())->assertNotFound();
    }

    public function test_new_leads_are_emailed_only_when_a_mailer_is_configured(): void
    {
        Notification::fake();
        [$dashboard, $login] = $this->dashboard('Clinic', ['notify_emails' => ['sales@clinic.ae']]);

        config(['mail.default' => 'log']);
        $this->intake($dashboard, ['name' => 'First', 'email' => 'first@example.com'])->assertCreated();
        Notification::assertSentTo($login, NewLeadReceived::class, fn ($n, $channels) => $channels === ['database']);
        Notification::assertSentOnDemandTimes(NewLeadReceived::class, 0);

        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => 'smtp.example.com']);
        $this->intake($dashboard, ['name' => 'Second', 'email' => 'second@example.com'])->assertCreated();
        Notification::assertSentOnDemand(NewLeadReceived::class, fn ($n, $channels, $notifiable) => $channels === ['mail'] && $notifiable->routes['mail'] === 'owner@clinic.ae');
        Notification::assertSentOnDemand(NewLeadReceived::class, fn ($n, $channels, $notifiable) => $notifiable->routes['mail'] === 'sales@clinic.ae');
    }

    // ---------------------------------------------------------------- client dashboard

    public function test_client_updates_the_leads_sheet_in_place_and_the_history_records_it(): void
    {
        [$dashboard, $login] = $this->dashboard();
        $lead = $this->lead($dashboard, ['name' => 'Huda', 'origin' => 'form', 'first_viewed_at' => null]);
        $this->actingAs($login, 'lead_dashboard');

        // The sheet's headings, in its order
        $page = $this->get(route('lead-portal.leads.index', $dashboard->slug))->assertOk()->assertSee('NEW');
        // (No Lead Source (URL) or Interested in (Service Type) column: they stay in the filters, exports and Reports)
        $page->assertSeeInOrder(['Date', 'Name', 'Phone', 'Email ID', 'Lead Source', 'Lead Source Channel', 'Any Other Comments',
            'Assigned To (Sales Person)', 'Leads Quality (MQL)', 'SQL', 'Status or Comments from Sales', 'Converted (Yes No)',
            'Followup Required', '1st Followup Date', 'Status', '2nd Followup Date', 'Status']);

        $sheet = Volt::test('lead-portal.leads.index', ['slug' => $dashboard->slug]);
        foreach ([
            ['quality', 'qualified'], ['sql_status', 'qualified'], ['followup1_date', today()->toDateString()],
            ['sales_comments', 'Called, wants a visit on Sunday'], ['service_interest', 'Botox'],
        ] as [$field, $value]) {
            $this->assertTrue($sheet->call('saveCell', $lead->id, $field, $value)->effects['returns'][0] ?? false, $field);
        }
        $this->assertTrue($sheet->call('saveCell', $lead->id, 'converted', 'yes')->effects['returns'][0]);

        $lead->refresh();
        $this->assertSame(['qualified', 'qualified', 'yes', 'Botox'], [$lead->quality, $lead->sql_status, $lead->converted, $lead->service_interest]);
        $this->assertSame('Called, wants a visit on Sunday', $lead->sales_comments);
        $this->assertSame('won', $lead->status, 'Converted = Yes');
        $this->assertNotNull($lead->first_viewed_at, 'no longer NEW once worked');

        // Values the sheet does not allow are refused (and the page puts the old value back)
        foreach ([['quality', 'sales_qualified'], ['sql_status', 'yes'], ['converted', 'maybe'], ['lead_source', 'Carrier pigeon'], ['email', 'not-an-email'], ['followup2_date', '31/02/2025'], ['status', 'won'], ['deal_value', '5']] as [$field, $value]) {
            $this->assertFalse($sheet->call('saveCell', $lead->id, $field, $value)->effects['returns'][0], "$field = $value");
        }
        $this->assertSame('qualified', $lead->fresh()->quality);

        $history = LeadDashboardActivity::where('lead_id', $lead->id)->oldest('id')->get();
        $this->assertCount(6, $history);
        $this->assertSame('Qualified', $history[0]->changes['quality']['to']);
        $this->assertSame('Qualified', $history[1]->changes['sql_status']['to']);
        $this->assertSame('client', $history[0]->actor_type);
        $this->assertSame($login->name, $history[0]->actor_name);
        $this->assertSame('Yes', $history[5]->changes['converted']['to']);

        // Converted = No closes it (no follow-up reminders); In Progress opens it again
        $sheet->call('saveCell', $lead->id, 'converted', 'no');
        $this->assertSame('lost', $lead->fresh()->status);
        $sheet->call('saveCell', $lead->id, 'converted', 'in_progress');
        $this->assertSame('contacted', $lead->fresh()->status);

        // The old lead page address still works
        $this->get(route('lead-portal.leads.show', [$dashboard->slug, $lead->id]))->assertRedirect(route('lead-portal.leads.index', [$dashboard->slug, 'lead' => $lead->id]));
    }

    public function test_quality_and_sql_use_the_sheets_options(): void
    {
        [$dashboard, $login] = $this->dashboard();
        $a = $this->lead($dashboard, ['name' => 'Marketing Only', 'quality' => 'qualified']);
        $b = $this->lead($dashboard, ['name' => 'Sales Ready', 'quality' => 'qualified', 'sql_status' => 'qualified']);
        $c = $this->lead($dashboard, ['name' => 'Not For Us', 'quality' => 'non_qualified', 'sql_status' => 'non_qualified', 'converted' => 'no']);
        $this->actingAs($login, 'lead_dashboard');

        $this->assertSame(['qualified' => 'Qualified', 'non_qualified' => 'Non Qualified'], LeadDashboardLead::dropdowns()['quality']);
        $this->assertSame(['qualified' => 'Qualified', 'non_qualified' => 'Non Qualified'], LeadDashboardLead::dropdowns()['sql_status']);
        $this->assertSame(['Yes', 'No', 'In Progress', 'Future Prospect'], array_values(LeadDashboardLead::dropdowns()['converted']));
        $this->assertSame(['Form Enquiry', 'Whatsapp', 'Phone Call', 'Email', 'Online Chat Widget'], array_values(LeadDashboardLead::dropdowns()['lead_source']));

        $kpis = \App\Services\LeadDashboard\LeadStats::for($dashboard->id, '30')['kpis'];
        $this->assertSame([3, 2, 1, 1, 0, 1], [$kpis['total'], $kpis['mql'], $kpis['non_qualified'], $kpis['sql'], $kpis['converted'], $kpis['converted_no']]);

        Volt::test('lead-portal.leads.index', ['slug' => $dashboard->slug])
            ->set('sql', 'qualified')->assertSee('Sales Ready')->assertDontSee('Marketing Only')
            ->set('sql', '')->set('quality', 'non_qualified')->assertSee('Not For Us')->assertDontSee('Sales Ready');

        $this->get(route('lead-portal.home', $dashboard->slug))->assertOk()
            ->assertSee('Leads Quality (MQL): Qualified')->assertSee('SQL: Qualified')->assertSee('Converted: Yes')->assertSee('By Assigned To (Sales Person)');

        // Ticked leads set together
        Volt::test('lead-portal.leads.index', ['slug' => $dashboard->slug])->set('selected', [(string) $a->id, (string) $b->id])->call('bulkSet', 'followup_required', 'yes');
        $this->assertSame(2, LeadDashboardLead::where('followup_required', 'yes')->count());
    }

    public function test_each_landing_page_lead_gets_a_channel(): void
    {
        [$dashboard, $login] = $this->dashboard();
        $post = fn (string $name, array $extra) => $this->intake($dashboard, ['name' => $name, 'email' => mb_strtolower(str_replace(' ', '', $name)) . '@example.com', ...$extra])->assertCreated();

        $post('Ads Untagged', ['gclid' => 'Cj0-auto-tagging']);                                  // Google Ads auto-tagging, no UTMs
        $post('Ads Tagged', ['utm_source' => 'facebook', 'utm_medium' => 'paid_social', 'utm_campaign' => 'villas-nov']);
        $post('Searcher', ['referrer' => 'https://www.google.com/', 'landing_page_url' => 'https://offer.alnoor.ae/']);
        $post('Typed It', ['landing_page_url' => 'https://offer.alnoor.ae/']);                 // like Abdul Basit Baig: nothing to go on
        $post('From Insta Post', ['fbclid' => 'IwAR-x']);
        $this->lead($dashboard, ['name' => 'Walk In', 'origin' => 'manual']);

        $channels = LeadDashboardLead::pluck('channel', 'name')->all();
        $this->assertSame([
            'Ads Untagged' => 'Google Ads', 'Ads Tagged' => 'Meta Ads', 'Searcher' => 'Organic search',
            'Typed It' => 'Direct', 'From Insta Post' => 'Facebook / Instagram', 'Walk In' => null,
        ], $channels);
        $this->assertSame('Added by hand', LeadDashboardLead::where('name', 'Walk In')->sole()->channelLabel());
        $this->assertSame('villas-nov', LeadDashboardLead::where('name', 'Ads Tagged')->sole()->channelDetail());

        $byChannel = \App\Services\LeadDashboard\LeadStats::for($dashboard->id, '30')['byChannel']->pluck('total', 'label')->all();
        $this->assertSame(1, $byChannel['Google Ads']);
        $this->assertSame(1, $byChannel['Added by hand / imported']);

        $this->actingAs($login, 'lead_dashboard');
        $this->get(route('lead-portal.home', $dashboard->slug))->assertSee('By channel');
        Volt::test('lead-portal.leads.index', ['slug' => $dashboard->slug])
            ->assertSee('Google Ads')->assertSee('Organic search')
            ->set('channel', 'Direct')->assertSee('Typed It')->assertDontSee('Ads Untagged')
            ->set('channel', 'none')->assertSee('Walk In')->assertDontSee('Typed It');
        $this->get(route('lead-portal.leads.index', [$dashboard->slug, 'lead' => LeadDashboardLead::where('name', 'Typed It')->sole()->id]))
            ->assertSee('No ad click ID, no UTM tags and no referring website');

        $csv = $this->get(route('lead-portal.export', [$dashboard->slug, 'csv']))->streamedContent();
        $this->assertStringContainsString('Channel', strtok($csv, "\n"));
        $this->assertStringContainsString('Google Ads', $csv);
    }

    public function test_the_links_leadsource_tag_fills_lead_source_url(): void
    {
        [$dashboard, $login] = $this->dashboard();

        // Sent by the snippet from ?leadsource= (kept for 90 days); the sheet's own Lead Source stays Form Enquiry
        $this->intake($dashboard, ['name' => 'From ChatGPT', 'email' => 'gpt@example.com', 'leadsource' => 'ChatGPT-Ads'])->assertCreated();
        // Older script or a plain form: read from the landing page link, whatever the spelling of the tag
        $this->intake($dashboard, ['name' => 'From Google', 'email' => 'g@example.com', 'landing_page_url' => 'https://www.unitedseo.ae/lp/google-ads?LeadSource=Google%20Ads&utm_source=google'])->assertCreated();
        $this->intake($dashboard, ['name' => 'No Tag', 'email' => 'n@example.com', 'landing_page_url' => 'https://www.unitedseo.ae/lp/google-ads?utm_source=google'])->assertCreated();
        $this->lead($dashboard, ['name' => 'Walk In', 'origin' => 'manual']);

        $this->assertSame(['From ChatGPT' => 'ChatGPT-Ads', 'From Google' => 'Google Ads', 'No Tag' => null, 'Walk In' => null], LeadDashboardLead::pluck('url_lead_source', 'name')->all());
        $this->assertSame('Form Enquiry', LeadDashboardLead::where('name', 'From ChatGPT')->sole()->lead_source);
        $this->assertNull(LeadDashboardLead::where('name', 'From ChatGPT')->sole()->extra['fields']['leadsource'] ?? null);

        // The script picks the tag up from the link
        $this->get($dashboard->snippetUrl())->assertOk()->assertSee('"leadsource"', false);

        $this->actingAs($login, 'lead_dashboard');
        $walkIn = LeadDashboardLead::where('name', 'Walk In')->sole();
        Volt::test('lead-portal.leads.index', ['slug' => $dashboard->slug])
            ->assertSeeInOrder(['Lead Source', 'Lead Source Channel', 'Any Other Comments'])
            ->assertSee('ChatGPT-Ads')
            ->set('urlsource', 'ChatGPT-Ads')->assertSee('From ChatGPT')->assertDontSee('From Google')
            ->set('urlsource', 'none')->assertSee('No Tag')->assertDontSee('From ChatGPT')
            ->set('urlsource', '')->set('search', 'chatgpt')->assertSee('From ChatGPT')->assertDontSee('No Tag')
            ->call('saveCell', $walkIn->id, 'url_lead_source', 'Referral')->assertReturned(true);
        $this->assertSame('Referral', $walkIn->fresh()->url_lead_source);

        $byUrlSource = \App\Services\LeadDashboard\LeadStats::for($dashboard->id, '30')['byUrlSource']->pluck('total', 'label')->all();
        ksort($byUrlSource);
        $this->assertSame(['ChatGPT-Ads' => 1, 'Google Ads' => 1, 'No leadsource tag' => 1, 'Referral' => 1], $byUrlSource);
        $this->get(route('lead-portal.home', $dashboard->slug))->assertOk()
            ->assertSeeInOrder(['By Lead Source Channel', 'ChatGPT-Ads', '1', 'lead', 'MQL Qualified', 'Converted'])
            ->assertSee('Show as a table')->assertSee('No converted leads yet.')
            ->assertSee(e(route('lead-portal.leads.index', [$dashboard->slug, 'urlsource' => 'ChatGPT-Ads', 'from' => today()->subDays(29)->toDateString(), 'to' => today()->toDateString()])), false);

        $csv = $this->get(route('lead-portal.export', [$dashboard->slug, 'csv']))->streamedContent();
        $this->assertStringContainsString('"Lead Source (URL)","Lead Source Channel"', strtok($csv, "\n"));
        $this->assertStringContainsString('ChatGPT-Ads', $csv);
    }

    public function test_date_ranges(): void
    {
        $this->travelTo(\Carbon\Carbon::parse('2026-11-17 10:00'));
        $d = fn (string $preset) => array_map(fn ($c) => $c->toDateString(), LeadDateRange::preset($preset));

        $this->assertSame(['2026-11-11', '2026-11-17'], $d('7'));
        $this->assertSame(['2026-11-17', '2026-11-17'], $d('today'));
        $this->assertSame(['2026-11-16', '2026-11-16'], $d('yesterday'));
        $this->assertSame(['2026-11-01', '2026-11-17'], $d('this_month'));
        $this->assertSame(['2026-10-01', '2026-10-31'], $d('last_month'));
        $this->assertSame('7', LeadDateRange::match('2026-11-11', '2026-11-17'));
        $this->assertSame('custom', LeadDateRange::match('2026-11-10', '2026-11-17'));
        $this->assertSame('', LeadDateRange::match('', ''));
        // Custom dates the wrong way round are swapped; nonsense falls back to the last 7 days
        $this->assertSame(['2026-11-01', '2026-11-05'], array_map(fn ($c) => $c->toDateString(), LeadDateRange::resolve('custom', '2026-11-05', '2026-11-01')));
        $this->assertSame(['2026-11-11', '2026-11-17'], array_map(fn ($c) => $c->toDateString(), LeadDateRange::resolve('custom', '2026-02-31', null)));
        $this->assertSame(['2026-11-04', '2026-11-10'], array_map(fn ($c) => $c->toDateString(), LeadDateRange::previous(...LeadDateRange::preset('7'))));
    }

    public function test_new_leads_have_the_date_range_and_filters_with_a_summary(): void
    {
        [$dashboard, $login] = $this->dashboard();
        $this->lead($dashboard, ['name' => 'Today New', 'origin' => 'form', 'url_lead_source' => 'ChatGPT-Ads', 'quality' => 'qualified']);
        $this->lead($dashboard, ['name' => 'Today Worked', 'origin' => 'form', 'first_viewed_at' => now(), 'converted' => 'yes']);
        $this->lead($dashboard, ['name' => 'Last Week New', 'origin' => 'form', 'lead_date' => today()->subDays(5)]);
        $this->lead($dashboard, ['name' => 'Old New', 'origin' => 'form', 'lead_date' => today()->subDays(40), 'url_lead_source' => 'ChatGPT-Ads']);
        $this->actingAs($login, 'lead_dashboard');

        $page = Volt::test('lead-portal.leads.index', ['slug' => $dashboard->slug])->set('status', 'unseen')
            ->assertSee('Date range')->assertSee('Today New')->assertSee('Old New')->assertDontSee('Today Worked')
            ->set('range', '7')
            ->assertSet('from', today()->subDays(6)->toDateString())->assertSet('to', today()->toDateString())
            ->assertSee('Today New')->assertSee('Last Week New')->assertDontSee('Old New')
            ->assertViewHas('summary', fn ($s) => (int) $s->total === 2 && (int) $s->mql === 1 && (int) $s->unseen === 2)
            ->set('range', 'today')->assertSee('Today New')->assertDontSee('Last Week New')
            ->set('urlsource', 'ChatGPT-Ads')->assertSee('Today New')
            ->set('from', today()->subDays(60)->toDateString())->assertSet('range', 'custom')->assertSee('Old New')
            ->set('range', '')->assertSet('from', '')->assertSet('to', '');
        $page->assertSee('Reports for these dates');

        // All leads, with a summary of the ones on screen
        Volt::test('lead-portal.leads.index', ['slug' => $dashboard->slug])->set('range', '7')
            ->assertViewHas('summary', fn ($s) => (int) $s->total === 3 && (int) $s->won === 1);
        // Opened from a link with dates: the picker shows the matching range
        $this->get(route('lead-portal.leads.index', [$dashboard->slug, 'status' => 'unseen', 'from' => today()->subDays(6)->toDateString(), 'to' => today()->toDateString()]))
            ->assertOk()->assertSee('Today New')->assertDontSee('Old New');
    }

    public function test_reports_cover_the_last_seven_days_by_default_with_charts_and_insights(): void
    {
        $this->travelTo(now()->setTime(15, 0));
        [$dashboard, $owner] = $this->dashboard();
        $sara = LeadDashboardUser::create(['lead_dashboard_id' => $dashboard->id, 'name' => 'Sara Sales', 'username' => 'sara', 'password' => 'secret-pass-1', 'role' => 'sales_manager']);
        $make = function (string $name, int $daysAgo, array $attrs = []) use ($dashboard) {
            $lead = $this->lead($dashboard, ['name' => $name, 'origin' => 'form', 'lead_date' => today()->subDays($daysAgo), ...$attrs]);
            $lead->forceFill(['created_at' => today()->subDays($daysAgo)->setTime(10, 15)])->saveQuietly();

            return $lead;
        };
        // This week: 6 leads; ChatGPT-Ads is busy but poorly qualified, Google-Ads converts
        $make('Gpt One', 0, ['url_lead_source' => 'ChatGPT-Ads', 'quality' => 'non_qualified']);
        $make('Gpt Two', 1, ['url_lead_source' => 'ChatGPT-Ads', 'quality' => 'non_qualified']);
        $make('Gpt Three', 2, ['url_lead_source' => 'ChatGPT-Ads', 'quality' => 'non_qualified', 'owner_id' => $sara->id]);
        $make('Google One', 3, ['url_lead_source' => 'Google-Ads', 'quality' => 'qualified', 'sql_status' => 'qualified', 'converted' => 'yes', 'first_viewed_at' => today()->subDays(3)->setTime(10, 45), 'owner_id' => $sara->id]);
        $make('Google Two', 4, ['url_lead_source' => 'Google-Ads', 'quality' => 'qualified', 'sql_status' => 'qualified', 'converted' => 'yes', 'first_viewed_at' => today()->subDays(4)->setTime(10, 25)]);
        $make('Google Three', 6, ['url_lead_source' => 'Google-Ads', 'quality' => 'qualified', 'first_viewed_at' => today()->subDays(6)->setTime(12, 15)]);
        // The week before: 3 leads; and one older
        $make('Prev One', 7);
        $make('Prev Two', 9);
        $make('Prev Three', 13, ['converted' => 'yes']);
        $make('Ancient', 60);

        $report = \App\Services\LeadDashboard\LeadReport::build($dashboard->id, ...LeadDateRange::preset('7'));
        $this->assertSame(6, $report['kpis']['total']);
        $this->assertSame(3, $report['prev']['total']);
        $this->assertSame(3, $report['kpis']['mql']);
        $this->assertSame(2, $report['kpis']['won']);
        $this->assertEquals(33.3, $report['kpis']['conversion']);
        $this->assertSame(30, $report['speed']['median_minutes']);           // 10, 30 and 120 minutes
        $this->assertSame(3, $report['speed']['waiting']);
        $this->assertCount(7, $report['overTime']['buckets']);
        $this->assertSame(3, array_sum(array_column($report['overTime']['buckets'], 'prev')));
        $this->assertSame(['Leads', 'MQL Qualified', 'SQL Qualified', 'Converted'], array_column($report['funnel'], 'label'));
        $this->assertSame([6, 3, 2, 2], array_column($report['funnel'], 'value'));
        $this->assertSame(['ChatGPT-Ads' => 3, 'Google-Ads' => 3], $report['breakdowns']['url_source']->pluck('total', 'label')->sortKeys()->all());
        $this->assertSame(6, $report['arrivals']['grid'][0][10] + $report['arrivals']['grid'][1][10] + $report['arrivals']['grid'][2][10] + $report['arrivals']['grid'][3][10] + $report['arrivals']['grid'][4][10] + $report['arrivals']['grid'][5][10] + $report['arrivals']['grid'][6][10]);
        $this->assertSame(['Sara Sales' => 2, 'Not assigned' => 4], $report['team']->pluck('total', 'name')->all());
        $insights = collect($report['insights'])->pluck('text')->implode("\n");
        $this->assertStringContainsString('Leads up 100%: 6 against 3 in the previous 7 days.', $insights);
        $this->assertStringContainsString('Google-Ads converts best (Lead Source Channel): 2 of 3 leads (66.7%)', $insights);
        $this->assertStringContainsString('ChatGPT-Ads brings 50% of the leads but only 0% are qualified (MQL)', $insights);
        $this->assertStringContainsString('3 landing page leads not updated yet', $insights);

        // The page: last 7 days to start with, compared with the 7 before
        $this->actingAs($owner, 'lead_dashboard');
        $this->get(route('lead-portal.reports', $dashboard->slug))->assertOk()
            ->assertSee('Reports')->assertSee('compared with')
            ->assertSeeInOrder(['What stands out', 'Leads', 'Leads over time', 'From lead to customer', 'Where the leads stand', 'By Lead Source (URL)', 'Sales team', 'When landing page leads arrive', 'Follow-ups'])
            ->assertSee('Google-Ads converts best');
        // Reports is no longer in the menu or on the Overview (its page still opens from older links)
        $this->get(route('lead-portal.home', $dashboard->slug))->assertDontSee(route('lead-portal.reports', $dashboard->slug));

        Volt::test('lead-portal.reports', ['slug' => $dashboard->slug])
            ->assertSet('range', '7')->assertSet('from', today()->subDays(6)->toDateString())
            ->assertViewHas('report', fn ($r) => $r['kpis']['total'] === 6)
            ->set('urlsource', 'Google-Ads')->assertViewHas('report', fn ($r) => $r['kpis']['total'] === 3 && $r['kpis']['won'] === 2)
            ->call('clearFilters')
            ->set('range', 'all')->assertViewHas('report', fn ($r) => $r['kpis']['total'] === 10)
            ->set('from', today()->subDays(13)->toDateString())->assertSet('range', 'custom')->assertViewHas('report', fn ($r) => $r['kpis']['total'] === 9)
            ->set('assigned', (string) $sara->id)->assertViewHas('report', fn ($r) => $r['kpis']['total'] === 2);

        // A sales manager's report covers only their own leads, without the team table
        $this->actingAs($sara, 'lead_dashboard');
        Volt::test('lead-portal.reports', ['slug' => $dashboard->slug])
            ->assertViewHas('report', fn ($r) => $r['kpis']['total'] === 2)
            ->assertDontSee('Sales team')->assertDontSee('Gpt One');
    }

    public function test_lead_list_searches_filters_and_shows_follow_ups_due(): void
    {
        [$dashboard, $login] = $this->dashboard();
        $this->lead($dashboard, ['name' => 'Ahmed Khan', 'phone' => '+971 50 999 8888', 'utm_campaign' => 'summer', 'quality' => 'qualified']);
        $this->lead($dashboard, ['name' => 'Fatima Ali', 'status' => 'contacted', 'followup1_date' => today()->subDay()]);
        $this->lead($dashboard, ['name' => 'Old Lead', 'lead_date' => today()->subDays(60)]);
        $this->lead($dashboard, ['name' => 'Due Today', 'followup1_date' => today()]);
        $this->actingAs($login, 'lead_dashboard');

        // Today's leads count, the 60-day-old one does not
        $this->assertSame(3, \App\Services\LeadDashboard\LeadStats::for($dashboard->id, '30')['kpis']['total']);
        $this->assertSame(4, \App\Services\LeadDashboard\LeadStats::for($dashboard->id, 'all')['kpis']['total']);
        $this->assertSame(2, \App\Services\LeadDashboard\LeadStats::for($dashboard->id, '30')['kpis']['followups_due']);

        Volt::test('lead-portal.leads.index', ['slug' => $dashboard->slug])
            ->set('search', '9998888')->assertSee('Ahmed Khan')->assertDontSee('Fatima Ali')
            ->set('search', '')->set('campaign', 'summer')->assertSee('Ahmed Khan')->assertDontSee('Fatima Ali')
            ->set('campaign', '')->set('followup', 'due')->assertSee('Fatima Ali')->assertSee('Due Today')->assertDontSee('Ahmed Khan')
            ->set('followup', '')->set('from', today()->subDays(7)->toDateString())->assertDontSee('Old Lead')
            ->set('to', today()->toDateString())->assertSee('Ahmed Khan')
            ->set('from', '')->set('to', today()->subDays(30)->toDateString())->assertSee('Old Lead')->assertDontSee('Ahmed Khan')
            ->call('clearFilters')->set('quality', 'qualified')->assertSee('Ahmed Khan')->assertDontSee('Old Lead');

        Volt::test('lead-portal.leads.index', ['slug' => $dashboard->slug])
            ->set('form.name', 'Walk In')
            ->set('form.phone', '+971501234000')
            ->set('form.lead_source', 'Phone Call')
            ->call('addLead')
            ->assertHasNoErrors();
        $this->assertSame('manual', LeadDashboardLead::where('name', 'Walk In')->sole()->origin);

        // The overview has no Follow-ups due list (the sheet's Follow-up due filter has them)
        $this->get(route('lead-portal.home', $dashboard->slug))->assertOk()->assertDontSee('Follow-ups due')->assertSee('Followup Required: Yes');
    }

    // ---------------------------------------------------------------- import and export

    /** The PPC team's "Leads Tracking Sheet - Template.xlsx": one sample row, then rows with only dropdown defaults */
    private function templateXlsx(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'tpl') . '.xlsx';
        $headers = array_values(LeadDashboardLead::SHEET_COLUMNS);
        $rows = [[45660.0, 'ABC', 529999999.0, 'test@gmail.com', 'Phone Call', null, null, 'XYZ', 'Qualified', 'No', null, 'Yes', 'Yes']];
        for ($i = 0; $i < 20; $i++) {
            $rows[] = [null, null, null, null, 'Phone Call', null, null, null, 'Qualified', null, null, null, 'Yes'];
        }
        $rows[] = ['15/02/2025', 'Second Lead', '0501234567', 'second@x.com', 'whatsapp', 'SEO', 'Prefers Arabic', 'Sara', 'Non Qualified', 'Future Prospect', 'Call next month', 'In Progress', 'Yes', '20/02/2025', 'No answer', '27/02/2025', ''];
        Spreadsheet::writeXlsx($path, $headers, $rows, 'Sheet1');

        return $path;
    }

    public function test_import_reads_the_tracking_sheet_template_and_does_not_duplicate(): void
    {
        [$dashboard, $login] = $this->dashboard();
        $path = $this->templateXlsx();

        $result = LeadImporter::import($dashboard, $path, 'Leads Tracking Sheet - Template.xlsx');
        $this->assertSame(['imported' => 2, 'duplicates' => 0, 'skipped' => 20, 'errors' => []], $result);

        $abc = LeadDashboardLead::where('name', 'ABC')->sole();
        $this->assertSame('2025-01-03', $abc->lead_date->toDateString(), 'Excel date number');
        $this->assertSame('529999999', $abc->phone, 'not 5.29999999E8');
        $this->assertSame('test@gmail.com', $abc->email);
        $this->assertSame('Phone Call', $abc->lead_source);
        $this->assertSame('XYZ', $abc->assigned_to);
        $this->assertSame('qualified', $abc->quality);
        $this->assertSame('non_qualified', $abc->sql_status, 'SQL "No" from an older sheet is Non Qualified');
        $this->assertSame('yes', $abc->converted);
        $this->assertSame('yes', $abc->followup_required);
        $this->assertSame('won', $abc->status, 'Converted = Yes');
        $this->assertSame('import', $abc->origin);

        $second = LeadDashboardLead::where('name', 'Second Lead')->sole();
        $this->assertSame('2025-02-15', $second->lead_date->toDateString(), 'day first');
        $this->assertSame('Whatsapp', $second->lead_source, 'the sheet\'s spelling');
        $this->assertSame('non_qualified', $second->quality);
        $this->assertSame('future_prospect', $second->sql_status);
        $this->assertSame('in_progress', $second->converted);
        $this->assertSame('2025-02-20', $second->followup1_date->toDateString());
        $this->assertSame('No answer', $second->followup1_status, 'first "Status" column follows the 1st follow-up date');
        $this->assertSame('2025-02-27', $second->followup2_date->toDateString());
        $this->assertSame('contacted', $second->status);

        $again = LeadImporter::import($dashboard, $path, 'Leads Tracking Sheet - Template.xlsx');
        $this->assertSame(0, $again['imported']);
        $this->assertSame(2, $again['duplicates']);
        $this->assertSame(2, LeadDashboardLead::count());

        // Through the client's import screen too (CSV)
        $this->actingAs($login, 'lead_dashboard');
        $csv = UploadedFile::fake()->createWithContent('leads.csv', "Date,Name,Phone,Email ID,Lead Source\n01/03/2025,CSV Person,0509998877,csv@x.com,Email\n,,,,\n");
        Volt::test('lead-portal.leads.index', ['slug' => $dashboard->slug])
            ->set('file', $csv)
            ->call('import')
            ->assertHasNoErrors()
            ->assertSet('importResult.imported', 1);
        $this->assertSame('Email', LeadDashboardLead::where('name', 'CSV Person')->sole()->lead_source);
    }

    public function test_export_uses_the_sheet_columns_and_round_trips_through_import(): void
    {
        [$dashboard, $login] = $this->dashboard();
        $this->lead($dashboard, ['name' => 'Export Me', 'email' => 'e@x.com', 'quality' => 'qualified', 'sql_status' => 'in_progress', 'utm_campaign' => 'spring', 'lead_date' => '2025-04-01', 'followup1_status' => '=HYPERLINK("http://x")']);
        $this->lead($dashboard, ['name' => 'Lost One', 'status' => 'lost']);
        $this->actingAs($login, 'lead_dashboard');

        $csv = $this->get(route('lead-portal.export', [$dashboard->slug, 'csv', 'quality' => 'qualified']))->assertOk()->streamedContent();
        $lines = array_map('str_getcsv', array_filter(explode("\n", preg_replace('/^\xEF\xBB\xBF/', '', $csv))));
        $this->assertSame(array_values(LeadDashboardLead::SHEET_COLUMNS), array_slice($lines[0], 0, 17));
        $this->assertCount(2, $lines, 'filtered: only the qualified lead');
        $this->assertSame(['01/04/2025', 'Export Me'], array_slice($lines[1], 0, 2));
        $this->assertSame('Qualified', $lines[1][8]);
        $this->assertSame('In Progress', $lines[1][9]);
        $this->assertSame("'=HYPERLINK(\"http://x\")", $lines[1][14], 'formulas are neutralised');

        $response = $this->get(route('lead-portal.export', [$dashboard->slug, 'xlsx']))->assertOk();
        $file = $response->baseResponse->getFile()->getPathname();
        $rows = Spreadsheet::readXlsx($file);
        $this->assertSame('Date', $rows[0][0]);
        $this->assertCount(3, $rows);

        // The export imports into another dashboard as the same leads
        [$other] = $this->dashboard('Other Clinic');
        $copy = tempnam(sys_get_temp_dir(), 'exp');
        copy($file, $copy);
        $result = LeadImporter::import($other, $copy, 'export.xlsx');
        $this->assertSame(2, $result['imported']);
        $this->assertSame('lost', LeadDashboardLead::where('lead_dashboard_id', $other->id)->where('name', 'Lost One')->sole()->status);
        $this->assertSame('spring', LeadDashboardLead::where('lead_dashboard_id', $other->id)->where('name', 'Export Me')->sole()->utm_campaign);
    }

    public function test_overview_has_the_reports_date_range_and_filters_and_exports_what_it_shows(): void
    {
        [$dashboard, $login] = $this->dashboard();
        $this->lead($dashboard, ['name' => 'Google Ann', 'first_viewed_at' => now(), 'channel' => 'Google Ads', 'quality' => 'qualified', 'converted' => 'yes', 'lead_date' => today()->subDays(2), 'comments' => "Line one\nLine <two> & more"]);
        $this->lead($dashboard, ['name' => 'Meta Mo', 'first_viewed_at' => now(), 'channel' => 'Meta Ads', 'lead_date' => today()->subDays(3)]);
        $this->lead($dashboard, ['name' => 'Old Olga', 'first_viewed_at' => now(), 'channel' => 'Google Ads', 'lead_date' => today()->subDays(60)]);
        $this->lead($dashboard, ['name' => 'Fresh Form', 'origin' => 'form', 'first_viewed_at' => null]);
        $this->actingAs($login, 'lead_dashboard');

        // The menu: Overview, All Leads (with the new leads count), Activity; no Reports, New Leads or Follow-ups Due
        $page = $this->get(route('lead-portal.home', $dashboard->slug))->assertOk()
            ->assertSee('Date range')->assertSee('Custom dates')->assertSee('Export')->assertSee('Word (.docx)')
            ->assertDontSee('New Leads')->assertDontSee('Follow-ups Due');
        $this->assertMatchesRegularExpression('/All Leads<\/span>\s*<span[^>]*>1<\/span>/', $page->getContent());

        $overview = Volt::test('lead-portal.overview', ['slug' => $dashboard->slug])
            ->assertSet('range', '30')->assertSet('from', today()->subDays(29)->toDateString())
            ->assertViewHas('stats', fn ($s) => $s['kpis']['total'] === 3);
        $overview->set('channel', 'Google Ads')
            ->assertViewHas('stats', fn ($s) => $s['kpis']['total'] === 1 && $s['kpis']['mql'] === 1)
            ->assertViewHas('exportQuery', fn ($q) => $q === ['from' => today()->subDays(29)->toDateString(), 'to' => today()->toDateString(), 'channel' => 'Google Ads']);
        $overview->set('from', today()->subDays(90)->toDateString())->assertSet('range', 'custom')
            ->assertViewHas('stats', fn ($s) => $s['kpis']['total'] === 2);

        // Word: the summary and the lead list for those dates and filters
        $query = ['from' => today()->subDays(29)->toDateString(), 'to' => today()->toDateString(), 'channel' => 'Google Ads'];
        $response = $this->get(route('lead-portal.export', [$dashboard->slug, 'docx', ...$query]))->assertOk()
            ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document');
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($response->baseResponse->getFile()->getPathname()));
        $xml = $zip->getFromName('word/document.xml');
        $this->assertNotFalse(simplexml_load_string($xml), 'valid XML');
        $text = strip_tags(str_replace(['</w:t>', '<w:br/>'], [' ', ' '], $xml));
        $this->assertStringContainsString('Al Noor Clinic – Leads', $text);
        $this->assertStringContainsString('Channel: Google Ads', $text);
        $this->assertStringContainsString('Google Ann', $text);
        $this->assertStringContainsString('Line &lt;two&gt; &amp; more', $xml);
        $this->assertStringNotContainsString('Meta Mo', $text);
        $this->assertStringNotContainsString('Old Olga', $text);
        $this->assertStringContainsString('1 (100%)', $text);   // MQL and converted in the summary
    }
}
