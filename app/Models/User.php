<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Spatie\Permission\Traits\HasRoles;

/**
 * Someone on the agency's team (guard "web"): they sign in at /lead-dashboards/login and run the client lead
 * dashboards. What they may do comes from their role (App\Services\LeadDashboard\LeadDashboardAccess).
 * Clients' own logins are LeadDashboardUser, a separate guard.
 */
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasRoles, Notifiable;

    /** Same rights as a Lead Dashboard Manager; the role CRM admins had, kept so their accounts carry over */
    public const SUPER_ADMIN_ROLE = 'Admin';

    /** In the CRM a "Head of Client Service" had every right an Admin had; here too, for accounts brought over */
    public const SUPER_ADMIN_ROLES = [self::SUPER_ADMIN_ROLE, 'Head of Client Service'];

    protected $fillable = [
        'org_id',
        'name',
        'email',
        'password',
        'avatar',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'org_id');
    }

    /** Client lead dashboards this person looks after as a Lead Dashboard Member (an RM) */
    public function leadDashboards(): BelongsToMany
    {
        return $this->belongsToMany(LeadDashboard::class, 'lead_dashboard_members')->withTimestamps();
    }

    public function isAdmin(): bool
    {
        // The role only: never a name or email, which people can edit on their own account page
        return $this->hasAnyRole(self::SUPER_ADMIN_ROLES);
    }

    /** Their photo (Account page), or null: the initials show instead */
    public function avatarUrl(): ?string
    {
        return \App\Support\Branding::mediaUrl($this->avatar);
    }

    public function initials(): string
    {
        return mb_strtoupper(mb_substr((string) $this->name, 0, 2));
    }
}
