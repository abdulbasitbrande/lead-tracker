<?php

namespace Tests\Feature;

use App\Models\LeadDashboard;
use App\Models\LeadDashboardLead;
use App\Models\LeadDashboardUser;
use App\Models\Organization;
use App\Models\User;
use App\Models\UserLoginLog;
use App\Services\LeadDashboard\LeadDashboardAccess;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Livewire\Volt\Volt;
use Tests\TestCase;

/**
 * "php artisan lead-tracker:import-crm" (docs/EXTRACTION.md, "Moving the CRM's leads over"): the CRM's Lead Dashboards
 * data arrives in an empty Lead Tracker with its ids, and everything keeps working. The CRM here is a second database
 * with the CRM's shape: more columns, other roles, other people, and the values the CRM had before November 2026.
 */
class LeadTrackerCrmImportTest extends TestCase
{
    use RefreshDatabase;

    private string $crmFile;

    protected function setUp(): void
    {
        parent::setUp();

        Volt::mount([resource_path('views/livewire')]);

        $this->crmFile = storage_path('framework/testing/crm-' . uniqid() . '.sqlite');
        touch($this->crmFile);
        config(['database.connections.crm' => ['driver' => 'sqlite', 'database' => $this->crmFile, 'prefix' => '', 'foreign_key_constraints' => true]]);
        DB::purge('crm');

        $this->buildCrm();
    }

    protected function tearDown(): void
    {
        DB::disconnect('crm');
        @unlink($this->crmFile);

        parent::tearDown();
    }

