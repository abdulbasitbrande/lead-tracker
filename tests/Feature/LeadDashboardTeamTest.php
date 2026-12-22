<?php

namespace Tests\Feature;

use App\Models\LeadDashboard;
use App\Models\LeadDashboardActivity;
use App\Models\LeadDashboardLead;
use App\Models\LeadDashboardTask;
use App\Models\LeadDashboardUser;
use App\Models\Organization;
use App\Notifications\LeadDashboard\NewLeadReceived;
use App\Notifications\LeadDashboard\TeamAlert;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Livewire\Volt\Volt;
use Tests\TestCase;

/**
 * Client Lead Dashboards, the client's own sales team (docs/lead-dashboards.md, "Team and roles"): logins with
 * roles, sales managers seeing only their own leads, assigning leads, and working them with notes, calls and
 * scheduled tasks like CRM-H.
 */
class LeadDashboardTeamTest extends TestCase
{
    use RefreshDatabase;

    private LeadDashboard $dashboard;

    private LeadDashboardUser $owner;

    private LeadDashboardUser $head;

    private LeadDashboardUser $qualifier;

    private LeadDashboardUser $sara;

    private LeadDashboardUser $omar;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutDefer();
        Http::preventStrayRequests();
        Volt::mount([resource_path('views/livewire')]);

