<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Lead Tracker admin sign-in (/lead-dashboards/login): admins only, always lands on the Lead Dashboards pages,
 * and shows Lead Tracker content only.
 */
class LeadManagementLoginTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    protected function setUp(): void
    {
        parent::setUp();

        Volt::mount([resource_path('views/livewire')]);

        $this->org = Organization::create(['name' => 'Brands-CRM', 'slug' => 'brands-crm']);
        foreach (['Admin', 'SEO Tech', 'Lead Dashboard Manager', 'Lead Dashboard Member'] as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }
    }

    private function user(string $name, string $role): User
    {
        $user = User::create([
            'name' => $name,
            'email' => strtolower($name) . '@example.test',
            'email_verified_at' => now(),
            'password' => bcrypt('secret-pass'),
            'org_id' => $this->org->id,
        ]);
        $user->assignRole($role);

        return $user;
    }

    public function test_the_page_loads_with_lead_management_content_only(): void
    {
        $this->get('/lead-dashboards/login')
            ->assertOk()
            ->assertSee('USEO Lead Tracker')
            ->assertSee('(Powered by HUMYN)')
            ->assertSee(route('lead-dashboards.login.post'), false)
            ->assertDontSee('Brands-CRM')
            ->assertDontSee('CRM-H')
            ->assertDontSee('Privacy Policy')
            ->assertSee(route('password.request'), false)
            ->assertDontSee('name="workspace"', false);
    }

    public function test_an_admin_signs_in_and_lands_on_the_lead_dashboards(): void
    {
        $admin = $this->user('Olivia', 'Admin');
        // An earlier link to any other address must not change where they land
        session(['url.intended' => url('/clients')]);

        $this->post(route('lead-dashboards.login.post'), ['email' => $admin->email, 'password' => 'secret-pass'])
            ->assertRedirect(route('lead-dashboards.index'));

        $this->assertAuthenticatedAs($admin);
        $this->get(route('lead-dashboards.index'))->assertOk();
    }

    public function test_a_lead_dashboard_manager_signs_in_and_lands_on_the_lead_dashboards(): void
    {
        $manager = $this->user('Adnan', 'Lead Dashboard Manager');

        $this->post(route('lead-dashboards.login.post'), ['email' => $manager->email, 'password' => 'secret-pass'])
            ->assertRedirect(route('lead-dashboards.index'));

        $this->assertAuthenticatedAs($manager);
        $this->get(route('lead-dashboards.index'))->assertOk();
    }

    public function test_someone_who_is_not_an_admin_is_refused_and_stays_a_guest(): void
    {
        $staff = $this->user('Sam', 'SEO Tech');

        $this->from(route('lead-dashboards.login'))
            ->post(route('lead-dashboards.login.post'), ['email' => $staff->email, 'password' => 'secret-pass'])
            ->assertRedirect(route('lead-dashboards.login'))
            ->assertSessionHasErrors(['email' => 'This account has no access to Lead Tracker. Ask a Lead Tracker admin to add you.']);

        $this->assertGuest();
    }

    public function test_wrong_credentials_fail(): void
    {
        $admin = $this->user('Olivia', 'Admin');

        $this->from(route('lead-dashboards.login'))
            ->post(route('lead-dashboards.login.post'), ['email' => $admin->email, 'password' => 'wrong-pass'])
            ->assertRedirect(route('lead-dashboards.login'))
            ->assertSessionHasErrors('email');

        $this->assertGuest();
    }

    public function test_signed_out_visitors_to_lead_dashboards_go_to_the_lead_management_sign_in(): void
    {
        $this->get('/lead-dashboards')->assertRedirect(route('lead-dashboards.login'));
        $this->get('/lead-dashboards/5')->assertRedirect(route('lead-dashboards.login'));

        // There is one sign-in: /login leads to it, and the CRM's pages do not exist
        $this->get('/login')->assertRedirect('/lead-dashboards/login');
        $this->get('/clients')->assertNotFound();
    }

    public function test_an_admin_goes_back_to_the_lead_dashboard_page_they_opened(): void
    {
        $admin = $this->user('Olivia', 'Admin');
        $this->get('/lead-dashboards?status=active')->assertRedirect(route('lead-dashboards.login'));

        $this->post(route('lead-dashboards.login.post'), ['email' => $admin->email, 'password' => 'secret-pass'])
            ->assertRedirect(url('/lead-dashboards'));
    }

    public function test_signing_out_from_the_lead_dashboards_goes_back_to_the_lead_management_sign_in(): void
    {
        $admin = $this->user('Olivia', 'Admin');

        // The profile menu's Log Out posts to the sign-out route
        $this->actingAs($admin)->get(route('lead-dashboards.index'))->assertOk()->assertSee('action="' . route('logout') . '"', false);
        $this->post(route('logout'))->assertRedirect(route('lead-dashboards.login'));
        $this->assertGuest();

        $manager = $this->user('Adnan', 'Lead Dashboard Manager');
        $this->actingAs($manager)->post(route('logout'))->assertRedirect(route('lead-dashboards.login'));
        $this->assertGuest();
    }

    public function test_someone_already_signed_in_skips_the_sign_in_page(): void
    {
        $manager = $this->user('Adnan', 'Lead Dashboard Manager');

        $this->actingAs($manager)->get('/lead-dashboards/login')->assertRedirect(route('lead-dashboards.index'));
    }
}
