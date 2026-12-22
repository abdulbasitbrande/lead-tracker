<?php

namespace App\Http\Controllers\LeadDashboard;

use App\Http\Controllers\Controller;
use App\Models\LeadDashboard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Sign-in for one client lead dashboard. A normal form post (not a Livewire action), like the CRM's own login:
 * the host strips Set-Cookie from Livewire responses, which would lose the signed-in session.
 */
class LoginController extends Controller
{
    public function store(Request $request, string $slug)
    {
        $dashboard = LeadDashboard::where('slug', $slug)->firstOrFail();
        $request->validate(['username' => 'required|string|max:190', 'password' => 'required|string|max:190']);

        $username = mb_strtolower(trim((string) $request->input('username')));
        $fail = fn (string $message) => back()->withInput($request->only('username', 'remember'))->withErrors(['username' => $message]);

        $key = 'lead-login:' . $slug . '|' . $username . '|' . $request->ip();
        if (RateLimiter::tooManyAttempts($key, 5)) {
            return $fail('Too many attempts. Try again in ' . RateLimiter::availableIn($key) . ' seconds.');
        }

        $guard = Auth::guard('lead_dashboard');
        $token = $request->session()->token();
        $credentials = ['username' => $username, 'password' => (string) $request->input('password'), 'lead_dashboard_id' => $dashboard->id];
        if (! $guard->attempt($credentials, $request->boolean('remember'))) {
            RateLimiter::hit($key, 300);

            return $fail('That username and password do not match this dashboard. Check the link, username and password you were sent.');
        }

        $user = $guard->user();
        if (! $user->is_active || ! $dashboard->is_active) {
            $guard->logout();

            return $fail('This lead dashboard is not available. Please contact your account manager.');
        }

        RateLimiter::clear($key);
        $user->forceFill(['last_login_at' => now()])->saveQuietly();
        // Signing in gave the session a new id and a new page token. With a CRM user signed in in the same browser,
        // their open CRM tabs hold the old token: keep it, or they would answer "419 Page expired"
        if (Auth::guard('web')->check()) {
            $request->session()->put('_token', $token);
        }
        // Signed in with the client's own login: no longer working there through "Open"
        $request->session()->forget(\App\Services\LeadDashboard\LeadAudit::OPENER);

        // Only go back to a page of this dashboard
        $home = route('lead-portal.home', $slug);
        $intended = (string) $request->session()->pull('url.intended', '');

        return redirect()->to(str_starts_with($intended, $home) ? $intended : $home);
    }
}
