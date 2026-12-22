<?php

namespace Tests\Feature;

use App\Models\LeadDashboard;
use App\Models\LeadDashboardUser;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Open tabs keep a working page token (CSRF): signing in to or out of a client lead dashboard in another tab does
 * not replace it while a team member is signed in, and tabs fetch the current one when shown again
 * (layouts/partials/keep-session-fresh), so they do not answer "419 Page expired".
 */
class PageTokenTest extends TestCase
{
    use RefreshDatabase;

    private LeadDashboard $dashboard;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $org = Organization::create(['name' => 'Brande', 'slug' => 'brande']);
        Role::firstOrCreate(['name' => 'Admin', 'guard_name' => 'web']);
        $this->admin = User::create(['name' => 'Olivia', 'email' => 'olivia@brande.test', 'password' => bcrypt('x'), 'org_id' => $org->id]);
        $this->admin->forceFill(['email_verified_at' => now()])->save();
        $this->admin->assignRole('Admin');
        $this->dashboard = LeadDashboard::create(['org_id' => $org->id, 'name' => 'Convertly']);
        LeadDashboardUser::create(['lead_dashboard_id' => $this->dashboard->id, 'name' => 'Owner', 'username' => 'convertly', 'password' => 'secret-pass-1']);
    }

    public function test_tabs_can_fetch_the_current_token(): void
    {
        $this->get(route('lead-dashboards.login'))->assertOk();
        $token = session()->token();
        $this->getJson(route('session.token'))->assertOk()->assertExactJson(['token' => $token])->assertHeader('Cache-Control', 'no-store, private');

        // Every layout has the script
        $this->get(route('lead-dashboards.login'))->assertSee(route('session.token'), false);
        $this->actingAs($this->admin)->get(route('lead-dashboards.index'))->assertOk()->assertSee(route('session.token'), false)->assertSee("Livewire.hook('request'", false);
        $this->actingAs($this->dashboard->users()->sole(), 'lead_dashboard')->get(route('lead-portal.home', $this->dashboard->slug))->assertOk()->assertSee(route('session.token'), false);
    }

    public function test_open_and_the_client_dashboard_keep_the_team_tabs_token(): void
    {
        $this->actingAs($this->admin)->get(route('lead-dashboards.index'))->assertOk();
        $token = session()->token();

        // Open, then sign out of the client dashboard: the team tabs' token still works
        $this->post(route('lead-dashboards.open', $this->dashboard), ['_token' => $token])->assertRedirect(route('lead-portal.home', $this->dashboard->slug));
        $this->assertSame($token, session()->token());
        $this->post(route('lead-portal.logout', $this->dashboard->slug), ['_token' => $token])->assertRedirect(route('lead-portal.login', $this->dashboard->slug));
        $this->assertSame($token, session()->token());
        $this->assertAuthenticatedAs($this->admin);

        // Signing in to the client dashboard in the same browser keeps it too
        $this->post(route('lead-portal.login.post', $this->dashboard->slug), ['username' => 'convertly', 'password' => 'secret-pass-1', '_token' => $token])
            ->assertRedirect(route('lead-portal.home', $this->dashboard->slug));
        $this->assertSame($token, session()->token());
    }

    public function test_without_a_team_member_the_client_dashboard_still_rotates_the_token(): void
    {
        $this->get(route('lead-portal.login', $this->dashboard->slug))->assertOk();
        $before = session()->token();
        $this->post(route('lead-portal.login.post', $this->dashboard->slug), ['username' => 'convertly', 'password' => 'secret-pass-1', '_token' => $before]);
        $afterLogin = session()->token();
        $this->assertNotSame($before, $afterLogin);

        $this->post(route('lead-portal.logout', $this->dashboard->slug), ['_token' => $afterLogin]);
        $this->assertNotSame($afterLogin, session()->token());
    }
}
