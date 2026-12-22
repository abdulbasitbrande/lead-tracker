<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

/**
 * A client's login to one lead dashboard (guard "lead_dashboard"). Not a CRM user and not a client
 * portal user: it can only ever see its own dashboard's leads. Usernames are unique within a dashboard.
 *
 * Each login has a role in the client's sales team (docs/lead-dashboards.md, "Team and roles"). Sales managers
 * only see the leads assigned to them; everyone else sees all of the dashboard's leads.
 */
class LeadDashboardUser extends Authenticatable
{
    use Notifiable;

    protected $fillable = [
        'lead_dashboard_id',
        'name',
        'username',
        'email',
        'role',
        'password',
        'is_active',
        'email_new_leads',
        'last_login_at',
    ];

    protected $hidden = ['password', 'remember_token'];

    /** role => [label, what it can do] */
    public const ROLES = [
        'owner' => ['Owner', 'Everything, including the team and settings.'],
        'head_of_sales' => ['Head of Sales', 'All leads. Assigns leads, manages the team, imports and deletes leads.'],
        'qualifier' => ['Qualifier', 'All leads. Qualifies new leads and assigns them to sales managers.'],
        'sales_manager' => ['Sales Manager', 'Only the leads assigned to them: notes, calls, tasks, status.'],
    ];

    protected $attributes = [
        'role' => 'owner',
        'is_active' => true,
        'email_new_leads' => true,
    ];

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'is_active' => 'boolean',
            'email_new_leads' => 'boolean',
            'last_login_at' => 'datetime',
        ];
    }

    public function dashboard(): BelongsTo
    {
        return $this->belongsTo(LeadDashboard::class, 'lead_dashboard_id');
    }

    /** Usernames are stored lower-case so sign-in is not case sensitive */
    public function setUsernameAttribute($value): void
    {
        $this->attributes['username'] = mb_strtolower(trim((string) $value));
    }

    public function leads(): HasMany
    {
        return $this->hasMany(LeadDashboardLead::class, 'owner_id');
    }

    public function roleLabel(): string
    {
        return self::ROLES[$this->role][0] ?? ucfirst(str_replace('_', ' ', (string) $this->role));
    }

    /** Sales managers see only their own leads; every other role sees the whole dashboard */
    public function seesAllLeads(): bool
    {
        return $this->role !== 'sales_manager';
    }

    public function canAssignLeads(): bool
    {
        return in_array($this->role, ['owner', 'head_of_sales', 'qualifier'], true);
    }

    public function canManageTeam(): bool
    {
        return in_array($this->role, ['owner', 'head_of_sales'], true);
    }

    /** Roles this login may give to others (a Head of Sales cannot make or change owners) */
    public function assignableRoles(): array
    {
        return match ($this->role) {
            'owner' => array_keys(self::ROLES),
            'head_of_sales' => ['head_of_sales', 'qualifier', 'sales_manager'],
            default => [],
        };
    }

    public function canDeleteLeads(): bool
    {
        // A Lead Dashboard Member (RM) working here through "Open" deletes nothing
        return in_array($this->role, ['owner', 'head_of_sales'], true) && ! \App\Services\LeadDashboard\LeadAudit::memberInClientDashboard();
    }

    /** Disable or remove people of the team (not for a Lead Dashboard Member working here through "Open") */
    public function canRemoveTeam(): bool
    {
        return $this->canManageTeam() && ! \App\Services\LeadDashboard\LeadAudit::memberInClientDashboard();
    }

    public function canImport(): bool
    {
        return in_array($this->role, ['owner', 'head_of_sales'], true);
    }

    /** New-lead alerts go to the people who sort incoming leads; sales managers hear about leads assigned to them */
    public function getsNewLeadAlerts(): bool
    {
        return $this->role !== 'sales_manager';
    }

    public function initials(): string
    {
        return mb_strtoupper(mb_substr($this->name ?: $this->username, 0, 2));
    }
}
