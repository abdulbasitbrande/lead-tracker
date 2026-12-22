<?php

namespace App\Livewire\LeadPortal;

use App\Models\LeadDashboard;
use App\Models\LeadDashboardLead;
use App\Models\LeadDashboardUser;
use Livewire\Attributes\Locked;

/**
 * For the client lead dashboard's Livewire pages. Every request (page load and each Livewire action)
 * works out the dashboard from the signed-in login, never from anything the browser sends, so a
 * client can only ever see and change their own dashboard's leads.
 */
trait ResolvesLeadDashboard
{
    #[Locked]
    public string $slug = '';

    private ?LeadDashboard $resolvedDashboard = null;

    protected function leadUser(): LeadDashboardUser
    {
        \App\Services\LeadDashboard\LeadAudit::markClientPages();
        $user = auth('lead_dashboard')->user();
        abort_unless($user && $user->is_active, 403);

        return $user;
    }

    protected function dashboard(): LeadDashboard
    {
        if ($this->resolvedDashboard) {
            return $this->resolvedDashboard;
        }
        $dashboard = $this->leadUser()->dashboard;
        abort_unless($dashboard && $dashboard->is_active && ($this->slug === '' || $dashboard->slug === $this->slug), 403);

        return $this->resolvedDashboard = $dashboard;
    }

    /** The leads this login may see: the whole dashboard, or a sales manager's own */
    protected function visibleLeads(): \Illuminate\Database\Eloquent\Builder
    {
        $this->dashboard();

        return LeadDashboardLead::visibleTo($this->leadUser());
    }

    protected function findLead(int $id): LeadDashboardLead
    {
        return $this->visibleLeads()->findOrFail($id);
    }

    /** Team members leads and tasks can be given to */
    protected function team(): \Illuminate\Support\Collection
    {
        return \App\Models\LeadDashboardUser::where('lead_dashboard_id', $this->dashboard()->id)->where('is_active', true)->orderBy('name')->get();
    }

    /** The sales people leads are assigned to: the active team without the owners (the client's own account) */
    protected function salesTeam(): \Illuminate\Support\Collection
    {
        return $this->team()->where('role', '!=', 'owner')->values();
    }

    /** A team member of this dashboard, or a 404 */
    protected function teamMember(int $id): \App\Models\LeadDashboardUser
    {
        return \App\Models\LeadDashboardUser::where('lead_dashboard_id', $this->dashboard()->id)->where('is_active', true)->findOrFail($id);
    }

    protected function toast(string $title, string $message = '', string $type = 'success'): void
    {
        $this->dispatch('lead-toast', title: $title, message: $message, type: $type);
    }
}
