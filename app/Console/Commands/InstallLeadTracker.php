<?php

namespace App\Console\Commands;

use App\Models\Organization;
use App\Models\User;
use App\Services\LeadDashboard\LeadDashboardAccess;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

/**
 * First-time setup after "php artisan migrate": creates the organization (the agency) and its first admin, who then
 * signs in at /lead-dashboards/login and adds everyone else on the Users page. Safe to run again to add another
 * admin; it never changes an existing account.
 */
class InstallLeadTracker extends Command
{
    protected $signature = 'lead-tracker:install
        {--organization= : The agency\'s name}
        {--name= : The first admin\'s name}
        {--email= : The first admin\'s email address (their sign-in)}
        {--password= : Their password (asked for when left out; at least 8 characters)}';

    protected $description = 'Create the organization and the first Lead Tracker admin';

    public function handle(): int
    {
        if (! Schema::hasTable('users') || ! Schema::hasTable('lead_dashboards') || ! Schema::hasTable('roles')) {
            $this->error('The database tables are missing. Run "php artisan migrate" first.');

            return self::FAILURE;
        }

        $organization = Organization::query()->orderBy('id')->first();
        if (! $organization) {
            $orgName = trim((string) ($this->option('organization') ?: $this->ask('Agency / organization name', config('branding.agency'))));
            if ($orgName === '') {
                $this->error('An organization name is needed.');

                return self::FAILURE;
            }
            $organization = Organization::create(['name' => $orgName, 'slug' => Str::slug($orgName) ?: 'organization']);
            $this->info('Organization created: ' . $organization->name);
        } else {
            $this->line('Organization: ' . $organization->name);
        }

        $data = [
            'name' => trim((string) ($this->option('name') ?: $this->ask('Admin name'))),
            'email' => Str::lower(trim((string) ($this->option('email') ?: $this->ask('Admin email')))),
            'password' => (string) ($this->option('password') ?: $this->secret('Admin password (at least 8 characters)')),
        ];

        $validator = Validator::make($data, [
            'name' => ['required', 'string', 'max:190'],
            'email' => ['required', 'email', 'max:190', 'unique:users,email'],
            'password' => ['required', 'string', Password::min(8), 'max:190'],
        ]);
        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $message) {
                $this->error($message);
            }

            return self::FAILURE;
        }

        $user = new User();
        $user->forceFill([
            'org_id' => $organization->id,
            'name' => $data['name'],
            'email' => $data['email'],
            'password' => $data['password'],
            'email_verified_at' => now(),
        ])->save();
        $user->assignRole(LeadDashboardAccess::ROLE);

        $this->info('Admin created: ' . $user->email);
        $this->line('Sign in at ' . route('lead-dashboards.login'));

        return self::SUCCESS;
    }
}
