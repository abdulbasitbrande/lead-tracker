<?php

namespace App\Http\Controllers\LeadDashboard;

use App\Http\Controllers\Controller;
use App\Models\LeadDashboard;
use App\Models\LeadDashboardUser;
use App\Services\LeadDashboard\LeadDashboardAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * "Open" on the CRM's Lead Dashboards pages: someone who runs Lead Dashboards (admin or Lead Dashboard Manager)
 * goes straight into a client's dashboard without its password. They are signed in to the "lead_dashboard" guard
 * as that dashboard's most senior active login (Owner, then Head of Sales, then Qualifier), so they see every lead.
 * What they change there is recorded under that login. The client's own "last signed in" time is not touched.
 */
class OpenClientDashboardController extends Controller
{
    /** Logins that see the whole dashboard, most senior first (sales managers only see their own leads) */
    private const ROLES = ['owner', 'head_of_sales', 'qualifier'];

    public function __invoke(Request $request, int $leadDashboard)
    {
        abort_unless(LeadDashboardAccess::canManage($request->user()), 403);
        // Only the dashboards this person may open (their organization's; a member's own), like the other pages
        $leadDashboard = LeadDashboard::visibleTo($request->user())->findOrFail($leadDashboard);

        // Plain response objects: Livewire swaps the redirect() helper during component requests
        $back = function (string $message) {
            session()->flash('error', $message);

            return new RedirectResponse(route('lead-dashboards.index'));
        };

        if (! $leadDashboard->is_active) {
            return $back($leadDashboard->name . ' is disabled. Enable it to open the client dashboard.');
        }

        $login = $leadDashboard->users()
            ->where('is_active', true)
            ->whereIn('role', self::ROLES)
            ->get()
            ->sortBy(fn (LeadDashboardUser $user) => array_search($user->role, self::ROLES, true))
            ->first();

        if (! $login) {
            return $back($leadDashboard->name . ' has no active Owner, Head of Sales or Qualifier login. Add one under Manage → Client logins.');
        }

        // Signing in gives the session a new id and, in Laravel, a new page token. The admin's CRM tabs still hold
        // the old token: keep it, or their next action answers "419 Page expired"
        $token = $request->session()->token();
        Auth::guard('lead_dashboard')->login($login);
        $request->session()->put('_token', $token);
        // Who is really working in there: their actions are logged under their name, and a member's are limited
        $request->session()->put(\App\Services\LeadDashboard\LeadAudit::OPENER, ['user_id' => $request->user()->id, 'dashboard_id' => $leadDashboard->id]);
        \App\Services\LeadDashboard\LeadAudit::record('opened', 'Opened the client dashboard (as ' . $login->name . ')', $leadDashboard);

        return new RedirectResponse(route('lead-portal.home', $leadDashboard->slug));
    }
}