    /** The lead tables are Lead Tracker's own (they are the CRM's); around them, what only the CRM has */
    private function buildCrm(): void
    {
        Artisan::call('migrate', ['--database' => 'crm', '--force' => true]);
        $crm = DB::connection('crm');
        $schema = Schema::connection('crm');
        $schema->table('users', function (Blueprint $table) {
            $table->string('theme')->nullable();
            $table->string('smtp_password')->nullable();
        });
        // The CRM's organizations have a title and a logo; the other branding columns are Lead Tracker's
        $schema->table('organizations', fn (Blueprint $table) => $table->dropColumn(['brand_name', 'favicon_path', 'privacy_url']));
        $schema->table('organizations', fn (Blueprint $table) => $table->string('crm_title')->nullable());
        $schema->table('notifications', fn (Blueprint $table) => $table->softDeletes());

        $now = now()->toDateTimeString();
        $stamp = ['created_at' => $now, 'updated_at' => $now];
        $crm->table('organizations')->insert(['id' => 7, 'name' => 'Brande', 'slug' => 'brande', 'crm_title' => 'Brande CRM', 'logo_path' => 'branding/brande.png', ...$stamp]);

        $crm->table('roles')->insert(['name' => 'SEO Tech', 'guard_name' => 'web', ...$stamp]);
        $roles = $crm->table('roles')->pluck('id', 'name');
        $people = [
            11 => ['Olivia Admin', ['Admin']],
            12 => ['Maya Manager', ['Lead Dashboard Manager']],
            13 => ['Rami Member', ['Lead Dashboard Member', 'SEO Tech']],
            14 => ['Hana Head', ['Head of Client Service']],
            15 => ['Sam Seo', ['SEO Tech']],            // nothing to do with the lead dashboards: stays behind
            16 => ['Carl Creator', ['SEO Tech']],       // created a dashboard, lost the role since: comes, cannot sign in
        ];
        foreach ($people as $id => [$name, $userRoles]) {
            $crm->table('users')->insert(['id' => $id, 'org_id' => 7, 'name' => $name, 'email' => strtolower(strtok($name, ' ')) . '@brande.test',
                'password' => Hash::make('team-pass-' . $id), 'avatar' => 'avatars/' . $id . '.jpg', 'theme' => 'dark', 'smtp_password' => 'not-for-lead-tracker', ...$stamp]);
            foreach ($userRoles as $role) {
                $crm->table('model_has_roles')->insert(['role_id' => $roles[$role], 'model_type' => User::class, 'model_id' => $id]);
            }
        }

        $crm->table('lead_dashboards')->insert(['id' => 21, 'org_id' => 7, 'client_id' => 99, 'name' => 'Al Noor Clinic', 'slug' => 'al-noor-clinic-abc123',
            'intake_token' => str_repeat('Kx9Qa', 8), 'landing_pages' => json_encode(['https://offer.alnoor.ae/implants']), 'currency' => 'AED',
            'is_active' => 1, 'created_by' => 16, ...$stamp]);
        // The owner's id is also a team member's id (12, Maya): the two are different people in different tables
        $crm->table('lead_dashboard_users')->insert([
            ['id' => 12, 'lead_dashboard_id' => 21, 'name' => 'Dr Noor', 'username' => 'alnoor', 'email' => 'noor@alnoor.ae', 'role' => 'owner', 'password' => Hash::make('client-pass-1'), 'is_active' => 1, 'email_new_leads' => 1, ...$stamp],
            ['id' => 32, 'lead_dashboard_id' => 21, 'name' => 'Sales Sami', 'username' => 'sami', 'email' => null, 'role' => 'sales_manager', 'password' => Hash::make('client-pass-2'), 'is_active' => 1, 'email_new_leads' => 1, ...$stamp],
        ]);
        $lead = fn (int $id, array $more) => ['id' => $id, 'lead_dashboard_id' => 21, 'lead_date' => today()->toDateString(), 'name' => 'Lead ' . $id, 'phone' => '+9715000000' . $id,
            'quality' => null, 'sql_status' => null, 'owner_id' => null, 'origin' => 'form', 'extra' => null, 'deleted_at' => null, ...$stamp, ...$more];
        $crm->table('lead_dashboard_leads')->insert([
            $lead(41, ['quality' => 'sales_qualified', 'owner_id' => 32, 'extra' => json_encode(['budget' => '5000'])]),   // as the CRM had it before November 2026
            $lead(42, ['quality' => 'qualified', 'sql_status' => 'yes']),
            $lead(43, ['quality' => 'non_qualified', 'sql_status' => 'no']),
            $lead(44, ['deleted_at' => $now]),                                                                               // in the bin
        ]);
        $crm->table('lead_dashboard_activities')->insert([
            ['id' => 51, 'lead_dashboard_id' => 21, 'lead_id' => 41, 'actor_type' => LeadDashboardUser::class, 'actor_id' => 12, 'actor_name' => 'Dr Noor', 'type' => 'updated', 'description' => 'Quality set', ...$stamp],
            ['id' => 52, 'lead_dashboard_id' => 21, 'lead_id' => null, 'actor_type' => User::class, 'actor_id' => 12, 'actor_name' => 'Maya Manager', 'type' => 'updated', 'description' => 'Settings saved', ...$stamp],
        ]);
        $crm->table('lead_dashboard_tasks')->insert(['id' => 61, 'lead_dashboard_id' => 21, 'lead_id' => 41, 'title' => 'Call back', 'assigned_user_id' => 32, 'created_by_user_id' => 12, ...$stamp]);
        $crm->table('lead_dashboard_members')->insert(['id' => 71, 'lead_dashboard_id' => 21, 'user_id' => 13, ...$stamp]);
        $crm->table('lead_dashboard_audits')->insert(['id' => 81, 'org_id' => 7, 'user_id' => 12, 'user_name' => 'Maya Manager', 'user_role' => 'admin', 'lead_dashboard_id' => 21,
            'dashboard_name' => 'Al Noor Clinic', 'action' => 'settings', 'description' => 'Settings saved', 'in_client_dashboard' => 0, ...$stamp]);

        $alert = fn (string $id, string $type, int $who, ?string $deleted = null) => ['id' => $id, 'type' => 'App\Notifications\LeadDashboard\NewLeadReceived', 'notifiable_type' => $type,
            'notifiable_id' => $who, 'data' => json_encode(['title' => 'New lead: Lead 41']), 'deleted_at' => $deleted, ...$stamp];
        $crm->table('notifications')->insert([
            $alert('11111111-1111-4111-8111-111111111111', LeadDashboardUser::class, 12),
            $alert('22222222-2222-4222-8222-222222222222', LeadDashboardUser::class, 12, $now),   // deleted in the CRM
            $alert('33333333-3333-4333-8333-333333333333', User::class, 15),                       // a CRM alert
        ]);
        // As the CRM wrote them: no organization, and clients under their own ids
        $signIn = fn (int $who, ?string $email, string $status = 'success') => ['user_id' => $who, 'organization_id' => null, 'email' => $email, 'ip_address' => '203.0.113.5', 'status' => $status, 'login_at' => $now, ...$stamp];
        $crm->table('user_login_logs')->insert([
            $signIn(12, 'maya@brande.test'),
            $signIn(12, 'MAYA@brande.test', 'failed'),
            $signIn(12, 'noor@alnoor.ae'),      // the client with id 12
            $signIn(32, null),                  // another client
            $signIn(15, 'sam@brande.test'),     // stays behind with Sam
        ]);
    }