        $org = Organization::create(['name' => 'Brande', 'slug' => 'brande']);
        $this->dashboard = LeadDashboard::create(['org_id' => $org->id, 'name' => 'Humyn Website', 'landing_pages' => ['https://humyn.ae']]);
        $this->owner = $this->member('Olivia Owner', 'owner');
        $this->head = $this->member('Hassan Head', 'head_of_sales');
        $this->qualifier = $this->member('Quinn Qualifier', 'qualifier');
        $this->sara = $this->member('Sara Sales', 'sales_manager');
        $this->omar = $this->member('Omar Sales', 'sales_manager');
    }

    private function member(string $name, string $role): LeadDashboardUser
    {
        return LeadDashboardUser::create([
            'lead_dashboard_id' => $this->dashboard->id, 'name' => $name, 'role' => $role,
            'username' => strtolower(strtok($name, ' ')), 'email' => strtolower(strtok($name, ' ')) . '@humyn.ae', 'password' => 'secret-pass-1',
        ]);
    }

    private function lead(string $name, ?LeadDashboardUser $owner = null, array $attributes = []): LeadDashboardLead
    {
        return LeadDashboardLead::create(['lead_dashboard_id' => $this->dashboard->id, 'lead_date' => today(), 'name' => $name, 'phone' => '+971500000001', 'owner_id' => $owner?->id, ...$attributes]);
    }

    private function as(LeadDashboardUser $user): self
    {
        auth('lead_dashboard')->logout();
        $this->actingAs($user, 'lead_dashboard');

        return $this;
    }

    private function slug(): string
    {
        return $this->dashboard->slug;
    }

    // ---------------------------------------------------------------- team

    public function test_owner_adds_team_members_by_role(): void
    {
        $this->as($this->owner)->get(route('lead-portal.team', $this->slug()))->assertOk()
            ->assertSee('Hassan Head')->assertSee('Head of Sales')->assertSee('Qualifier')->assertSee('Sales Manager');

        $team = Volt::test('lead-portal.team', ['slug' => $this->slug()])
            ->call('openAdd')
            ->set('form.name', 'Nadia New')
            ->set('form.username', 'Nadia')
            ->set('form.email', 'nadia@humyn.ae')
            ->set('form.role', 'sales_manager')
            ->call('add')
            ->assertHasNoErrors();
        $nadia = LeadDashboardUser::where('username', 'nadia')->sole();
        $this->assertSame(['sales_manager', $this->dashboard->id], [$nadia->role, $nadia->lead_dashboard_id]);
        $this->assertTrue(Hash::check($team->get('credentials')['password'], $nadia->password));

        // Nadia can sign in at the dashboard's link straight away
        auth('lead_dashboard')->logout();
        $this->post(route('lead-portal.login.post', $this->slug()), ['username' => 'nadia', 'password' => $team->get('credentials')['password']])
            ->assertRedirect(route('lead-portal.home', $this->slug()));

        // Change her role, reset her password, disable her
        $this->as($this->owner);
        Volt::test('lead-portal.team', ['slug' => $this->slug()])
            ->call('setRole', $nadia->id, 'qualifier')
            ->call('startReset', $nadia->id)->set('resetPassword', 'brand-new-pass')->call('savePassword')
            ->call('toggleActive', $nadia->id);
        $nadia->refresh();
        $this->assertSame('qualifier', $nadia->role);
        $this->assertTrue(Hash::check('brand-new-pass', $nadia->password));
        $this->assertFalse($nadia->is_active);
    }

    public function test_only_owners_and_heads_manage_the_team_and_heads_cannot_touch_owners(): void
    {
        foreach ([$this->qualifier, $this->sara] as $user) {
            $this->as($user)->get(route('lead-portal.team', $this->slug()))->assertForbidden();
        }

        $this->as($this->head);
        Volt::test('lead-portal.team', ['slug' => $this->slug()])
            ->call('openAdd')->set('form.name', 'Sneaky')->set('form.username', 'sneaky')->set('form.role', 'owner')->call('add')
            ->assertHasErrors('form.role');
        Volt::test('lead-portal.team', ['slug' => $this->slug()])->call('setRole', $this->owner->id, 'sales_manager')->assertForbidden();
        $this->assertSame('owner', $this->owner->fresh()->role);

        // A head can still promote a sales manager
        Volt::test('lead-portal.team', ['slug' => $this->slug()])->call('setRole', $this->sara->id, 'qualifier');
        $this->assertSame('qualifier', $this->sara->fresh()->role);
    }

    public function test_the_last_owner_cannot_be_removed_or_demoted_and_nobody_changes_themselves_here(): void
    {
        $other = $this->member('Second Owner', 'owner');
        $this->as($this->owner);
        Volt::test('lead-portal.team', ['slug' => $this->slug()])->call('remove', $other->id);
        $this->assertModelMissing($other);

        Volt::test('lead-portal.team', ['slug' => $this->slug()])->call('setRole', $this->owner->id, 'qualifier')->assertForbidden();
        $this->assertSame('owner', $this->owner->fresh()->role);
    }

    public function test_removing_a_member_unassigns_their_leads(): void
    {
        $lead = $this->lead('Kept Lead', $this->sara);
        $this->as($this->owner);
        Volt::test('lead-portal.team', ['slug' => $this->slug()])->call('remove', $this->sara->id)->assertDispatched('lead-toast');
        $this->assertModelMissing($this->sara);
        $this->assertNull($lead->fresh()->owner_id);
    }

    // ---------------------------------------------------------------- who sees what

    public function test_sales_managers_only_see_their_own_leads(): void
    {
        $saraLead = $this->lead('Sara Lead', $this->sara);
        $omarLead = $this->lead('Omar Lead', $this->omar);
        $unassigned = $this->lead('Nobody Lead');

        $this->as($this->sara);
        $this->get(route('lead-portal.leads.index', $this->slug()))->assertOk()->assertSee('Sara Lead')->assertDontSee('Omar Lead')->assertDontSee('Nobody Lead');
        $this->get(route('lead-portal.home', $this->slug()))->assertOk()->assertDontSee('Omar Lead');
        $this->get(route('lead-portal.leads.index', [$this->slug(), 'lead' => $saraLead->id]))->assertOk()->assertSee('Sara Lead');
        $this->get(route('lead-portal.leads.index', [$this->slug(), 'lead' => $omarLead->id]))->assertOk()->assertDontSee('Omar Lead');
        $this->get(route('lead-portal.leads.index', [$this->slug(), 'lead' => $unassigned->id]))->assertOk()->assertDontSee('Nobody Lead');
        $this->assertSame(1, \App\Services\LeadDashboard\LeadStats::for($this->dashboard->id, '30', $this->sara)['kpis']['total']);

        $csv = $this->get(route('lead-portal.export', [$this->slug(), 'csv']))->streamedContent();
        $this->assertStringContainsString('Sara Lead', $csv);
        $this->assertStringNotContainsString('Omar Lead', $csv);

        // Not through Livewire actions either
        $list = Volt::test('lead-portal.leads.index', ['slug' => $this->slug()]);
        try {
            $list->call('saveCell', $omarLead->id, 'converted', 'yes');
            $this->fail('Expected not found');
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
        }
        $this->assertNull($omarLead->fresh()->converted);

        // Activity: only their leads
        \App\Services\LeadDashboard\LeadHistory::record($this->dashboard, $omarLead, 'note', 'Secret note on Omar lead', null, ['actor_type' => 'client', 'actor_id' => $this->omar->id, 'actor_name' => 'Omar']);
        $this->get(route('lead-portal.activity', $this->slug()))->assertOk()->assertDontSee('Secret note on Omar lead');

        // Everyone else sees all three
        foreach ([$this->owner, $this->head, $this->qualifier] as $user) {
            $this->as($user)->get(route('lead-portal.leads.index', $this->slug()))->assertSee('Sara Lead')->assertSee('Omar Lead')->assertSee('Nobody Lead');
        }
    }

    public function test_sales_managers_cannot_assign_delete_or_import(): void
    {
        $lead = $this->lead('Sara Lead', $this->sara);
        $this->as($this->sara);

        // Assigned To is read-only for them on the sheet, and refused if sent anyway
        $this->get(route('lead-portal.leads.index', $this->slug()))->assertOk()->assertDontSee('aria-label="Assign the selected leads"', false);
        $this->assertFalse(Volt::test('lead-portal.leads.index', ['slug' => $this->slug()])->call('saveCell', $lead->id, 'owner_id', (string) $this->omar->id)->effects['returns'][0]);
        Volt::test('lead-portal.leads.index', ['slug' => $this->slug()])->set('selected', [(string) $lead->id])->call('bulkDelete')->assertForbidden();
        Volt::test('lead-portal.leads.index', ['slug' => $this->slug()])->call('import')->assertForbidden();
        $this->assertSame($this->sara->id, $lead->fresh()->owner_id);

        // A lead a sales manager adds is theirs
        Volt::test('lead-portal.leads.index', ['slug' => $this->slug()])->set('form.name', 'Walk In')->set('form.owner_id', (string) $this->omar->id)->call('addLead')->assertHasNoErrors();
        $this->assertSame($this->sara->id, LeadDashboardLead::where('name', 'Walk In')->sole()->owner_id);
    }

    // ---------------------------------------------------------------- assigning

    public function test_qualifier_assigns_leads_and_the_sales_manager_is_told(): void
    {
        $lead = $this->lead('Hot Prospect');
        $other = $this->lead('Another One');
        $this->as($this->qualifier);

        Volt::test('lead-portal.leads.index', ['slug' => $this->slug()])
            ->call('saveCell', $lead->id, 'quality', 'qualified')
            ->call('saveCell', $lead->id, 'owner_id', (string) $this->sara->id)->assertHasNoErrors();
        $lead->refresh();
        $this->assertSame([$this->sara->id, 'Sara Sales'], [$lead->owner_id, $lead->assigned_to], 'the sheet\'s Assigned To shows the owner');
        $this->assertSame('Assigned to', LeadDashboardActivity::where('lead_id', $lead->id)->latest('id')->first()->changes['assigned_to']['label']);

        $alert = $this->sara->notifications()->sole();
        $this->assertSame(TeamAlert::class, $alert->type);
        $this->assertSame('Lead assigned to you: Hot Prospect', $alert->data['title']);

        // Reassigning moves Sara's open tasks on the lead to the new owner
        $task = LeadDashboardTask::create(['lead_dashboard_id' => $this->dashboard->id, 'lead_id' => $lead->id, 'title' => 'Call back', 'assigned_user_id' => $this->sara->id, 'due_at' => now()->addDay()]);
        Volt::test('lead-portal.leads.index', ['slug' => $this->slug()])->call('saveCell', $lead->id, 'owner_id', (string) $this->omar->id);
        $this->assertSame($this->omar->id, $task->fresh()->assigned_user_id);
        Volt::test('lead-portal.leads.index', ['slug' => $this->slug()])->call('saveCell', $lead->id, 'owner_id', (string) $this->sara->id);

        // Bulk from the list
        Volt::test('lead-portal.leads.index', ['slug' => $this->slug()])->set('selected', [(string) $other->id])->call('bulkAssign', $this->omar->id);
        $this->assertSame($this->omar->id, $other->fresh()->owner_id);

        // Another dashboard's login cannot be given a lead
        $elsewhere = LeadDashboard::create(['org_id' => $this->dashboard->org_id, 'name' => 'Other']);
        $stranger = LeadDashboardUser::create(['lead_dashboard_id' => $elsewhere->id, 'name' => 'Stranger', 'username' => 'stranger', 'password' => 'secret-pass-1']);
        try {
            Volt::test('lead-portal.leads.index', ['slug' => $this->slug()])->call('saveCell', $lead->id, 'owner_id', (string) $stranger->id);
            $this->fail('Expected not found');
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
        }
        $this->assertSame($this->sara->id, $lead->fresh()->owner_id);
    }

    public function test_new_lead_alerts_go_to_owners_heads_and_qualifiers_not_sales_managers(): void
    {
        $this->postJson(route('lead-intake.store', $this->dashboard->intake_token), ['name' => 'Fresh', 'email' => 'fresh@example.com'])->assertCreated();

        foreach ([$this->owner, $this->head, $this->qualifier] as $user) {
            $this->assertSame(NewLeadReceived::class, $user->notifications()->sole()->type, $user->name);
        }
        $this->assertSame(0, $this->sara->notifications()->count());
    }

    // ---------------------------------------------------------------- working leads, tasks

    public function test_sales_manager_works_their_leads_on_the_sheet_and_has_tasks(): void
    {
        $lead = $this->lead('Work Me', $this->sara);
        $this->as($this->sara);

        $sheet = Volt::test('lead-portal.leads.index', ['slug' => $this->slug()]);
        $sheet->call('saveCell', $lead->id, 'sales_comments', 'Rang twice, no answer')
            ->call('saveCell', $lead->id, 'followup_required', 'yes')
            ->call('saveCell', $lead->id, 'followup1_date', today()->toDateString());
        $lead->refresh();
        $this->assertSame(['Rang twice, no answer', 'yes', 'contacted'], [$lead->sales_comments, $lead->followup_required, $lead->status]);
        $this->assertSame('Sara Sales', LeadDashboardActivity::where('lead_id', $lead->id)->latest('id')->first()->actor_name);

        // Follow-up date today: due on the sheet and the overview
        $this->assertSame(1, \App\Services\LeadDashboard\LeadStats::for($this->dashboard->id, '30', $this->sara)['kpis']['followups_due']);
        Volt::test('lead-portal.leads.index', ['slug' => $this->slug()])->set('followup', 'due')->assertSee('Work Me');
        $sheet->call('saveCell', $lead->id, 'followup1_status', 'Spoke, sending prices');
        $this->assertSame(0, \App\Services\LeadDashboard\LeadStats::for($this->dashboard->id, '30', $this->sara)['kpis']['followups_due']);

        // Tasks: their own to-dos
        Volt::test('lead-portal.tasks', ['slug' => $this->slug()])
            ->set('newTask.title', 'Send price list')->set('newTask.type', 'email')->set('newTask.due_at', now()->addDays(2)->format('Y-m-d\TH:i'))
            ->call('add')->assertHasNoErrors();
        $task = LeadDashboardTask::sole();
        $this->assertSame($this->sara->id, $task->assigned_user_id);
        Volt::test('lead-portal.tasks', ['slug' => $this->slug()])->call('toggle', $task->id);
        $this->assertSame($this->sara->id, $task->fresh()->completed_by_user_id);
    }

    public function test_a_task_given_to_someone_else_tells_them_and_others_cannot_tick_it(): void
    {
        $lead = $this->lead('Shared', $this->sara);
        $this->as($this->head);
        Volt::test('lead-portal.tasks', ['slug' => $this->slug()])
            ->set('newTask.title', 'Visit the site')->set('newTask.type', 'meeting')->set('newTask.due_at', now()->addDay()->format('Y-m-d\TH:i'))
            ->set('newTask.assigned_user_id', (string) $this->omar->id)
            ->call('add')->assertHasNoErrors();
        $task = LeadDashboardTask::sole();
        $this->assertSame($this->omar->id, $task->assigned_user_id);
        $this->assertSame('Task for you: Visit the site', $this->omar->notifications()->sole()->data['title']);

        // Another sales manager's own tasks are hidden from Sara
        $this->as($this->sara);
        $this->get(route('lead-portal.tasks', [$this->slug(), 'who' => 'all']))->assertOk();
        $unrelated = LeadDashboardTask::create(['lead_dashboard_id' => $this->dashboard->id, 'title' => 'Omar private', 'assigned_user_id' => $this->omar->id, 'due_at' => now()]);
        try {
            Volt::test('lead-portal.tasks', ['slug' => $this->slug()])->call('toggle', $unrelated->id);
            $this->fail('Expected not found');
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
        }
        $this->assertNull($unrelated->fresh()->completed_at);
    }

    public function test_tasks_page_groups_overdue_today_and_upcoming(): void
    {
        $this->as($this->owner);
        foreach ([['Overdue one', now()->subDays(2)], ['Today one', now()->setTime(17, 0)], ['Later one', now()->addDays(3)]] as [$title, $due]) {
            LeadDashboardTask::create(['lead_dashboard_id' => $this->dashboard->id, 'title' => $title, 'assigned_user_id' => $this->owner->id, 'due_at' => $due]);
        }

        Volt::test('lead-portal.tasks', ['slug' => $this->slug()])
            ->assertSee('Overdue one')->assertSee('Today one')->assertSee('Later one')
            ->set('when', 'overdue')->assertSee('Overdue one')->assertDontSee('Today one')
            ->set('when', 'today')->assertSee('Today one')->assertDontSee('Later one')
            ->set('when', 'upcoming')->assertSee('Later one')->assertDontSee('Overdue one')
            ->set('newTask.title', 'Team to-do')->set('newTask.due_at', now()->addDay()->format('Y-m-d\TH:i'))->set('newTask.assigned_user_id', (string) $this->qualifier->id)
            ->call('add')->assertHasNoErrors();
        $this->assertSame($this->qualifier->id, LeadDashboardTask::where('title', 'Team to-do')->sole()->assigned_user_id);
    }
}
