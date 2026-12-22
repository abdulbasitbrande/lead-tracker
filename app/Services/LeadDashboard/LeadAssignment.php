<?php

namespace App\Services\LeadDashboard;

use App\Models\LeadDashboardLead;
use App\Models\LeadDashboardUser;
use App\Notifications\LeadDashboard\TeamAlert;

/**
 * Gives a lead to a team member (or nobody). Logged in the lead's history, the previous owner's open tasks on it
 * move along, and the new owner is told: in the dashboard (bell + pop-up), and by email when a mailer is configured.
 */
class LeadAssignment
{
    public static function assign(LeadDashboardLead $lead, ?LeadDashboardUser $owner): void
    {
        if ((int) $lead->owner_id === (int) $owner?->id) {
            return;
        }
        abort_if($owner && (int) $owner->lead_dashboard_id !== (int) $lead->lead_dashboard_id, 404);

        $previous = $lead->owner_id;
        LeadHistory::update($lead, ['owner_id' => $owner?->id]);

        // The previous owner's open tasks on this lead go with it
        if ($previous && $owner) {
            $lead->tasks()->whereNull('completed_at')->where('assigned_user_id', $previous)->update(['assigned_user_id' => $owner->id]);
        }

        $actor = auth('lead_dashboard')->user();
        if ($owner && (int) $owner->id !== (int) $actor?->id) {
            TeamAlert::send($owner, 'Lead assigned to you: ' . $lead->displayName(),
                collect([$actor ? 'By ' . $actor->name : null, $lead->phone, $lead->service_interest])->filter()->implode(' · '),
                route('lead-portal.leads.index', [$lead->dashboard->slug, 'lead' => $lead->id]));
        }
    }
}