    private function crmCounts(): array
    {
        return collect(['organizations', 'users', 'lead_dashboards', 'lead_dashboard_users', 'lead_dashboard_leads', 'notifications', 'user_login_logs'])
            ->mapWithKeys(fn ($t) => [$t => DB::connection('crm')->table($t)->count()])->all();
    }

    public function test_a_dry_run_counts_and_changes_nothing(): void
    {
        $this->artisan('lead-tracker:import-crm', ['--dry-run' => true])
            ->expectsOutputToContain('Dry run: nothing was changed.')
            ->assertSuccessful();

        $this->assertSame([0, 0, 0, 0], [Organization::count(), User::count(), LeadDashboard::count(), LeadDashboardLead::withTrashed()->count()]);
    }

    public function test_the_crms_lead_dashboards_arrive_and_keep_working(): void
    {
        $before = $this->crmCounts();
        $this->artisan('lead-tracker:import-crm')->expectsOutputToContain('Done.')->assertSuccessful();

        // The organization, with Lead Tracker's columns only
        $org = Organization::sole();
        $this->assertSame([7, 'Brande', 'brande'], [$org->id, $org->name, $org->slug]);
        // The name clients saw (the CRM's title), and where the logo and photos are; the files are copied by hand
        $this->assertSame(['Brande CRM', 'branding/brande.png', null], [$org->brand_name, $org->logo_path, $org->privacy_url]);
        $this->assertSame('avatars/11.jpg', User::find(11)->avatar);
        $this->assertNull(User::find(11)->avatarUrl(), 'no picture until its file is here');

        // The people who ran the lead dashboards, with their ids and their roles by name; nobody else
        $this->assertSame([11, 12, 13, 14, 16], User::orderBy('id')->pluck('id')->all());
        $roles = fn (int $id) => User::find($id)->getRoleNames()->sort()->values()->all();
        $this->assertSame([['Admin'], ['Lead Dashboard Manager'], ['Lead Dashboard Member'], ['Head of Client Service'], []], [$roles(11), $roles(12), $roles(13), $roles(14), $roles(16)]);
        $this->assertTrue(LeadDashboardAccess::seesAll(User::find(14)), 'a Head of Client Service keeps an admin\'s rights');
        $this->assertFalse(LeadDashboardAccess::canManage(User::find(16)), 'named by a dashboard but without a role: cannot sign in');
        $this->assertFalse(Schema::hasColumn('users', 'smtp_password'));

        // The dashboard: same id, sign-in link, connection key and CRM client number
        $dashboard = LeadDashboard::sole();
        $this->assertSame([21, 7, 99, 'al-noor-clinic-abc123', str_repeat('Kx9Qa', 8), 16], [$dashboard->id, $dashboard->org_id, $dashboard->client_id, $dashboard->slug, $dashboard->intake_token, $dashboard->created_by]);
        $this->assertSame(['https://offer.alnoor.ae/implants'], $dashboard->landing_pages);
        $this->assertSame([12, 32], $dashboard->users()->orderBy('id')->pluck('id')->all());
        $this->assertSame([13], $dashboard->members()->pluck('users.id')->all());

        // Leads, with the old values brought up to date, and the bin kept
        $leads = LeadDashboardLead::withTrashed()->orderBy('id')->get()->keyBy('id');
        $this->assertSame([41, 42, 43, 44], $leads->keys()->all());
        $this->assertSame(['qualified', 'qualified'], [$leads[41]->quality, $leads[41]->sql_status], 'Sales Qualified → Qualified, SQL Qualified');
        $this->assertSame(['qualified', 'non_qualified'], [$leads[42]->sql_status, $leads[43]->sql_status], 'SQL Yes / No → Qualified / Non Qualified');
        $this->assertSame([32, ['budget' => '5000']], [$leads[41]->owner_id, $leads[41]->extra]);
        $this->assertTrue($leads[44]->trashed());
        $this->assertSame([2, 1, 1], [DB::table('lead_dashboard_activities')->count(), DB::table('lead_dashboard_tasks')->count(), DB::table('lead_dashboard_audits')->count()]);

        // The clients' alerts that were not deleted; the CRM's other alerts stay behind
        $this->assertSame(['11111111-1111-4111-8111-111111111111'], DB::table('notifications')->pluck('id')->all());
        $this->assertSame(1, LeadDashboardUser::find(12)->unreadNotifications()->count());

        // The team's own sign-ins, now with the organization; not the client who shares Maya's id, not Sam's
        $this->assertSame([[12, 'maya@brande.test', 'success', 7], [12, 'MAYA@brande.test', 'failed', 7]],
            UserLoginLog::orderBy('id')->get()->map(fn ($r) => [$r->user_id, $r->email, $r->status, $r->organization_id])->all());

        // Nothing was written to the CRM's database
        $this->assertSame($before, $this->crmCounts());
        $this->assertSame('sales_qualified', DB::connection('crm')->table('lead_dashboard_leads')->where('id', 41)->value('quality'));

        // Everyone signs in as before, and the app works on what arrived
        $this->post(route('lead-dashboards.login.post'), ['email' => 'maya@brande.test', 'password' => 'team-pass-12'])->assertRedirect(route('lead-dashboards.index'));
        $this->get(route('lead-dashboards.index'))->assertOk()->assertSee('Al Noor Clinic');
        $this->get(route('lead-dashboards.show', 21))->assertOk()->assertSee($dashboard->snippetUrl());
        $this->get(route('lead-dashboards.sign-ins'))->assertOk()->assertSee('Maya Manager');
        $this->post(route('logout'));
        $this->app['auth']->forgetGuards();

        $this->post(route('lead-portal.login.post', $dashboard->slug), ['username' => 'alnoor', 'password' => 'client-pass-1'])->assertRedirect(route('lead-portal.home', $dashboard->slug));
        $this->get(route('lead-portal.leads.index', $dashboard->slug))->assertOk()->assertSee('Lead 41')->assertDontSee('Lead 44');

        // A landing page still posting with the same key adds a lead after the highest id that arrived
        $this->postJson(route('lead-intake.store', $dashboard->intake_token), ['name' => 'After The Move', 'phone' => '+971501234567'])->assertCreated();
        $this->assertSame(45, LeadDashboardLead::where('name', 'After The Move')->value('id'));
    }

