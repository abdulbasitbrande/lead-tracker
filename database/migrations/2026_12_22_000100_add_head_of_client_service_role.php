<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * "Head of Client Service": in the CRM this role had every right an Admin had, on the Lead Dashboards pages too.
 * Kept as a second super admin role (App\Models\User::SUPER_ADMIN_ROLES) so those accounts keep their rights when
 * they are brought over. Nothing in the app hands it out.
 */
return new class extends Migration
{
    public function up(): void
    {
        app()[PermissionRegistrar::class]->forgetCachedPermissions();
        Role::firstOrCreate(['name' => 'Head of Client Service', 'guard_name' => 'web']);
    }

    public function down(): void
    {
        Role::where('name', 'Head of Client Service')->where('guard_name', 'web')->delete();
        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }
};
