<?php

namespace Tests\Feature;

use App\Models\LeadDashboard;
use App\Models\Organization;
use App\Models\User;
use App\Services\LeadDashboard\LeadDashboardAccess;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Livewire\Volt\Volt;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * What Lead Tracker does on its own, without the CRM around it: installing, the team's account page and password
 * reset, giving a removed person access again, and the database it creates.
 */
class LeadTrackerStandaloneTest extends TestCase
{
    use RefreshDatabase;

    private function install(array $options = []): int
    {
        return $this->withoutMockingConsoleOutput()->artisan('lead-tracker:install', $options + [
            '--organization' => 'Brande',
            '--name' => 'Olivia Shaw',
            '--email' => 'Olivia@Example.test',
            '--password' => 'first-admin-pass',
        ]);
    }

    public function test_migrations_create_everything_the_app_needs(): void
    {
        foreach (['organizations', 'users', 'sessions', 'cache', 'jobs', 'password_reset_tokens', 'notifications', 'roles', 'model_has_roles',
            'lead_dashboards', 'lead_dashboard_users', 'lead_dashboard_leads', 'lead_dashboard_activities', 'lead_dashboard_tasks',
            'lead_dashboard_members', 'lead_dashboard_audits'] as $table) {
            $this->assertTrue(Schema::hasTable($table), $table);
        }
        // The roles come with the migrations: nothing to seed
        $this->assertSame(['Admin', 'Head of Client Service', 'Lead Dashboard Manager', 'Lead Dashboard Member'], Role::orderBy('name')->pluck('name')->all());
        $this->assertTrue(Schema::hasColumns('user_login_logs', ['user_id', 'organization_id', 'email', 'ip_address', 'user_agent', 'status', 'login_at']));

        // The lead tables have the columns the CRM's had, so its rows load as they are
        foreach (['url_lead_source', 'form_name', 'channel', 'owner_id', 'dedupe_hash', 'first_viewed_at', 'deleted_at', 'extra'] as $column) {
            $this->assertTrue(Schema::hasColumn('lead_dashboard_leads', $column), $column);
        }
        $this->assertTrue(Schema::hasColumns('lead_dashboards', ['org_id', 'client_id', 'field_map', 'form_selector', 'restrict_to_landing_pages', 'notify_emails']));
    }

    public function test_install_creates_the_organization_and_the_first_admin_who_can_sign_in(): void
    {
        $this->assertSame(0, $this->install());

        $org = Organization::sole();
        $admin = User::sole();
        $this->assertSame(['Brande', 'brande'], [$org->name, $org->slug]);
        $this->assertSame([$org->id, 'Olivia Shaw', 'olivia@example.test'], [$admin->org_id, $admin->name, $admin->email]);
        $this->assertTrue($admin->hasRole(LeadDashboardAccess::ROLE));
        $this->assertTrue(Hash::check('first-admin-pass', $admin->password));

        $this->post(route('lead-dashboards.login.post'), ['email' => 'olivia@example.test', 'password' => 'first-admin-pass'])
            ->assertRedirect(route('lead-dashboards.index'));
        $this->get(route('lead-dashboards.index'))->assertOk()->assertSee('Client Lead Dashboards')->assertSee('Brande');

        // Running it again adds another admin to the same organization and never touches the first
        $this->assertSame(1, $this->install(), 'the same email is refused');
        $this->assertSame(0, $this->install(['--email' => 'second@example.test', '--name' => 'Second Admin', '--organization' => 'Ignored']));
        $this->assertSame(1, Organization::count());
        $this->assertSame(2, User::where('org_id', $org->id)->count());
        $this->assertSame(1, $this->install(['--email' => 'third@example.test', '--password' => 'short']), 'a short password is refused');
    }

    public function test_the_home_page_leads_to_the_dashboards_and_guests_to_the_sign_in(): void
    {
        $this->get('/')->assertRedirect('/lead-dashboards');
        $this->get('/lead-dashboards')->assertRedirect(route('lead-dashboards.login'));
        $this->get('/login')->assertRedirect('/lead-dashboards/login');
        $this->get('/up')->assertOk();
        $this->get(route('session.token'))->assertOk()->assertJsonStructure(['token']);
    }

