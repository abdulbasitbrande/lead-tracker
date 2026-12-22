<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One thing someone on the team did on the Lead Dashboards (App\Services\LeadDashboard\LeadAudit) */
class LeadDashboardAudit extends Model
{
    protected $fillable = [
        'org_id', 'user_id', 'user_name', 'user_role', 'lead_dashboard_id', 'dashboard_name',
        'action', 'description', 'in_client_dashboard', 'ip_address',
    ];

    protected function casts(): array
    {
        return ['in_client_dashboard' => 'boolean'];
    }

    public const ACTIONS = [
        'signed_in' => 'Signed in',
        'opened' => 'Opened a client dashboard',
        'created' => 'Created',
        'updated' => 'Changed',
        'deleted' => 'Deleted',
        'imported' => 'Imported',
        'exported' => 'Exported',
        'note' => 'Note',
        'assigned' => 'Assigned',
        'users' => 'Users',
    ];

    public function dashboard(): BelongsTo
    {
        return $this->belongsTo(LeadDashboard::class, 'lead_dashboard_id');
    }

    public function actionLabel(): string
    {
        return self::ACTIONS[$this->action] ?? ucfirst(str_replace('_', ' ', $this->action));
    }
}
