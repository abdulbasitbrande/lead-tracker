<?php

namespace App\Services\LeadDashboard;

use App\Models\LeadDashboard;
use App\Models\LeadDashboardActivity;
use App\Models\LeadDashboardLead;
use App\Models\LeadDashboardUser;
use App\Models\User;

/**
 * Writes the activity history of a lead dashboard: who did what to which lead, and old → new values.
 */
class LeadHistory
{
    /**
     * Who is acting: a CRM staff member (also inside a client dashboard they opened with "Open"), the client (lead
     * dashboard login), or the system
     */
    public static function actor(): array
    {
        // On the client dashboard's pages: the team member who opened it, else the client's login
        if (LeadAudit::onClientPages()) {
            if ($opener = LeadAudit::opener()) {
                return ['actor_type' => 'staff', 'actor_id' => $opener->id, 'actor_name' => $opener->name];
            }
            if ($client = auth('lead_dashboard')->user()) {
                return ['actor_type' => 'client', 'actor_id' => $client->id, 'actor_name' => $client->name];
            }
        }
        // On the CRM pages: the CRM user, even when a client dashboard is open in another tab
        if (($staff = auth('web')->user()) instanceof User) {
            return ['actor_type' => 'staff', 'actor_id' => $staff->id, 'actor_name' => $staff->name];
        }
        if ($client = auth('lead_dashboard')->user()) {
            return ['actor_type' => 'client', 'actor_id' => $client->id, 'actor_name' => $client->name];
        }

        return ['actor_type' => 'system', 'actor_id' => null, 'actor_name' => null];
    }

    public static function record(LeadDashboard|int $dashboard, ?LeadDashboardLead $lead, string $type, ?string $description = null, ?array $changes = null, ?array $actor = null): LeadDashboardActivity
    {
        $by = $actor ?? self::actor();
        $activity = LeadDashboardActivity::create([
            'lead_dashboard_id' => $dashboard instanceof LeadDashboard ? $dashboard->id : $dashboard,
            'lead_id' => $lead?->id,
            'type' => $type,
            'description' => $description,
            'changes' => $changes ?: null,
            ...$by,
        ]);

        // Everything a team member does also goes to the team's activity (Lead Dashboards → Activity)
        if ($actor === null && $by['actor_type'] === 'staff' && ($staff = User::find($by['actor_id']))) {
            $what = $description ?? ucfirst($type);
            if ($lead) {
                $what = ($lead->name ?: 'Lead #' . $lead->id) . ': ' . $what;
            }
            if ($changes) {
                $what .= ' (' . collect($changes)->map(fn ($c) => ($c['label'] ?? '') . ': ' . (filled($c['from'] ?? null) ? $c['from'] : '–') . ' → ' . (filled($c['to'] ?? null) ? $c['to'] : '–'))->implode('; ') . ')';
            }
            LeadAudit::record($type, $what, $dashboard, $staff, LeadAudit::inClientDashboard() !== null);
        }

        return $activity;
    }

    /**
     * Save changes to a lead and log each changed field (including ones the sheet rules changed,
     * e.g. Converted = Yes moving the lead to Won).
     */
    public static function update(LeadDashboardLead $lead, array $values): array
    {
        $before = $lead->only(array_keys(LeadDashboardLead::FIELD_LABELS));
        $lead->fill($values)->save();
        $changes = [];
        foreach (LeadDashboardLead::FIELD_LABELS as $field => $label) {
            $old = self::comparable($field, $before[$field] ?? null);
            $new = self::comparable($field, $lead->{$field});
            if ($old !== $new) {
                $changes[$field] = [
                    'label' => $label,
                    'from' => LeadDashboardLead::label($field, $before[$field] ?? null),
                    'to' => LeadDashboardLead::label($field, $lead->{$field}),
                ];
            }
        }
        if ($changes) {
            $summary = isset($changes['status'])
                ? 'Status changed to ' . $changes['status']['to']
                : 'Updated ' . implode(', ', array_map(fn ($c) => mb_strtolower($c['label']), array_slice($changes, 0, 3))) . (count($changes) > 3 ? ' and more' : '');
            self::record($lead->lead_dashboard_id, $lead, 'updated', $summary, $changes);
        }

        return $changes;
    }

    private static function comparable(string $field, $value): ?string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }
        if ($value === null || $value === '') {
            return null;
        }
        if ($field === 'deal_value') {
            return number_format((float) $value, 2, '.', '');
        }

        return (string) $value;
    }
}
