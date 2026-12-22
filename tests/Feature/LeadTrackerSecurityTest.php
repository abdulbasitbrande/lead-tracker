<?php

namespace Tests\Feature;

use App\Http\Middleware\LogoutIdleUsers;
use App\Models\LeadDashboard;
use App\Models\LeadDashboardUser;
use App\Models\Organization;
use App\Models\User;
use App\Models\UserLoginLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use Tests\TestCase;

/**
 * What the CRM did around the Lead Dashboards pages and Lead Tracker does on its own: signing the team out after
 * 20 minutes without activity, keeping a log of sign-ins and failed attempts, and the production settings
 * (secure cookies, the database time zone).
 */
class LeadTrackerSecurityTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    protected function setUp(): void
    {
        parent::setUp();

        Volt::mount([resource_path('views/livewire')]);
        $this->org = Organization::create(['name' => 'Brande', 'slug' => 'brande']);
    }

    private function user(string $name, ?string $role = 'Lead Dashboard Manager', ?Organization $org = null): User
    {
        $user = User::create([
            'name' => $name,
            'email' => strtolower(str_replace(' ', '.', $name)) . '@example.test',
            'password' => 'secret-pass',
            'org_id' => ($org ?? $this->org)->id,
        ]);
        if ($role) {
            $user->assignRole($role);
        }

        return $user;
    }

    private function signedIn(?User $user = null): User
    {
        $user ??= $this->user('Olivia Shaw');
        $this->actingAs($user);
        $this->get(route('lead-dashboards.index'))->assertOk();   // activity starts the clock

        return $user;
    }

    // ---------------------------------------------------------------- idle sign-out

    public function test_an_active_team_member_stays_signed_in(): void
    {
        $this->signedIn();

        $this->travel(19)->minutes();
        $this->get(route('lead-dashboards.users'))->assertOk();
        $this->travel(19)->minutes();
        $this->get(route('lead-dashboards.index'))->assertOk();
        $this->assertAuthenticated();
    }

    public function test_twenty_minutes_without_activity_signs_out(): void
    {
        $this->signedIn();

        $this->travel(20)->minutes();
        $this->get(route('lead-dashboards.users'))->assertRedirect(route('lead-dashboards.login'));
        $this->assertGuest();

        $this->get(route('lead-dashboards.login'))->assertOk()->assertSee('signed out after 20 minutes without activity');
        $this->get(route('lead-dashboards.users'))->assertRedirect(route('lead-dashboards.login'));   // and stays out

        // Without that notice on an ordinary visit; with it when the browser's own timer sent them here
        $this->get(route('lead-dashboards.login'))->assertOk()->assertDontSee('without activity');
        $this->get(route('lead-dashboards.login', ['idle' => 1]))->assertOk()->assertSee('signed out after 20 minutes without activity');
    }

    public function test_background_requests_do_not_keep_the_session_alive(): void
    {
        $this->signedIn();

        $this->travel(10)->minutes();
        $this->getJson(route('session.token'))->assertOk();
        $this->get(route('lead-dashboards.index'), ['X-Livewire' => 'true']);
        $this->getJson(route('lead-dashboards.index'));

        $this->travel(10)->minutes();
        $this->get(route('lead-dashboards.index'))->assertRedirect(route('lead-dashboards.login'));
        $this->assertGuest();
    }

    public function test_component_requests_after_the_limit_get_401_so_the_page_goes_to_sign_in(): void
    {
        $this->signedIn();

        $this->travel(25)->minutes();
        $this->getJson(route('lead-dashboards.index'))->assertStatus(401)->assertJson(['redirect' => route('lead-dashboards.login')]);
        $this->assertGuest();
    }

    public function test_the_still_here_ping_keeps_someone_working_in_one_page_signed_in(): void
    {
        $this->signedIn();

        $this->travel(15)->minutes();
        $this->postJson(route('session.active'))->assertNoContent();
        $this->travel(15)->minutes();
        $this->postJson(route('session.active'))->assertNoContent();
        $this->travel(15)->minutes();
        $this->get(route('lead-dashboards.index'))->assertOk();
        $this->assertAuthenticated();

        // The ping itself cannot revive an idle session
        $this->travel(21)->minutes();
        $this->postJson(route('session.active'))->assertStatus(401);
        $this->assertGuest();

        // Signed out, the ping is refused
        $this->postJson(route('session.active'))->assertStatus(401);
    }

    public function test_team_pages_carry_the_idle_timer_and_clients_get_none(): void
    {
        $this->signedIn();
        $this->get(route('lead-dashboards.index'))->assertSee(route('session.active'), false)->assertSee('lead-tracker-last-activity', false);

        // Signed-out visitors get no timer
        auth()->logout();
        $this->get(route('lead-dashboards.login'))->assertOk()->assertDontSee('lead-tracker-last-activity', false);

        // A client on their own dashboard: no timer, and never signed out for being idle
        $dashboard = LeadDashboard::create(['org_id' => $this->org->id, 'name' => 'Al Noor Clinic']);
        $login = LeadDashboardUser::create(['lead_dashboard_id' => $dashboard->id, 'name' => 'Noor', 'username' => 'noor', 'password' => 'secret-pass-1']);
        $this->actingAs($login, 'lead_dashboard');
        $this->get(route('lead-portal.home', $dashboard->slug))->assertOk()->assertDontSee('lead-tracker-last-activity', false);
        $this->travel(3)->hours();
        $this->get(route('lead-portal.leads.index', $dashboard->slug))->assertOk();
        $this->assertAuthenticatedAs($login, 'lead_dashboard');
    }

    public function test_a_team_member_inside_a_client_dashboard_has_the_timer_and_is_signed_out_when_idle(): void
    {
        $this->signedIn();
        $dashboard = LeadDashboard::create(['org_id' => $this->org->id, 'name' => 'Al Noor Clinic']);
        LeadDashboardUser::create(['lead_dashboard_id' => $dashboard->id, 'name' => 'Noor', 'username' => 'noor', 'password' => 'secret-pass-1']);

        $this->post(route('lead-dashboards.open', $dashboard))->assertRedirect();
        $this->get(route('lead-portal.home', $dashboard->slug))->assertOk()->assertSee('lead-tracker-last-activity', false);

        $this->travel(21)->minutes();
        $this->get(route('lead-portal.home', $dashboard->slug))->assertRedirect(route('lead-dashboards.login'));
        $this->assertGuest('web');
        // The whole session ended, so the client dashboard they had open is closed too
        $this->app['auth']->forgetGuards();
        $this->get(route('lead-portal.home', $dashboard->slug))->assertRedirect(route('lead-portal.login', $dashboard->slug));
        $this->assertGuest('lead_dashboard');
    }

    public function test_a_public_page_carries_on_signed_out(): void
    {
        $this->signedIn();
        $dashboard = LeadDashboard::create(['org_id' => $this->org->id, 'name' => 'Al Noor Clinic']);

        $this->travel(30)->minutes();
        $this->get(route('lead-portal.login', $dashboard->slug))->assertOk();
        $this->assertGuest();
    }

    public function test_idle_sign_out_can_be_switched_off(): void
    {
        config(['auth.idle_timeout' => 0]);
        $this->signedIn();

        $this->travel(90)->minutes();
        $this->get(route('lead-dashboards.index'))->assertOk()->assertDontSee('lead-tracker-last-activity', false);
        $this->assertNull(session(LogoutIdleUsers::SESSION_KEY));
    }

    // ---------------------------------------------------------------- sign-in log

    public function test_sign_ins_and_failed_attempts_are_logged(): void
    {
        $olivia = $this->user('Olivia Shaw');
        $outsider = $this->user('No Access', null);
        $post = fn (string $email, string $password) => $this->withHeaders(['User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/131.0 Safari/537.36'])
            ->post(route('lead-dashboards.login.post'), ['email' => $email, 'password' => $password]);

        $post($olivia->email, 'wrong-pass')->assertSessionHasErrors('email');
        $post('nobody@example.test', 'whatever')->assertSessionHasErrors('email');
        $post($outsider->email, 'secret-pass')->assertSessionHasErrors('email');
        $this->assertGuest();
        $post($olivia->email, 'secret-pass')->assertRedirect(route('lead-dashboards.index'));

        $rows = UserLoginLog::orderBy('id')->get();
        $this->assertSame(
            [[$olivia->id, $olivia->email, 'failed'], [null, 'nobody@example.test', 'failed'], [$outsider->id, $outsider->email, 'failed'], [$olivia->id, $olivia->email, 'success']],
            $rows->map(fn ($r) => [$r->user_id, $r->email, $r->status])->all(),
        );
        // Every row belongs to the organization (the only one installed), with where it came from
        $this->assertSame([$this->org->id], $rows->pluck('organization_id')->unique()->values()->all());
        $this->assertSame(['127.0.0.1'], $rows->pluck('ip_address')->unique()->values()->all());
        $this->assertSame(['browser' => 'Chrome', 'os' => 'Windows'], $rows->last()->device());
        $this->assertNotNull($rows->last()->login_at);
    }

    public function test_a_clients_sign_in_is_not_in_the_teams_log(): void
    {
        $dashboard = LeadDashboard::create(['org_id' => $this->org->id, 'name' => 'Al Noor Clinic']);
        LeadDashboardUser::create(['lead_dashboard_id' => $dashboard->id, 'name' => 'Noor', 'username' => 'noor', 'password' => 'secret-pass-1']);

        $this->post(route('lead-portal.login.post', $dashboard->slug), ['username' => 'noor', 'password' => 'wrong'])->assertSessionHasErrors();
        $this->post(route('lead-portal.login.post', $dashboard->slug), ['username' => 'noor', 'password' => 'secret-pass-1'])->assertRedirect();
        $this->assertAuthenticated('lead_dashboard');

        $this->assertSame(0, UserLoginLog::count());
    }

    public function test_admins_see_the_sign_ins_of_their_organization_only(): void
    {
        $olivia = $this->user('Olivia Shaw');
        $rami = $this->user('Rami Member', 'Lead Dashboard Member');
        $elsewhere = Organization::create(['name' => 'Other Agency', 'slug' => 'other-agency']);
        $stranger = $this->user('Sam Stranger', 'Lead Dashboard Manager', $elsewhere);

        $log = fn (User $u, string $status, string $ip, int $minutesAgo) => UserLoginLog::create([
            'user_id' => $u->id, 'organization_id' => $u->org_id, 'email' => $u->email, 'ip_address' => $ip, 'status' => $status,
            'user_agent' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 Version/17.0 Safari/605.1.15', 'login_at' => now()->subMinutes($minutesAgo),
        ]);
        $log($olivia, 'success', '203.0.113.10', 5);
        $log($rami, 'failed', '198.51.100.7', 3);
        $log($stranger, 'success', '192.0.2.99', 1);
        UserLoginLog::create(['user_id' => null, 'organization_id' => $this->org->id, 'email' => 'guess@example.test', 'ip_address' => '198.51.100.8', 'status' => 'failed', 'login_at' => now()]);

        $this->actingAs($olivia);
        $this->get(route('lead-dashboards.sign-ins'))->assertOk()
            ->assertSeeInOrder(['Sign-ins', '2 failed attempts today', 'Nobody with this email', 'guess@example.test', 'Rami Member', 'Olivia Shaw'])
            ->assertSee('203.0.113.10')->assertSee('Safari')->assertSee('macOS')
            ->assertDontSee('Sam Stranger')->assertDontSee('192.0.2.99');
        // In the menu, for admins
        $this->get(route('lead-dashboards.index'))->assertSee(route('lead-dashboards.sign-ins'), false);

        Volt::test('lead-dashboards.sign-ins')->set('status', 'failed')->assertSee('Rami Member')->assertSee('guess@example.test')->assertDontSee('203.0.113.10')
            ->set('status', 'success')->assertSee('203.0.113.10')->assertDontSee('Rami Member')
            ->set('status', '')->set('search', 'rami')->assertSee('Rami Member')->assertDontSee('guess@example.test')
            ->set('search', '198.51.100.8')->assertSee('guess@example.test')->assertDontSee('Rami Member')
            ->set('search', 'no-such-thing')->assertSee('Nothing matches these filters.')
            ->call('clearFilters')->assertSee('Olivia Shaw')->assertSee('Rami Member');

        // Members cannot open it, and have no menu link
        $this->actingAs($rami);
        $this->get(route('lead-dashboards.sign-ins'))->assertForbidden();
        $this->get(route('lead-dashboards.index'))->assertOk()->assertDontSee(route('lead-dashboards.sign-ins'), false);
    }

    // ---------------------------------------------------------------- production settings

    /** What a config file gives with these .env values (and none of the other $keys set) */
    private function configWith(string $file, array $keys, array $env): array
    {
        $before = [];
        foreach ($keys as $key) {
            $before[$key] = [$_ENV[$key] ?? null, $_SERVER[$key] ?? null, getenv($key)];
            unset($_ENV[$key], $_SERVER[$key]);
            putenv($key);
            if (array_key_exists($key, $env)) {
                $_ENV[$key] = $_SERVER[$key] = $env[$key];
                putenv("$key={$env[$key]}");
            }
        }
        try {
            return require config_path($file . '.php');
        } finally {
            foreach ($before as $key => [$e, $s, $g]) {
                unset($_ENV[$key], $_SERVER[$key]);
                putenv($key);
                if ($e !== null) {
                    $_ENV[$key] = $e;
                }
                if ($s !== null) {
                    $_SERVER[$key] = $s;
                }
                if ($g !== false) {
                    putenv("$key=$g");
                }
            }
        }
    }

    private function secureCookieWith(array $env): mixed
    {
        return $this->configWith('session', ['APP_URL', 'FORCE_HTTPS', 'SESSION_SECURE_COOKIE'], $env)['secure'];
    }

    public function test_the_session_cookie_is_https_only_whenever_the_app_is_served_over_https(): void
    {
        $this->assertTrue($this->secureCookieWith(['APP_URL' => 'https://leads.example.com']));
        $this->assertTrue($this->secureCookieWith(['APP_URL' => 'http://leads.example.com', 'FORCE_HTTPS' => 'true']));
        // A local try-out on http:// keeps working
        $this->assertFalse($this->secureCookieWith(['APP_URL' => 'http://localhost:8000']));
        $this->assertFalse($this->secureCookieWith(['APP_URL' => 'http://localhost:8000', 'FORCE_HTTPS' => 'false']));
        // The setting itself wins either way
        $this->assertFalse($this->secureCookieWith(['APP_URL' => 'https://leads.example.com', 'SESSION_SECURE_COOKIE' => 'false']));
        $this->assertTrue($this->secureCookieWith(['APP_URL' => 'http://localhost:8000', 'SESSION_SECURE_COOKIE' => 'true']));
    }

    public function test_mysql_reads_and_writes_times_in_uae_time_as_the_crm_did(): void
    {
        $this->assertSame('+04:00', config('database.connections.mysql.timezone'));
        $this->assertSame('+04:00', config('database.connections.mariadb.timezone'));
        $this->assertSame('Asia/Dubai', config('app.timezone'));
        $this->assertSame(20, config('auth.idle_timeout'));
    }

    public function test_the_crms_mail_settings_work_as_they_are(): void
    {
        $keys = ['MAIL_SCHEME', 'MAIL_ENCRYPTION', 'SENDGRID_API_KEY'];
        $scheme = fn (array $env) => $this->configWith('mail', $keys, $env)['mailers']['smtp']['scheme'];

        // MAIL_ENCRYPTION, as older .env files have it
        $this->assertSame('smtp', $scheme(['MAIL_ENCRYPTION' => 'tls']));
        $this->assertSame('smtps', $scheme(['MAIL_ENCRYPTION' => 'ssl']));
        $this->assertSame('smtp', $scheme(['MAIL_ENCRYPTION' => 'STARTTLS']));
        // MAIL_SCHEME wins, in either spelling
        $this->assertSame('smtps', $scheme(['MAIL_SCHEME' => 'smtps', 'MAIL_ENCRYPTION' => 'tls']));
        $this->assertSame('smtp', $scheme(['MAIL_SCHEME' => 'tls']));
        // Not set, "null" or anything else: the mailer decides from the port
        $this->assertNull($scheme([]));
        $this->assertNull($scheme(['MAIL_SCHEME' => 'null']));
        $this->assertNull($scheme(['MAIL_ENCRYPTION' => 'none']));

        $sendgrid = $this->configWith('mail', $keys, ['SENDGRID_API_KEY' => 'test-key'])['mailers']['sendgrid'];
        $this->assertSame(['smtp', 'smtp', 'smtp.sendgrid.net', 587, 'apikey', 'test-key'], [$sendgrid['transport'], $sendgrid['scheme'], $sendgrid['host'], $sendgrid['port'], $sendgrid['username'], $sendgrid['password']]);

        // The mailer is built without complaint ("The tls scheme is not supported" was the CRM's old error)
        config(['mail.mailers.smtp.scheme' => $scheme(['MAIL_ENCRYPTION' => 'tls']), 'mail.mailers.sendgrid' => $sendgrid]);
        $this->assertInstanceOf(\Illuminate\Mail\Mailer::class, app('mail.manager')->mailer('smtp'));
        $this->assertInstanceOf(\Illuminate\Mail\Mailer::class, app('mail.manager')->mailer('sendgrid'));
    }

    // ---------------------------------------------------------------- Head of Client Service

    public function test_a_head_of_client_service_has_an_admins_rights_as_in_the_crm(): void
    {
        // The role comes with the migrations, for accounts brought over from the CRM
        $head = $this->user('Hana Head', 'Head of Client Service');
        $dashboard = LeadDashboard::create(['org_id' => $this->org->id, 'name' => 'Al Noor Clinic']);

        $this->assertTrue($head->isAdmin());
        $this->assertTrue(\App\Services\LeadDashboard\LeadDashboardAccess::seesAll($head));
        $this->assertTrue(\App\Services\LeadDashboard\LeadDashboardAccess::canAccess($head, $dashboard));

        $this->post(route('lead-dashboards.login.post'), ['email' => $head->email, 'password' => 'secret-pass'])->assertRedirect(route('lead-dashboards.index'));
        $this->get(route('lead-dashboards.index'))->assertOk()->assertSee('Al Noor Clinic')->assertSee('New lead dashboard');
        $this->get(route('lead-dashboards.show', $dashboard))->assertOk();
        $this->get(route('lead-dashboards.activity'))->assertOk();
        $this->get(route('lead-dashboards.sign-ins'))->assertOk();
        // Named with the other super admins, not listed as a person to edit
        $this->user('Sara Super', 'Admin');
        $this->get(route('lead-dashboards.users'))->assertOk()->assertSee('Super admins see every client dashboard too, without being listed here: Hana Head, Sara Super.');

        // Another organization's stays closed to them
        $elsewhere = Organization::create(['name' => 'Other Agency', 'slug' => 'other-agency']);
        $foreign = LeadDashboard::create(['org_id' => $elsewhere->id, 'name' => 'Rose Garden Spa']);
        $this->assertFalse(\App\Services\LeadDashboard\LeadDashboardAccess::canAccess($head, $foreign));
        $this->get(route('lead-dashboards.show', $foreign))->assertStatus(404);

        // Without the role, no rights
        $this->assertFalse($this->user('Plain Person', null)->isAdmin());
    }
}
