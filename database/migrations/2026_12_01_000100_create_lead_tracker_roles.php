<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * The team's roles (App\Services\LeadDashboard\LeadDashboardAccess), same names as in the CRM:
 * - "Lead Dashboard Manager" (shown as Admin): every client dashboard, creates and deletes them, manages the team;
 * - "Lead Dashboard Member" (an RM): only the client dashboards they are given;
 * - "Admin": a super admin, for accounts brought over from the CRM. Same rights as a Lead Dashboard Manager.
 *
 * Names are written out here so this migration never depends on application classes.
 */
return new class extends Migration
{
    private const ROLES = ['Lead Dashboard Manager', 'Lead Dashboard Member', 'Admin'];

    public function up(): void
    {
        app()[PermissionRegistrar::class]->forgetCachedPermissions();
        foreach (self::ROLES as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }
    }

    public function down(): void
    {
        Role::whereIn('name', self::ROLES)->where('guard_name', 'web')->delete();
        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }
};
