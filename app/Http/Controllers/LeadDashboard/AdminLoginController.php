<?php

namespace App\Http\Controllers\LeadDashboard;

use App\Http\Controllers\Controller;
use App\Services\LeadDashboard\LeadAudit;
use App\Services\LeadDashboard\LeadDashboardAccess;
use App\Support\SafeRedirect;
use Illuminate\Auth\Events\Failed;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * The team's sign-in for Lead Tracker (/lead-dashboards/login). Only people who can run the Lead Dashboards pages
 * (Admins and Members, LeadDashboardAccess::canManage) may sign in here, and they always land on those pages.
 * A normal form post, not a Livewire action, because some hosts strip Set-Cookie from Livewire responses.
 */
class AdminLoginController extends Controller
{
    public function store(Request $request)
    {
        $request->validate([
            'email' => ['required', 'string', 'email', 'max:190'],
            'password' => ['required', 'string', 'max:190'],
        ]);

        $fail = fn (string $message) => back()->withInput($request->only('email'))->withErrors(['email' => $message]);

        $key = 'lead-admin-login:' . Str::lower((string) $request->input('email')) . '|' . $request->ip();
        if (RateLimiter::tooManyAttempts($key, 5)) {
            return $fail(trans('auth.throttle', ['seconds' => RateLimiter::availableIn($key), 'minutes' => ceil(RateLimiter::availableIn($key) / 60)]));
        }

        // Check the password without signing in, so someone without Lead Dashboards access is never logged in
        if (! Auth::guard('web')->validate($request->only('email', 'password'))) {
            RateLimiter::hit($key);
            // For the sign-in log (App\Services\SignInLog); validate() itself raises nothing
            event(new Failed('web', Auth::guard('web')->getLastAttempted(), ['email' => (string) $request->input('email')]));

            return $fail(trans('auth.failed'));
        }

        $user = Auth::guard('web')->getLastAttempted();
        if (! LeadDashboardAccess::canManage($user)) {
            RateLimiter::hit($key);
            event(new Failed('web', $user, ['email' => (string) $request->input('email')]));

            return $fail('This account has no access to Lead Tracker. Ask a Lead Tracker admin to add you.');
        }

        RateLimiter::clear($key);
        Auth::guard('web')->login($user);
        $request->session()->regenerate();
        // Back to the Lead Dashboards page they opened (e.g. one client's dashboard); anywhere else goes to the list
        $intended = SafeRedirect::localPath((string) $request->session()->pull('url.intended', ''));
        $home = route('lead-dashboards.index');
        $target = $intended !== null && ($intended === '/lead-dashboards' || str_starts_with($intended, '/lead-dashboards/')) && $intended !== '/lead-dashboards/login'
            ? url($intended)
            : $home;

        LeadAudit::record('signed_in', 'Signed in to Lead Tracker', null, $user);

        return redirect()->to($target);
    }
}
