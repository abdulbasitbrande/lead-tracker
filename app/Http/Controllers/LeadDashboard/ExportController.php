<?php

namespace App\Http\Controllers\LeadDashboard;

use App\Http\Controllers\Controller;
use App\Models\LeadDashboard;
use App\Services\LeadDashboard\LeadExporter;
use App\Services\LeadDashboard\LeadFilters;
use Illuminate\Http\Request;

/**
 * CSV / Excel / Word download of a lead dashboard's leads, with the list's current filters. The client
 * downloads their own dashboard's; a CRM admin can download any dashboard of their organisation.
 */
class ExportController extends Controller
{
    /** Client side (route middleware lead.auth has checked the login belongs to this dashboard) */
    public function client(Request $request, string $slug, string $format)
    {
        $dashboard = auth('lead_dashboard')->user()->dashboard;
        abort_unless($dashboard && $dashboard->slug === $slug, 404);

        return $this->download($request, $dashboard, $format, auth('lead_dashboard')->user());
    }

    /** CRM admin side */
    public function admin(Request $request, LeadDashboard $leadDashboard, string $format)
    {
        abort_unless(\App\Services\LeadDashboard\LeadDashboardAccess::canAccess($request->user(), $leadDashboard), 403);

        return $this->download($request, $leadDashboard, $format);
    }

    /** $viewer: the client login (a sales manager exports only their own leads); null for CRM admins */
    private function download(Request $request, LeadDashboard $dashboard, string $format, ?\App\Models\LeadDashboardUser $viewer = null)
    {
        $filters = array_map(fn ($v) => is_string($v) ? $v : '', $request->only(LeadFilters::KEYS));
        $query = LeadFilters::query($dashboard->id, $filters, (string) $request->query('sort', 'newest'), $viewer);

        return LeadExporter::download($dashboard, $query, $format, $filters);
    }
}
