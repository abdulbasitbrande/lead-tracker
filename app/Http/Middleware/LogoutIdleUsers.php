<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Signs a team member out after a period without activity (config auth.idle_timeout, 20 minutes), as the CRM did.
 * Clients' own logins (guard "lead_dashboard") are not affected.
 *
 * Activity is what a person does: opening a page, submitting a form, or the browser's "still here" ping
 * (route session.active) that the idle timer sends while they use the mouse or keyboard. Background traffic
 * does not count: Livewire polls and other component requests, JSON fetches, the page-token refresh. So a tab
 * left open with a polling dashboard still signs out. Checked on the server, whatever the browser does.
 */
class LogoutIdleUsers
{
    public const SESSION_KEY = 'auth_last_active_at';

    public function handle(Request $request, Closure $next): Response
    {
        $limit = (int) config('auth.idle_timeout', 20) * 60;
        if ($limit <= 0 || ! $request->hasSession() || ! Auth::guard('web')->check()) {
            return $next($request);
        }

        $session = $request->session();
        $last = $session->get(self::SESSION_KEY);
        $now = now()->getTimestamp();

        // Signed in again from a "remember me" cookie: the session ended, so they were away
        if (Auth::guard('web')->viaRemember() || ($last !== null && $now - (int) $last >= $limit)) {
            $this->signOut($request);

            // A public page (a sign-in page, a client's dashboard sign-in) carries on, just signed out
            if (! $this->needsSignIn($request)) {
                return $next($request);
            }

            return $this->toSignIn($request);
        }

        if ($last === null || $this->isActivity($request)) {
            $session->put(self::SESSION_KEY, $now);
        }

        return $next($request);
    }

    private function isActivity(Request $request): bool
    {
        if ($request->routeIs('session.active')) {
            return true;
        }
        if ($request->routeIs('session.token') || $request->hasHeader('X-Livewire') || $request->expectsJson() || $request->ajax()) {
            return false;
        }

        return true;   // a page load or a form post
    }

    private function needsSignIn(Request $request): bool
    {
        if ($request->hasHeader('X-Livewire')) {
            return true;   // a component on a signed-in page
        }

        // The team's pages ("auth") and a client dashboard they had opened with "Open" ("lead.auth"): its session ended too
        return collect($request->route()?->gatherMiddleware() ?? [])->contains(fn ($m) => is_string($m)
            && ($m === 'auth' || $m === 'lead.auth' || str_starts_with($m, 'auth:') || str_starts_with($m, \Illuminate\Auth\Middleware\Authenticate::class)));
    }

    private function signOut(Request $request): void
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        $request->session()->flash('idle_logout', true);
    }

    private function toSignIn(Request $request): Response
    {
        if ($request->hasHeader('X-Livewire') || $request->expectsJson() || $request->ajax()) {
            return response()->json(['message' => 'Signed out after inactivity.', 'redirect' => route('lead-dashboards.login')], 401);
        }

        return redirect()->guest(route('lead-dashboards.login'));
    }
}
