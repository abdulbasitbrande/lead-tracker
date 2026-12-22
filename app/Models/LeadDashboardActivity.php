<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * History of a lead dashboard: lead received, fields changed (old → new), notes, imports.
 */
class LeadDashboardActivity extends Model
{
    protected $fillable = [
        'lead_dashboard_id',
        'lead_id',
        'actor_type',
        'actor_id',
        'actor_name',
        'type',
        'description',
        'changes',
    ];

    protected function casts(): array
    {
        return ['changes' => 'array'];
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(LeadDashboardLead::class, 'lead_id')->withTrashed();
    }

    public function dashboard(): BelongsTo
    {
        return $this->belongsTo(LeadDashboard::class, 'lead_dashboard_id');
    }
}