    public function test_a_team_member_changes_their_own_details_and_password(): void
    {
        $this->install();
        $admin = User::sole();
        $member = User::factory()->create(['email' => 'sara@example.test']);
        $member->assignRole(LeadDashboardAccess::MEMBER_ROLE);

        // A member cannot open the Users page, so this is where they change their own
        $this->actingAs($member)->get(route('lead-dashboards.users'))->assertForbidden();
        $this->get(route('profile'))->assertOk()->assertSee('sara@example.test')->assertSee('Member');

        Volt::test('lead-dashboards.account')
            ->set('name', 'Sara Khan')->set('email', $admin->email)->call('saveProfile')->assertHasErrors(['email'])
            ->set('email', 'Sara.Khan@Example.test')->call('saveProfile')->assertHasNoErrors()
            ->set('currentPassword', 'wrong')->set('newPassword', 'brand-new-pass')->set('newPassword_confirmation', 'brand-new-pass')
            ->call('changePassword')->assertHasErrors(['currentPassword'])
            ->set('currentPassword', 'password')->set('newPassword_confirmation', 'different')->call('changePassword')->assertHasErrors(['newPassword'])
            ->set('newPassword_confirmation', 'brand-new-pass')->call('changePassword')->assertHasNoErrors();

        $member->refresh();
        $this->assertSame(['Sara Khan', 'sara.khan@example.test'], [$member->name, $member->email]);
        $this->assertTrue(Hash::check('brand-new-pass', $member->password));

        // Someone without a Lead Tracker role has no account page here
        $this->actingAs(User::factory()->create())->get(route('profile'))->assertForbidden();
    }

    public function test_a_forgotten_password_is_reset_by_email(): void
    {
        Notification::fake();
        $this->install();
        $admin = User::sole();

        $this->get(route('password.request'))->assertOk()->assertSee('Reset Password')->assertSee(route('lead-dashboards.login'), false);
        Volt::test('pages.auth.forgot-password')->set('email', $admin->email)->call('sendPasswordResetLink')->assertHasNoErrors();

        $token = null;
        Notification::assertSentTo($admin, ResetPassword::class, function (ResetPassword $notification) use (&$token) {
            $token = $notification->token;

            return true;
        });
        $this->get(route('password.reset', ['token' => $token, 'email' => $admin->email]))->assertOk()->assertSee('Choose new password');

        Volt::test('pages.auth.reset-password', ['token' => $token])
            ->set('email', $admin->email)->set('password', 'reset-to-this-1')->set('password_confirmation', 'reset-to-this-1')
            ->call('resetPassword')->assertHasNoErrors()->assertRedirect(route('lead-dashboards.login'));

        $this->post(route('lead-dashboards.login.post'), ['email' => $admin->email, 'password' => 'reset-to-this-1'])
            ->assertRedirect(route('lead-dashboards.index'));
    }

    public function test_someone_removed_gets_access_back_with_the_same_email(): void
    {
        $this->install();
        $admin = User::sole();
        $dashboard = LeadDashboard::create(['org_id' => $admin->org_id, 'name' => 'Convertly']);
        $this->actingAs($admin);

        $page = Volt::test('lead-dashboards.users')->call('openNew')
            ->set('name', 'Omar')->set('email', 'omar@example.test')->set('password', 'omar-first-pass')
            ->set('role', 'member')->set('dashboardIds', [(string) $dashboard->id])->call('save')->assertHasNoErrors();
        $omar = User::where('email', 'omar@example.test')->sole();

        $page->call('removeAccess', $omar->id);
        $this->assertTrue($omar->fresh()->getRoleNames()->isEmpty());
        $this->assertFalse(Hash::check('omar-first-pass', $omar->fresh()->password), 'cannot sign in any more');

        // The same email again: the same account, with a new password and role
        Volt::test('lead-dashboards.users')->call('openNew')
            ->set('name', 'Omar Aziz')->set('email', 'omar@example.test')->set('password', 'omar-second-pass')
            ->set('role', 'admin')->call('save')->assertHasNoErrors();
        $this->assertSame(1, User::where('email', 'omar@example.test')->count());
        $omar->refresh();
        $this->assertSame('Omar Aziz', $omar->name);
        $this->assertTrue($omar->hasRole(LeadDashboardAccess::ROLE));
        $this->assertTrue(Hash::check('omar-second-pass', $omar->password));

        // An email of someone who still has access is refused, as is one from another organization
        $other = Organization::create(['name' => 'Other', 'slug' => 'other']);
        User::factory()->create(['org_id' => $other->id, 'email' => 'elsewhere@example.test']);
        foreach (['omar@example.test', 'elsewhere@example.test'] as $taken) {
            Volt::test('lead-dashboards.users')->call('openNew')->set('name', 'Copy')->set('email', $taken)->set('role', 'admin')->call('save')->assertHasErrors(['email']);
        }
    }
}
