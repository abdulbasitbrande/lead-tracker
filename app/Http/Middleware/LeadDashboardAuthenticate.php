<?php

namespace App\Http\Middleware;

use App\Models\LeadDashboard;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Client lead dashboard pages: signed in with the "lead_dashboard" guard, as a login of the dashboard
 * in the URL, and both the login and the dashboard still active. Anything else goes to that
 * dashboard's sign-in page.
 */
class LeadDashboardAuthenticate
{
    public function handle(Request $request, Closure $next): Response
    {
        // Whatever happens in here is "in the client dashboard" (LeadHistory / LeadAudit)
        \App\Services\LeadDashboard\LeadAudit::markClientPages();
        $slug = (string) $request->route('slug');
        $dashboard = LeadDashboard::where('slug', $slug)->first();
        abort_unless($dashboard, 404);

        // Plain response objects: Livewire swaps the redirect() helper during component requests
        $login = new RedirectResponse(route('lead-portal.login', $slug));

        $user = auth('lead_dashboard')->user();
        if (! $user || (int) $user->lead_dashboard_id !== (int) $dashboard->id) {
            if ($request->isMethod('GET') && ! $request->hasHeader('X-Livewire') && $request->hasSession()) {
                $request->session()->put('url.intended', $request->fullUrl());
            }

            return $login;
        }

        if (! $user->is_active || ! $dashboard->is_active) {
            auth('lead_dashboard')->logout();
            if ($request->hasSession()) {
                $request->session()->flash('error', 'This lead dashboard is not available. Please contact your account manager.');
            }

            return $login;
        }

        return $next($request);
    }
}
