<?php

namespace Tests\Feature;

use App\Models\LeadDashboard;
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
 * Lead Tracker on a phone: Add to Home Screen (AppManifestController, layouts/partials/app-meta), the bar of tabs in
 * place of the sidebar (x-app-tabbar), and the leads as a list with each lead in a sheet (lead-portal/leads/index).
 */
class LeadTrackerPhoneAppTest extends TestCase
{
    use RefreshDatabase;

    private LeadDashboard $dashboard;

    private LeadDashboardUser $owner;

    protected function setUp(): void
    {
        parent::setUp();

        Volt::mount([resource_path('views/livewire')]);
        $org = Organization::create(['name' => 'Brande', 'slug' => 'brande']);
        $this->dashboard = LeadDashboard::create(['org_id' => $org->id, 'name' => 'Al Noor Clinic', 'landing_pages' => []]);
        $this->owner = LeadDashboardUser::create(['lead_dashboard_id' => $this->dashboard->id, 'name' => 'Noor Owner', 'username' => 'noor', 'password' => 'secret-pass-1']);
    }

    public function test_each_sign_in_has_its_own_home_screen_app(): void
    {
        $slug = $this->dashboard->slug;

        // No sign-in needed: the phone reads it from the sign-in page
        $this->get('/app.webmanifest')->assertOk()->assertHeader('Content-Type', 'application/manifest+json')
            ->assertJson(['short_name' => 'Lead Tracker', 'display' => 'standalone', 'start_url' => '/lead-dashboards', 'scope' => '/'])
            ->assertJsonCount(3, 'icons');
        // A client's app opens, and stays inside, their dashboard; it says nothing about the client
        $this->get("/lead-dashboard/{$slug}/app.webmanifest")->assertOk()
            ->assertJson(['name' => 'USEO Lead Tracker', 'start_url' => "/lead-dashboard/{$slug}", 'scope' => "/lead-dashboard/{$slug}"])
            ->assertDontSee('Al Noor');
        foreach (['app-icon-192.png', 'app-icon-512.png', 'app-icon-maskable-512.png', 'apple-touch-icon.png'] as $icon) {
            $this->assertFileExists(public_path('brand/' . $icon));
        }

        $this->get(route('lead-portal.login', $slug))->assertOk()
            ->assertSee('viewport-fit=cover', false)
            ->assertSee(route('lead-portal.manifest', $slug), false)
            ->assertSee('brand/apple-touch-icon.png', false);
        $this->get('/lead-dashboards/login')->assertOk()->assertSee(route('app.manifest'), false);
    }

    public function test_a_client_gets_tabs_and_the_rest_under_more(): void
    {
        $slug = $this->dashboard->slug;
        $this->actingAs($this->owner, 'lead_dashboard');

        $page = $this->get(route('lead-portal.tasks', $slug))->assertOk()
            ->assertSee('id="app-tabbar"', false)
            ->assertSee(route('lead-portal.manifest', $slug), false)
            ->assertSeeInOrder(['app-tab-label">Overview', 'app-tab-label">Leads', 'app-tab-label">Tasks', 'app-tab-label">Reports', 'app-tab-label">More'], false)
            // Under More: the pages that are not tabs, who is signed in, and Log out
            ->assertSeeInOrder(['app-sheet-who', 'Noor Owner', 'Owner · noor', route('lead-portal.activity', $slug), route('lead-portal.team', $slug), route('lead-portal.account', $slug), route('lead-portal.logout', $slug), 'Log out'], false);
        // The tab of the page that is open is marked
        $this->assertMatchesRegularExpression('/class="app-tab is-active"\s+aria-current="page"\s*>(?:(?!<\/a>).)*Tasks/s', $page->getContent());
        // The sidebar no longer slides in on phones
        $page->assertDontSee('Open menu')->assertDontSee('lp-open');
    }

    public function test_the_leads_page_lists_leads_for_phones_and_saves_from_the_sheet(): void
    {
        $slug = $this->dashboard->slug;
        $lead = LeadDashboardLead::create(['lead_dashboard_id' => $this->dashboard->id, 'name' => 'Sara "Quote" Khan', 'phone' => '+971 50 123 4567', 'origin' => 'form', 'lead_date' => today(), 'quality' => 'qualified']);
        $this->actingAs($this->owner, 'lead_dashboard');

        $page = $this->get(route('lead-portal.leads.index', $slug))->assertOk()
            ->assertSee('class="ld-row ld-row-new"', false)
            ->assertSee('MQL Qualified')
            ->assertSee('app-fab', false)
            ->assertSee('x-sheet-drag="open = false"', false);
        // The lead travels to the sheet inside the row's click, with its quotes escaped for the attribute
        $this->assertMatchesRegularExpression('/@click="show\(JSON\.parse\(\x27[^"]*Sara \\\\+u0022Quote\\\\+u0022 Khan[^"]*\x27\)\)"/', $page->getContent());

        // The sheet's fields save through the same call as the tracking sheet's cells
        Volt::test('lead-portal.leads.index', ['slug' => $slug])->call('saveCell', $lead->id, 'sql_status', 'qualified')->assertReturned(true);
        $this->assertSame('qualified', $lead->fresh()->sql_status);
        $this->get(route('lead-portal.leads.index', $slug))->assertSee('SQL Qualified');
    }

    public function test_the_team_gets_tabs_too(): void
    {
        Role::firstOrCreate(['name' => LeadDashboardAccess::ROLE, 'guard_name' => 'web']);
        $admin = User::create(['name' => 'Olivia', 'email' => 'olivia@example.com', 'email_verified_at' => now(), 'password' => bcrypt('x'), 'org_id' => $this->dashboard->org_id]);
        $admin->assignRole(LeadDashboardAccess::ROLE);

        $this->actingAs($admin)->get(route('lead-dashboards.index'))->assertOk()
            ->assertSee('id="app-tabbar"', false)
            ->assertSeeInOrder(['app-tab-label">Dashboards', 'app-tab-label">Users', 'app-tab-label">Activity', 'app-tab-label">More'], false)
            ->assertSeeInOrder(['app-sheet-who', 'olivia@example.com', route('lead-dashboards.branding'), route('profile'), route('logout')], false)
            // The list of dashboards is a table marked to show as cards on phones
            ->assertSee('class="app-cards', false)->assertSee('data-label="This month"', false);
    }
}
