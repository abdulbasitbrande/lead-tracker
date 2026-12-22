<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A scheduled task on a client lead dashboard (call back, send an email, meeting…), usually on a lead and given to
 * a team member. Same types and priorities as CRM-H's tasks.
 */
class LeadDashboardTask extends Model
{
    public const TYPES = ['call' => 'Call', 'whatsapp' => 'WhatsApp', 'email' => 'Email', 'meeting' => 'Meeting', 'todo' => 'To-do'];

    public const PRIORITIES = ['low' => 'Low', 'medium' => 'Medium', 'high' => 'High'];

    protected $fillable = [
        'lead_dashboard_id', 'lead_id', 'title', 'type', 'priority', 'notes', 'due_at',
        'assigned_user_id', 'created_by_user_id', 'completed_at', 'completed_by_user_id',
    ];

    protected $attributes = ['type' => 'call', 'priority' => 'medium'];

    protected function casts(): array
    {
        return ['due_at' => 'datetime', 'completed_at' => 'datetime'];
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(LeadDashboardLead::class, 'lead_id');
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(LeadDashboardUser::class, 'assigned_user_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(LeadDashboardUser::class, 'created_by_user_id');
    }

    public function isOverdue(): bool
    {
        return ! $this->completed_at && $this->due_at && $this->due_at->isPast() && ! $this->due_at->isToday();
    }

    public function isDueToday(): bool
    {
        return ! $this->completed_at && $this->due_at && $this->due_at->isToday();
    }

    /** Tasks this login may see: everyone's for managers and qualifiers, a sales manager's own (or on their leads) */
    public function scopeVisibleTo($query, LeadDashboardUser $user)
    {
        $query->where('lead_dashboard_id', $user->lead_dashboard_id);
        if ($user->seesAllLeads()) {
            return $query;
        }

        return $query->where(fn ($q) => $q->where('assigned_user_id', $user->id)
            ->orWhereHas('lead', fn ($l) => $l->where('owner_id', $user->id)));
    }

    public function scopeOpen($query)
    {
        return $query->whereNull('completed_at');
    }

    /** Open, due today or earlier */
    public function scopeDue($query)
    {
        return $query->whereNull('completed_at')->whereNotNull('due_at')->where('due_at', '<', today()->addDay());
    }
}
