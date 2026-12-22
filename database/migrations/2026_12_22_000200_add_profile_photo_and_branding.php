<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the CRM kept on its profile and branding screens, for the team's Account page and Lead Dashboards → Branding:
 * a team member's photo, and the agency's name, logo, icon and privacy policy link as its clients see them.
 * Files are on the public disk (storage/app/public), served by the "media" route. "avatar" and "logo_path" are the
 * CRM's column names, so their values come over with lead-tracker:import-crm.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('avatar')->nullable()->after('password');
        });
        Schema::table('organizations', function (Blueprint $table) {
            $table->string('brand_name')->nullable()->after('slug');
            $table->string('logo_path')->nullable()->after('brand_name');
            $table->string('favicon_path')->nullable()->after('logo_path');
            $table->string('privacy_url', 500)->nullable()->after('favicon_path');
        });
    }

    public function down(): void
    {
        Schema::table('organizations', fn (Blueprint $table) => $table->dropColumn(['brand_name', 'logo_path', 'favicon_path', 'privacy_url']));
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('avatar'));
    }
};
