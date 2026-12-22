<?php

namespace Tests\Feature;

use App\Models\LeadDashboard;
use App\Models\LeadDashboardUser;
use App\Models\Organization;
use App\Models\User;
use App\Services\LeadDashboard\LeadDashboardAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Livewire\Volt\Volt;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Lead Dashboards → Users (docs/lead-dashboards.md, "Users"): Admins see every client dashboard and manage users;
 * Members (RMs) see only the clients ticked for them, work them, and cannot create or delete dashboards.
 */
class LeadDashboardUsersTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $admin;

    private LeadDashboard $convertly;

    private LeadDashboard $spartans;

    protected function setUp(): void
    {
        parent::setUp();

        Volt::mount([resource_path('views/livewire')]);
        $this->org = Organization::create(['name' => 'Brande', 'slug' => 'brande']);
        foreach (['Admin', 'SEO Tech', LeadDashboardAccess::ROLE, LeadDashboardAccess::MEMBER_ROLE] as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }
        $this->admin = $this->staff('Olivia', 'Admin');
        $this->convertly = $this->dashboard('Convertly');
        $this->spartans = $this->dashboard('Spartans');
    }

    private function staff(string $name, string $role, ?int $orgId = null): User
    {
        $user = User::create(['name' => $name, 'email' => strtolower($name) . '@brande.test', 'password' => bcrypt('secret-pass'), 'org_id' => $orgId ?? $this->org->id]);
        $user->forceFill(['email_verified_at' => now()])->save();
        $user->assignRole($role);

        return $user;
    }

    private function dashboard(string $name, ?int $orgId = null): LeadDashboard
    {
        $dashboard = LeadDashboard::create(['org_id' => $orgId ?? $this->org->id, 'name' => $name, 'landing_pages' => ['https://' . strtolower($name) . '.test/lp']]);
        LeadDashboardUser::create(['lead_dashboard_id' => $dashboard->id, 'name' => $name . ' Owner', 'username' => strtolower($name), 'password' => 'secret-pass-1']);

        return $dashboard;
    }

    public function test_an_admin_creates_a_member_who_sees_only_their_clients(): void
    {
        $this->actingAs($this->admin);
        $this->get(route('lead-dashboards.index'))->assertOk()->assertSee(route('lead-dashboards.users'), false)->assertSee('New lead dashboard');
        $this->get(route('lead-dashboards.users'))->assertOk()->assertSee('Member (RM)');

        $page = Volt::test('lead-dashboards.users')->call('openNew')
            ->set('name', 'Sara RM')->set('email', 'Sara@Brande.test')->set('password', 'rm-pass-123')->set('role', 'member')
            ->call('save')->assertHasErrors(['dashboardIds'])
            ->set('dashboardIds', [(string) $this->convertly->id])->call('save')->assertHasNoErrors()
            ->assertSee('Sara RM can sign in now')->assertSee('rm-pass-123')->assertSee(route('lead-dashboards.login'));

        $sara = User::where('email', 'sara@brande.test')->sole();
        $this->assertTrue($sara->hasRole(LeadDashboardAccess::MEMBER_ROLE));
        $this->assertNotNull($sara->email_verified_at);
        $this->assertSame($this->org->id, (int) $sara->org_id);
        $this->assertSame([$this->convertly->id], $sara->leadDashboards()->pluck('lead_dashboards.id')->all());
        $page->call('closeForm')->assertSee('Sara RM')->assertSee('Member')->assertSee('Convertly');
        $this->get(route('lead-dashboards.index'))->assertSee('RM: Sara RM');

        // The member signs in at the Lead Tracker sign-in and sees only Convertly
        auth()->logout();
        $this->post(route('lead-dashboards.login.post'), ['email' => 'sara@brande.test', 'password' => 'rm-pass-123'])->assertRedirect(route('lead-dashboards.index'));
        $this->assertAuthenticatedAs($sara);
        $this->get(route('lead-dashboards.index'))->assertOk()->assertSee('Convertly')->assertDontSee('Spartans')
            ->assertDontSee('New lead dashboard')->assertDontSee(route('lead-dashboards.users'), false);
        $this->get(route('lead-dashboards.show', $this->convertly))->assertOk()->assertDontSee('Delete this dashboard');
        $this->get(route('lead-dashboards.show', $this->spartans))->assertNotFound();
        $this->post(route('lead-dashboards.open', $this->convertly))->assertRedirect(route('lead-portal.home', $this->convertly->slug));
        $this->post(route('lead-dashboards.open', $this->spartans))->assertNotFound();
        $this->get(route('lead-dashboards.export', [$this->spartans, 'csv']))->assertForbidden();
        $this->get(route('lead-dashboards.export', [$this->convertly, 'csv']))->assertOk();
        $this->get(route('lead-dashboards.users'))->assertForbidden();
        // Their own account page is open to them
        $this->get(route('profile'))->assertOk();

        // Members do not create or delete dashboards
        Volt::test('lead-dashboards.index')->call('openCreate')->assertForbidden();
        Volt::test('lead-dashboards.index')->call('deleteDashboard', $this->convertly->id)->assertForbidden();
        Volt::test('lead-dashboards.index')->call('toggleActive', $this->convertly->id)->assertForbidden();   // members disable nothing
        Volt::test('lead-dashboards.index')->assertDontSee('>Disable</button>', false);
        $this->assertTrue($this->convertly->fresh()->is_active);
    }

    public function test_lead_dashboard_admins_see_everything_and_manage_users(): void
    {
        $lead = $this->staff('Adnan', LeadDashboardAccess::ROLE);
        $this->actingAs($lead);
        $this->get(route('lead-dashboards.index'))->assertOk()->assertSee('Convertly')->assertSee('Spartans')->assertSee('New lead dashboard');

        // Makes another admin; then turns a member into an admin (their client list is no longer needed)
        Volt::test('lead-dashboards.users')->call('openNew')
            ->set('name', 'Huda')->set('email', 'huda@brande.test')->set('role', 'admin')->call('save')->assertHasNoErrors();
        $this->assertTrue(User::where('email', 'huda@brande.test')->sole()->hasRole(LeadDashboardAccess::ROLE));

        $member = $this->staff('Omar', LeadDashboardAccess::MEMBER_ROLE);
        $member->leadDashboards()->sync([$this->spartans->id]);
        Volt::test('lead-dashboards.users')->call('edit', $member->id)->assertSet('role', 'member')->assertSet('dashboardIds', [(string) $this->spartans->id])
            ->set('role', 'admin')->call('save')->assertHasNoErrors();
        $member->refresh();
        $this->assertTrue($member->hasRole(LeadDashboardAccess::ROLE));
        $this->assertFalse($member->hasRole(LeadDashboardAccess::MEMBER_ROLE));
        $this->assertSame(0, $member->leadDashboards()->count());

        // Nobody demotes themselves; the same email twice is refused
        Volt::test('lead-dashboards.users')->call('edit', $lead->id)->set('role', 'member')->set('dashboardIds', [(string) $this->convertly->id])->call('save')->assertHasErrors(['role']);
        Volt::test('lead-dashboards.users')->call('openNew')->set('name', 'Copy')->set('email', 'huda@brande.test')->call('save')->assertHasErrors(['email']);
    }

    public function test_remove_access(): void
    {
        $this->actingAs($this->admin);
        $member = $this->staff('Omar', LeadDashboardAccess::MEMBER_ROLE);
        $member->leadDashboards()->sync([$this->convertly->id]);
        // Someone with another role keeps it and their password
        $both = $this->staff('Bilal', 'SEO Tech');
        $both->assignRole(LeadDashboardAccess::MEMBER_ROLE);

        Volt::test('lead-dashboards.users')->call('removeAccess', $member->id)->call('removeAccess', $both->id)
            ->call('removeAccess', $this->admin->id)->assertNotFound(); // admins are not listed here (and never themselves)

        $member->refresh();
        $this->assertFalse($member->hasAnyRole(LeadDashboardAccess::ROLES));
        $this->assertSame(0, $member->leadDashboards()->count());
        $this->assertFalse(Hash::check('secret-pass', $member->password), 'cannot sign in any more');
        $both->refresh();
        $this->assertTrue($both->hasRole('SEO Tech'));
        $this->assertFalse($both->hasRole(LeadDashboardAccess::MEMBER_ROLE));
        $this->assertTrue(Hash::check('secret-pass', $both->password));

        auth()->logout();
        $this->post(route('lead-dashboards.login.post'), ['email' => $member->email, 'password' => 'secret-pass'])->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_the_admin_picks_the_responsible_member_when_creating_and_in_settings(): void
    {
        $sara = $this->staff('Sara', LeadDashboardAccess::MEMBER_ROLE);
        $omar = $this->staff('Omar', LeadDashboardAccess::MEMBER_ROLE);
        $this->actingAs($this->admin);

        Volt::test('lead-dashboards.index')->call('openCreate')
            ->assertSee('Responsible member (RM)')->assertSee('Sara (sara@brande.test)')
            ->set('name', 'Desert Rose')->set('username', 'desertrose')->set('password', 'Str0ng-pass!')
            ->set('memberId', (string) $this->admin->id)->call('create')->assertHasErrors(['memberId'])  // not a member
            ->set('memberId', (string) $sara->id)->call('create')->assertHasNoErrors();
        $rose = LeadDashboard::where('name', 'Desert Rose')->sole();
        $this->assertSame([$sara->id], $rose->members()->pluck('users.id')->all());
        $this->assertTrue($sara->leadDashboards()->whereKey($rose->id)->exists(), 'also ticked on her Users entry');

        // Sara signs in and has it in her list
        $this->actingAs($sara);
        $this->get(route('lead-dashboards.index'))->assertOk()->assertSee('Desert Rose')->assertDontSee('Convertly');

        // The admin hands it to Omar as well in Settings; a member cannot change it
        $this->actingAs($this->admin);
        Volt::test('lead-dashboards.show', ['leadDashboard' => $rose->id])->set('tab', 'settings')
            ->assertSet('memberIds', [(string) $sara->id])->assertSee('Responsible members (RMs)')
            ->set('memberIds', [(string) $sara->id, (string) $omar->id])->call('saveSettings')->assertHasNoErrors();
        $this->assertEqualsCanonicalizing([$sara->id, $omar->id], $rose->members()->pluck('users.id')->all());
        Volt::test('lead-dashboards.show', ['leadDashboard' => $rose->id])->set('memberIds', [(string) $this->admin->id])->call('saveSettings')->assertHasErrors(['memberIds']);

        $this->actingAs($omar);
        $this->get(route('lead-dashboards.index'))->assertSee('Desert Rose');
        Volt::test('lead-dashboards.show', ['leadDashboard' => $rose->id])->set('tab', 'settings')->assertDontSee('Responsible members (RMs)')
            ->set('memberIds', [])->call('saveSettings')->assertHasNoErrors();
        $this->assertCount(2, $rose->members()->get(), 'a member does not change who is responsible');
    }

    public function test_the_client_overview_layout(): void
    {
        $login = $this->convertly->users()->sole();
        $this->actingAs($login, 'lead_dashboard');
        $this->get(route('lead-portal.home', $this->convertly->slug))->assertOk()
            // Leads over time on its own row (SQL drawn too), then MQL, SQL, Converted in the sheet's order
            ->assertSeeInOrder(['Leads over time', 'SQL Qualified', 'Leads Quality (MQL)', 'SQL', 'Converted (Yes No)', 'Funnel'])
            ->assertDontSee('See these leads')->assertDontSee('Newest leads');
        $this->get(route('lead-portal.leads.index', $this->convertly->slug))->assertOk()
            ->assertDontSee('<th style="min-width: 190px">Interested in (Service Type)</th>', false);
    }

    public function test_other_staff_and_other_organizations_cannot_manage_users(): void
    {
        $this->actingAs($this->staff('Sam', 'SEO Tech'));
        $this->get(route('lead-dashboards.users'))->assertForbidden();

        $otherOrg = Organization::create(['name' => 'Other', 'slug' => 'other']);
        $outsider = $this->staff('Omar', LeadDashboardAccess::MEMBER_ROLE, $otherOrg->id);
        $this->actingAs($this->staff('Zed', 'Admin', $otherOrg->id));
        Volt::test('lead-dashboards.users')->call('edit', $this->admin->id)->assertNotFound();
        Volt::test('lead-dashboards.users')->call('openNew')->set('name', 'X')->set('email', 'x@other.test')->set('role', 'member')
            ->set('dashboardIds', [(string) $this->convertly->id])->call('save')->assertHasErrors(['dashboardIds.0']);
        $this->assertSame(0, $outsider->leadDashboards()->count());
    }
}
