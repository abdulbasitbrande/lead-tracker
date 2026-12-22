<?php

namespace App\Console\Commands;

use App\Models\LeadDashboardUser;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

/**
 * Brings the CRM's Lead Dashboards data into a new, empty Lead Tracker (docs/EXTRACTION.md, "Moving the CRM's leads
 * over"): the organization, the people who ran the lead dashboards with their roles, every client dashboard with its
 * logins, leads, history, tasks, members and team activity, the clients' alerts and the team's sign-in log.
 *
 * Reads the CRM's database through its own connection (config database.connections.crm, .env CRM_DB_*) and never
 * writes to it. Ids, connection keys, sign-in links and passwords are kept, so landing pages and logins keep working.
 * Everything is copied in one transaction: it all arrives or nothing does. --dry-run only counts.
 */
class ImportFromCrm extends Command
{
    protected $signature = 'lead-tracker:import-crm
        {--database=crm : The database connection that holds the CRM\'s data (config/database.php)}
        {--dry-run : Count what would be copied and change nothing}';

    protected $description = 'Copy the Lead Dashboards data from the CRM\'s database into this empty Lead Tracker';

    /** Roles that mean something here (App\Services\LeadDashboard\LeadDashboardAccess, User::SUPER_ADMIN_ROLES) */
    private const LEAD_ROLES = ['Admin', 'Head of Client Service', 'Lead Dashboard Manager', 'Lead Dashboard Member'];

    /** Copied whole, in this order (each only points at tables before it) */
    private const LEAD_TABLES = ['lead_dashboards', 'lead_dashboard_users', 'lead_dashboard_leads', 'lead_dashboard_activities',
        'lead_dashboard_tasks', 'lead_dashboard_members', 'lead_dashboard_audits'];

    private Connection $crm;

    private Connection $here;

    private bool $dryRun = false;

    /** @var array<string, int> rows per table, for the summary */
    private array $copied = [];

    public function handle(): int
    {
        $this->dryRun = (bool) $this->option('dry-run');
        $name = (string) $this->option('database');
        $this->here = DB::connection();

        if (! array_key_exists($name, config('database.connections')) || $name === $this->here->getName()) {
            $this->error("\"$name\" is not a second database connection. Set CRM_DB_DATABASE (and host, user, password) in .env; see docs/EXTRACTION.md.");

            return self::FAILURE;
        }
        try {
            $this->crm = DB::connection($name);
            $this->crm->getPdo();
        } catch (\Throwable $e) {
            $this->error('Could not connect to the CRM\'s database: ' . $e->getMessage());

            return self::FAILURE;
        }

        $crmSchema = Schema::connection($name);
        foreach (['organizations', 'users', 'roles', 'model_has_roles', ...self::LEAD_TABLES] as $table) {
            if (! $crmSchema->hasTable($table)) {
                $this->error("The CRM's database has no \"$table\" table. Run the CRM's migrations first, so its lead tables are at their latest version.");

                return self::FAILURE;
            }
        }
        foreach (['organizations', 'users', 'roles', 'user_login_logs', ...self::LEAD_TABLES] as $table) {
            if (! Schema::hasTable($table)) {
                $this->error('Lead Tracker\'s own tables are missing. Run "php artisan migrate" first.');

                return self::FAILURE;
            }
        }
        // Ids are kept, so this only goes into an empty Lead Tracker: run it before lead-tracker:install
        foreach (['organizations', 'users', 'lead_dashboards'] as $table) {
            if (! $this->dryRun && $this->here->table($table)->exists()) {
                $this->error("Lead Tracker already has data (table \"$table\"). The import keeps the CRM's ids, so it needs an empty database: run it straight after \"php artisan migrate\", before lead-tracker:install.");

                return self::FAILURE;
            }
        }

        $userIds = $this->userIds();
        $fallbackOrg = $this->crm->table('organizations')->min('id');
        $orgIds = collect($this->crm->table('lead_dashboards')->distinct()->pluck('org_id'))
            ->merge($this->crm->table('users')->whereIn('id', $userIds)->distinct()->pluck('org_id'))
            ->map(fn ($id) => $id ?? $fallbackOrg)->filter()->unique()->values()->all();

        // The name clients saw on their sign-in page was the CRM's title; here it is the organization's brand name
        $titles = $crmSchema->hasColumn('organizations', 'crm_title') ? $this->crm->table('organizations')->whereIn('id', $orgIds)->pluck('crm_title', 'id') : collect();

        $work = function () use ($userIds, $orgIds, $fallbackOrg, $crmSchema, $titles) {
            $this->copy('organizations', fn (Builder $q) => $q->whereIn('id', $orgIds), function (array $row) use ($titles) {
                $row['slug'] = filled($row['slug'] ?? null) ? $row['slug'] : (Str::slug((string) $row['name']) ?: 'organization') . '-' . $row['id'];
                $row['brand_name'] = filled($titles[$row['id']] ?? null) ? $titles[$row['id']] : ($row['brand_name'] ?? null);

                return $row;
            });
            // In the CRM someone without an organization belonged to the first one
            $this->copy('users', fn (Builder $q) => $q->whereIn('id', $userIds), fn (array $row) => [...$row, 'org_id' => $row['org_id'] ?? $fallbackOrg]);
            $this->copyRoles($userIds);

            foreach (self::LEAD_TABLES as $table) {
                $this->copy($table);
            }
            // The clients' alerts (their bells). The CRM kept deleted ones; those stay behind.
            if ($crmSchema->hasTable('notifications')) {
                $this->copy('notifications', fn (Builder $q) => $q->where('notifiable_type', LeadDashboardUser::class)
                    ->when($crmSchema->hasColumn('notifications', 'deleted_at'), fn ($q) => $q->whereNull('deleted_at')));
            }
            // The team's own sign-ins. The CRM kept clients' sign-ins in the same table under their own ids, which
            // can equal a team member's, so a row is theirs only when its email is theirs too. It left the
            // organization empty; here each row gets the person's.
            if ($crmSchema->hasTable('user_login_logs')) {
                $people = $this->crm->table('users')->whereIn('id', $userIds)->get(['id', 'email', 'org_id'])->keyBy('id');
                $this->copy('user_login_logs', fn (Builder $q) => $q->whereIn('user_id', $userIds), function (array $row) use ($people, $fallbackOrg) {
                    $person = $people[$row['user_id']] ?? null;
                    if (! $person || Str::lower((string) $row['email']) !== Str::lower((string) $person->email)) {
                        return null;
                    }

                    return [...$row, 'organization_id' => $person->org_id ?? $fallbackOrg];
                });
            }

            $this->alignValues();
        };

        $this->dryRun ? $work() : $this->here->transaction($work);
        if (! $this->dryRun) {
            app()[PermissionRegistrar::class]->forgetCachedPermissions();
        }

        $this->table(['Table', $this->dryRun ? 'Rows to copy' : 'Rows copied'], collect($this->copied)->map(fn ($n, $t) => [$t, number_format($n)])->values()->all());
        if ($this->dryRun) {
            $this->info('Dry run: nothing was changed.');

            return self::SUCCESS;
        }

        $this->info('Done. Everyone signs in with the email or username and password they had in the CRM.');
        $this->line('Next: change the script line (or form address) on each landing page to this address; the connection keys are the same.');
        $this->line('Then send a test lead to each dashboard and open it. Until a page is changed it keeps sending leads to the CRM.');
        $this->line('Photos and the logo are files: copy the CRM\'s storage/app/public/avatars and storage/app/public/branding folders into this app\'s storage/app/public.');

        return self::SUCCESS;
    }

    /**
     * The people to bring: everyone with a role that means something here, and anyone the lead tables name
     * (who created a dashboard, its members, the team's activity), so no row is left pointing at nobody.
     *
     * @return list<int>
     */
    private function userIds(): array
    {
        $withRole = $this->crm->table('model_has_roles')
            ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
            ->where('model_has_roles.model_type', User::class)
            ->whereIn('roles.name', self::LEAD_ROLES)
            ->pluck('model_has_roles.model_id');

        $named = collect()
            ->merge($this->crm->table('lead_dashboards')->whereNotNull('created_by')->distinct()->pluck('created_by'))
            ->merge($this->crm->table('lead_dashboard_members')->distinct()->pluck('user_id'))
            ->merge($this->crm->table('lead_dashboard_audits')->whereNotNull('user_id')->distinct()->pluck('user_id'))
            ->merge($this->crm->table('lead_dashboard_activities')->where('actor_type', User::class)->whereNotNull('actor_id')->distinct()->pluck('actor_id'));

        $ids = $withRole->merge($named)->map(fn ($id) => (int) $id)->unique()->values();

        // Only people the CRM still has
        return $this->crm->table('users')->whereIn('id', $ids)->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * Copies a table's rows, keeping ids. Only the columns both databases have are copied, so the CRM's extra
     * columns (Slack ids, personal mail settings, ...) are left behind. $change may alter a row, or return null to
     * leave it behind.
     */
    private function copy(string $table, ?\Closure $filter = null, ?\Closure $change = null): void
    {
        $columns = array_values(array_intersect(Schema::getColumnListing($table), Schema::connection($this->crm->getName())->getColumnListing($table)));
        $query = $this->crm->table($table)->select($columns)->orderBy('id');
        if ($filter) {
            $filter($query);
        }

        $count = 0;
        $batch = [];
        $flush = function () use (&$batch, $table) {
            if ($batch !== [] && ! $this->dryRun) {
                $this->here->table($table)->insert($batch);
            }
            $batch = [];
        };
        foreach ($query->lazy(500) as $row) {
            $row = $change ? $change((array) $row) : (array) $row;
            if ($row === null) {
                continue;
            }
            $batch[] = $row;
            $count++;
            if (count($batch) === 100) {
                $flush();
            }
        }
        $flush();

        $this->copied[$table] = $count;
    }

    /** Role ids differ between the two databases, so each person gets their roles again by name */
    private function copyRoles(array $userIds): void
    {
        $roleIds = $this->here->table('roles')->where('guard_name', 'web')->whereIn('name', self::LEAD_ROLES)->pluck('id', 'name');
        $rows = $this->crm->table('model_has_roles')
            ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
            ->where('model_has_roles.model_type', User::class)
            ->whereIn('model_has_roles.model_id', $userIds)
            ->whereIn('roles.name', self::LEAD_ROLES)
            ->orderBy('model_has_roles.model_id')
            ->get(['model_has_roles.model_id', 'roles.name'])
            ->filter(fn ($r) => isset($roleIds[$r->name]))
            ->map(fn ($r) => ['role_id' => $roleIds[$r->name], 'model_type' => User::class, 'model_id' => (int) $r->model_id])
            ->unique(fn ($r) => $r['role_id'] . '-' . $r['model_id'])->values()->all();

        if (! $this->dryRun && $rows !== []) {
            $this->here->table('model_has_roles')->insert($rows);
        }
        $this->copied['model_has_roles (roles, by name)'] = count($rows);
    }

    /**
     * The CRM's one-off change of November 2026, for a CRM that never ran it: the sheet's own dropdowns.
     * A "Sales Qualified" lead is Qualified with SQL = Qualified; SQL Yes / No is Qualified / Non Qualified.
     */
    private function alignValues(): void
    {
        if ($this->dryRun) {
            $this->copied['old values to align'] = $this->crm->table('lead_dashboard_leads')
                ->where(fn ($q) => $q->where('quality', 'sales_qualified')->orWhereIn('sql_status', ['yes', 'no']))->count();

            return;
        }
        $leads = fn () => $this->here->table('lead_dashboard_leads');
        $changed = $leads()->where('quality', 'sales_qualified')->update(['quality' => 'qualified', 'sql_status' => 'qualified'])
            + $leads()->where('sql_status', 'yes')->update(['sql_status' => 'qualified'])
            + $leads()->where('sql_status', 'no')->update(['sql_status' => 'non_qualified']);
        $this->copied['old values aligned'] = $changed;
    }
}