    public function test_it_only_goes_into_an_empty_lead_tracker(): void
    {
        $this->artisan('lead-tracker:import-crm')->assertSuccessful();
        $this->artisan('lead-tracker:import-crm')->expectsOutputToContain('already has data')->assertFailed();
        $this->assertSame([1, 5, 1, 4], [Organization::count(), User::count(), LeadDashboard::count(), LeadDashboardLead::withTrashed()->count()]);
    }

    public function test_a_wrong_connection_or_a_crm_without_lead_tables_is_refused(): void
    {
        $this->artisan('lead-tracker:import-crm', ['--database' => 'nowhere'])->expectsOutputToContain('is not a second database connection')->assertFailed();
        // The app's own database is not "the CRM"
        $this->artisan('lead-tracker:import-crm', ['--database' => DB::getDefaultConnection()])->expectsOutputToContain('is not a second database connection')->assertFailed();

        Schema::connection('crm')->drop('lead_dashboard_audits');
        $this->artisan('lead-tracker:import-crm')->expectsOutputToContain('has no "lead_dashboard_audits" table')->assertFailed();
        $this->assertSame(0, Organization::count());
    }

    public function test_a_failure_part_way_leaves_lead_tracker_empty(): void
    {
        // A lead pointing at a dashboard the CRM no longer has: the copy stops, and nothing stays behind
        DB::connection('crm')->statement('PRAGMA foreign_keys = OFF');
        DB::connection('crm')->table('lead_dashboard_leads')->where('id', 43)->update(['lead_dashboard_id' => 999]);

        try {
            $this->artisan('lead-tracker:import-crm')->run();
            $this->fail('The import should have stopped.');
        } catch (\Illuminate\Database\QueryException) {
            // expected
        }

        $this->assertSame([0, 0, 0, 0], [Organization::count(), User::count(), LeadDashboard::count(), LeadDashboardLead::withTrashed()->count()]);
    }
}
