<?php

namespace App\Services\LeadDashboard;

use App\Models\LeadDashboard;
use App\Models\LeadDashboardAudit;
use App\Models\User;

/**
 * The team's activity on the Lead Dashboards (Lead Dashboards → Activity): what each CRM admin, Lead Dashboard Admin
 * and Member did, on the CRM pages and inside a client dashboard they opened with "Open". Written by LeadHistory for
 * every change a team member makes to a dashboard, and here for the rest (signing in, opening, exports, users).
 */
class LeadAudit
{
    /** Session key: the team member who opened the client dashboard in this browser (OpenClientDashboardController) */
    public const OPENER = 'lead_portal_staff';

    public static function record(string $action, ?string $description = null, LeadDashboard|int|null $dashboard = null, ?User $user = null, bool $inClientDashboard = false): ?LeadDashboardAudit
    {
        $user ??= auth('web')->user();
        if (! $user instanceof User) {
            return null;
        }
        if (is_int($dashboard)) {
            $dashboard = LeadDashboard::find($dashboard);
        }

        return LeadDashboardAudit::create([
            'org_id' => $user->org_id,
            'user_id' => $user->id,
            'user_name' => $user->name,
            'user_role' => LeadDashboardAccess::seesAll($user) ? 'admin' : 'member',
            'lead_dashboard_id' => $dashboard?->id,
            'dashboard_name' => $dashboard?->name,
            'action' => mb_substr($action, 0, 40),
            'description' => $description !== null ? mb_substr($description, 0, 2000) : null,
            'in_client_dashboard' => $inClientDashboard,
            'ip_address' => request()?->ip(),
        ]);
    }

    /**
     * The team member working inside this client dashboard after "Open", when they are still signed in to the CRM;
     * null for the client's own people
     */
    public static function opener(?int $dashboardId = null): ?User
    {
        $opened = session(self::OPENER);
        $staff = auth('web')->user();
        if (! is_array($opened) || ! $staff instanceof User || (int) ($opened['user_id'] ?? 0) !== (int) $staff->id) {
            return null;
        }
        $client = auth('lead_dashboard')->user();
        $id = $dashboardId ?? $client?->lead_dashboard_id;
        if (! $client || (int) ($opened['dashboard_id'] ?? 0) !== (int) $client->lead_dashboard_id || (int) $id !== (int) $opened['dashboard_id']) {
            return null;
        }

        return $staff;
    }

    /** Request attribute set by the client dashboard's pages and components (markClientPages) */
    private const CLIENT_PAGES = 'lead_dashboard.client_pages';

    /** This request comes from the client dashboard's own pages (not the CRM's Lead Dashboards pages) */
    public static function markClientPages(): void
    {
        request()->attributes->set(self::CLIENT_PAGES, true);
    }

    public static function onClientPages(): bool
    {
        return (bool) request()->attributes->get(self::CLIENT_PAGES, false);
    }

    /** A team member working inside a client dashboard right now (opened with "Open"); null on the CRM pages */
    public static function inClientDashboard(): ?User
    {
        return self::onClientPages() ? self::opener() : null;
    }

    /** A Member (RM) working inside a client dashboard: they may not delete or disable anything there */
    public static function memberInClientDashboard(): bool
    {
        $opener = self::inClientDashboard();

        return $opener !== null && ! LeadDashboardAccess::seesAll($opener);
    }
}
