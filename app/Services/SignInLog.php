<?php

namespace App\Services;

use App\Models\Organization;
use App\Models\User;
use App\Models\UserLoginLog;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Support\Facades\Log;

/**
 * Keeps the team's sign-ins (user_login_logs), as the CRM did: every successful sign-in and every failed attempt,
 * with the IP address and browser. Listens to the framework's own sign-in events for the team's guard ("web");
 * LeadDashboard\AdminLoginController raises the failed one. A failure to write never stops a sign-in.
 */
class SignInLog
{
    public static function signedIn(Login $event): void
    {
        if ($event->guard === 'web' && $event->user instanceof User) {
            self::write($event->user, (string) $event->user->email, UserLoginLog::SUCCESS);
        }
    }

    public static function failed(Failed $event): void
    {
        if ($event->guard !== 'web') {
            return;
        }
        $email = (string) ($event->credentials['email'] ?? ($event->user instanceof User ? $event->user->email : 'unknown'));
        // A wrong password for someone's email names that person; an email nobody has names nobody
        $user = $event->user instanceof User ? $event->user : User::where('email', $email)->first();

        self::write($user, $email, UserLoginLog::FAILED);
    }

    private static function write(?User $user, string $email, string $status): void
    {
        try {
            UserLoginLog::create([
                'user_id' => $user?->id,
                // An email nobody has: with one organization installed (the usual case) its admins still see the attempt
                'organization_id' => $user?->org_id ?? (Organization::count() === 1 ? Organization::value('id') : null),
                'email' => mb_substr($email, 0, 255),
                'ip_address' => request()?->ip(),
                'user_agent' => request()?->userAgent(),
                'status' => $status,
                'login_at' => now(),
            ]);
        } catch (\Throwable $e) {
            Log::error('Could not write the sign-in log: ' . $e->getMessage());
        }
    }
}
