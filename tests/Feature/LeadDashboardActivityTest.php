<?php

namespace Tests\Feature;

use App\Models\LeadDashboard;
use App\Models\LeadDashboardActivity;
use App\Models\LeadDashboardAudit;
use App\Models\LeadDashboardLead;
use App\Models\LeadDashboardUser;
use App\Models\Organization;
use App\Models\User;
use App\Services\LeadDashboard\LeadDashboardAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Lead Dashboards → Activity (docs/lead-dashboards.md, "Activity"): everything the team does is logged under their
 * own name (also inside a client dashboard opened with "Open"), admins see it all, and members delete or disable
 * nothing, in the CRM or in a client dashboard.
 */
class LeadDashboardActivityTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $admin;

    private User $member;

    private LeadDashboard $dashboard;

    private LeadDashboardUser $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutDefer();
        Volt::mount([resource_path('views/livewire')]);
        $this->org = Organization::create(['name' => 'Brande', 'slug' => 'brande']);
        foreach (['Admin', LeadDashboardAccess::ROLE, LeadDashboardAccess::MEMBER_ROLE] as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }
        $this->admin = $this->staff('Olivia', LeadDashboardAccess::ROLE);
        $this->member = $this->staff('Sara', LeadDashboardAccess::MEMBER_ROLE);
        $this->dashboard = LeadDashboard::create(['org_id' => $this->org->id, 'name' => 'Convertly', 'landing_pages' => ['https://convertly.test/lp']]);
        $this->member->leadDashboards()->sync([$this->dashboard->id]);
        $this->owner = LeadDashboardUser::create(['lead_dashboard_id' => $this->dashboard->id, 'name' => 'Convertly Owner', 'username' => 'convertly', 'password' => 'secret-pass-1']);
        LeadDashboardUser::create(['lead_dashboard_id' => $this->dashboard->id, 'name' => 'Dean', 'username' => 'dean', 'role' => 'sales_manager', 'password' => 'secret-pass-1']);
    }

    private function staff(string $name, string $role): User
    {
        $user = User::create(['name' => $name, 'email' => strtolower($name) . '@brande.test', 'password' => bcrypt('secret-pass'), 'org_id' => $this->org->id]);
        $user->forceFill(['email_verified_at' => now()])->save();
        $user->assignRole($role);

        return $user;
    }

    private function lead(string $name): LeadDashboardLead
    {
        return LeadDashboardLead::create(['lead_dashboard_id' => $this->dashboard->id, 'lead_date' => today(), 'name' => $name, 'phone' => '+97150' . random_int(1000000, 9999999)]);
    }

    public function test_the_team_is_logged_under_their_own_name_and_admins_see_it_all(): void
    {
        // Signing in, opening the client dashboard, working a lead in there
        $this->post(route('lead-dashboards.login.post'), ['email' => $this->admin->email, 'password' => 'secret-pass'])->assertRedirect();
        $this->post(route('lead-dashboards.open', $this->dashboard))->assertRedirect(route('lead-portal.home', $this->dashboard->slug));
        $lead = $this->lead('Rana');
        Volt::test('lead-portal.leads.index', ['slug' => $this->dashboard->slug])->call('saveCell', $lead->id, 'quality', 'qualified')->assertReturned(true);

        // The dashboard's own history names Olivia, not the client's owner login
        $change = LeadDashboardActivity::where('lead_id', $lead->id)->latest('id')->first();
        $this->assertSame(['staff', $this->admin->id, 'Olivia'], [$change->actor_type, $change->actor_id, $change->actor_name]);

        // In the CRM: settings, disabling, exporting, a user
        Volt::test('lead-dashboards.show', ['leadDashboard' => $this->dashboard->id])->set('tab', 'settings')->call('saveSettings')->call('toggleActive');
        $this->get(route('lead-dashboards.export', [$this->dashboard, 'csv']))->assertOk();
        Volt::test('lead-dashboards.users')->call('openNew')->set('name', 'Huda')->set('email', 'huda@brande.test')->set('role', 'admin')->call('save')->assertHasNoErrors();

        $log = LeadDashboardAudit::orderBy('id')->get();
        $this->assertSame(['signed_in', 'opened', 'updated', 'updated', 'updated', 'exported', 'users'], $log->pluck('action')->all());
        $this->assertTrue($log->every(fn ($a) => $a->user_id === $this->admin->id && $a->user_role === 'admin'));
        $this->assertTrue($log[2]->in_client_dashboard);
        $this->assertStringContainsString('Rana: Updated lead quality (Lead quality: – → Qualified)', $log[2]->description);
        $this->assertSame(['Settings saved', 'Dashboard disabled'], [$log[3]->description, $log[4]->description]);
        // Done on the CRM pages while the client dashboard was still open in the browser: not "in client dashboard",
        // and the dashboard's own history names Olivia
        $this->assertSame([false, false, false], [$log[3]->in_client_dashboard, $log[4]->in_client_dashboard, $log[5]->in_client_dashboard]);
        $disabled = LeadDashboardActivity::where('description', 'Dashboard disabled')->sole();
        $this->assertSame(['staff', 'Olivia'], [$disabled->actor_type, $disabled->actor_name]);
        $this->assertStringContainsString('Added Huda (huda@brande.test) as Admin', $log[6]->description);

        // Deleting the dashboard: its history goes, the team's log keeps it
        Volt::test('lead-dashboards.index')->call('deleteDashboard', $this->dashboard->id);
        $deleted = LeadDashboardAudit::latest('id')->first();
        $this->assertSame(['deleted', null, 'Convertly'], [$deleted->action, $deleted->lead_dashboard_id, $deleted->dashboard_name]);

        // The Activity page: everything, filtered by person and kind
        $this->get(route('lead-dashboards.index'))->assertSee(route('lead-dashboards.activity'), false);
        // Grouped by person: Olivia with her latest 5 of 8, and See all
        Volt::test('lead-dashboards.activity')
            ->assertSee('Olivia')->assertSee('8 actions')->assertSee('See all 8')
            ->assertSee('Convertly (deleted)')->assertDontSee('Signed in to Lead Tracker')
            // One person: everything, page by page
            ->set('person', (string) $this->admin->id)->assertSee('Everyone')
            ->assertSee('Signed in to Lead Tracker')->assertSee('In client dashboard')->assertSee('Convertly (deleted)')
            ->set('action', 'exported')->assertSee('Exported leads as CSV')->assertDontSee('Settings saved')
            ->set('action', '')->set('person', (string) $this->member->id)->assertSee('Nothing matches these filters.');
    }

    public function test_members_delete_or_disable_nothing_and_do_not_see_the_activity_page(): void
    {
        $this->actingAs($this->member);
        $this->get(route('lead-dashboards.activity'))->assertForbidden();
        $this->get(route('lead-dashboards.index'))->assertOk()->assertDontSee(route('lead-dashboards.activity'), false);

        // The Manage page: no disabling, removing or new keys
        $page = Volt::test('lead-dashboards.show', ['leadDashboard' => $this->dashboard->id]);
        foreach ([['toggleActive'], ['regenerateToken'], ['removePage', 0], ['toggleLogin', $this->owner->id], ['deleteLogin', $this->owner->id]] as $call) {
            Volt::test('lead-dashboards.show', ['leadDashboard' => $this->dashboard->id])->call(...$call)->assertForbidden();
        }
        $page->set('tab', 'logins')->assertDontSee('wire:click="deleteLogin', false)->assertDontSee('wire:click="toggleLogin', false);
        $this->assertTrue($this->dashboard->fresh()->is_active);
        $this->assertSame(['https://convertly.test/lp'], $this->dashboard->fresh()->landing_pages);

        // Inside the client dashboard through Open: works the leads, deletes and disables nothing
        $this->post(route('lead-dashboards.open', $this->dashboard))->assertRedirect();
        $lead = $this->lead('Omar');
        $sheet = Volt::test('lead-portal.leads.index', ['slug' => $this->dashboard->slug])->call('saveCell', $lead->id, 'quality', 'qualified')->assertReturned(true);
        $sheet->set('selected', [(string) $lead->id])->call('bulkDelete')->assertForbidden();
        $this->assertNotNull($lead->fresh());
        $dean = LeadDashboardUser::where('username', 'dean')->sole();
        Volt::test('lead-portal.team', ['slug' => $this->dashboard->slug])->assertDontSee('wire:click="remove(', false)
            ->call('remove', $dean->id)->assertForbidden();
        Volt::test('lead-portal.team', ['slug' => $this->dashboard->slug])->call('toggleActive', $dean->id)->assertForbidden();
        $this->assertTrue($dean->fresh()->is_active);

        // Logged as Sara, a member, in the client dashboard
        $audit = LeadDashboardAudit::where('action', 'updated')->sole();
        $this->assertSame([$this->member->id, 'member', true], [$audit->user_id, $audit->user_role, $audit->in_client_dashboard]);

        // The client's own login still can (no CRM user behind it)
        auth('web')->logout();
        $this->assertTrue($this->owner->fresh()->canDeleteLeads());
    }

    public function test_users_and_activity_are_in_the_sidebar_for_admins_only(): void
    {
        // A Lead Dashboard Admin's own sidebar: Lead Dashboards, Users, Activity
        $this->actingAs($this->admin)->get(route('lead-dashboards.users'))->assertOk()
            ->assertSeeInOrder(['Lead Dashboards', route('lead-dashboards.users'), 'Users', route('lead-dashboards.activity'), 'Activity'], false);
        Volt::test('lead-dashboards.index')->assertDontSee(route('lead-dashboards.activity'), false); // not in the page header any more

        // A super admin (the role CRM admins had) sees the same three links
        $superAdmin = $this->staff('Zed', 'Admin');
        $this->actingAs($superAdmin)->get(route('lead-dashboards.index'))->assertOk()
            ->assertSee(route('lead-dashboards.users'), false)->assertSee(route('lead-dashboards.activity'), false);

        // A member: only Lead Dashboards
        $this->actingAs($this->member)->get(route('lead-dashboards.index'))->assertOk()
            ->assertDontSee(route('lead-dashboards.users'), false)->assertDontSee(route('lead-dashboards.activity'), false);
    }

    public function test_owners_are_not_in_the_sales_lists(): void
    {
        $this->actingAs($this->owner, 'lead_dashboard');
        $sheet = Volt::test('lead-portal.leads.index', ['slug' => $this->dashboard->slug]);
        $this->assertSame(['Dean'], $sheet->viewData('team')->pluck('name')->all());

        // A lead already given to the owner still shows the owner's name
        $lead = $this->lead('Given To Owner');
        $lead->forceFill(['owner_id' => $this->owner->id])->save();
        $this->get(route('lead-portal.leads.index', $this->dashboard->slug))->assertSee('<option value="' . $this->owner->id . '" selected>Convertly Owner</option>', false);
    }
}
