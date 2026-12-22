<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * A client's lead-tracking dashboard (docs/lead-dashboards.md). Created by the agency's team; the client signs
 * in at its URL with a username and password. Landing pages post leads to its intake URL.
 * client_id is the CRM client an imported dashboard belonged to; nothing here reads it.
 */
class LeadDashboard extends Model
{
    protected $fillable = [
        'org_id',
        'client_id',
        'name',
        'slug',
        'intake_token',
        'landing_pages',
        'field_map',
        'form_selector',
        'restrict_to_landing_pages',
        'notify_emails',
        'currency',
        'is_active',
        'created_by',
        'last_lead_at',
    ];

    protected $hidden = ['intake_token'];

    protected $attributes = [
        'is_active' => true,
        'restrict_to_landing_pages' => false,
        'currency' => 'AED',
    ];

    /**
     * What a landing page form field can be saved as (the script's field list). "extra" keeps the answer on the
     * lead under the field's own name.
     */
    public const FIELD_TARGETS = [
        'name' => 'Name',
        'first_name' => 'First name',
        'last_name' => 'Last name',
        'phone' => 'Phone',
        'email' => 'Email',
        'service' => 'Interested in (service)',
        'message' => 'Message / comments',
        'lead_source' => 'Lead source',
        'extra' => 'Other answer (kept on the lead)',
    ];

    /** Suggested starting list for a new dashboard */
    public const DEFAULT_FIELD_MAP = [
        ['field' => 'name', 'as' => 'name'],
        ['field' => 'phone', 'as' => 'phone'],
        ['field' => 'email', 'as' => 'email'],
        ['field' => 'message', 'as' => 'message'],
    ];

    protected function casts(): array
    {
        return [
            'landing_pages' => 'array',
            'field_map' => 'array',
            'notify_emails' => 'array',
            'restrict_to_landing_pages' => 'boolean',
            'is_active' => 'boolean',
            'last_lead_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (LeadDashboard $dashboard) {
            $dashboard->slug ??= static::uniqueSlug($dashboard->name);
            $dashboard->intake_token ??= static::newToken();
        });
    }

    /** Readable but unguessable: "al-noor-clinic-k3x9qa" */
    public static function uniqueSlug(string $name): string
    {
        $base = Str::limit(Str::slug($name) ?: 'leads', 40, '');
        do {
            $slug = $base . '-' . Str::lower(Str::random(6));
        } while (static::where('slug', $slug)->exists());

        return $slug;
    }

    public static function newToken(): string
    {
        return Str::random(40);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function users(): HasMany
    {
        return $this->hasMany(LeadDashboardUser::class);
    }

    /** CRM users with the Lead Dashboard Member role who look after this client (LeadDashboardAccess) */
    public function members(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'lead_dashboard_members')->withTimestamps();
    }

    public function leads(): HasMany
    {
        return $this->hasMany(LeadDashboardLead::class);
    }

    public function activities(): HasMany
    {
        return $this->hasMany(LeadDashboardActivity::class);
    }

    public function scopeForOrg($query, $orgId)
    {
        return $query->where('org_id', $orgId);
    }

    /** The dashboards this CRM user may open: all of their organization's, or a member's own (LeadDashboardAccess) */
    public function scopeVisibleTo($query, ?User $user)
    {
        if (! \App\Services\LeadDashboard\LeadDashboardAccess::canManage($user)) {
            return $query->whereRaw('1 = 0');
        }
        $query->where('org_id', $user->org_id);

        return \App\Services\LeadDashboard\LeadDashboardAccess::seesAll($user)
            ? $query
            : $query->whereHas('members', fn ($q) => $q->whereKey($user->id));
    }

    /**
     * Deletes the dashboard for good, with its client logins (and their notifications), leads, history and tasks.
     * Leads, logins, activities and tasks go through the database's cascading foreign keys.
     */
    public function deleteWithEverything(): void
    {
        \Illuminate\Support\Facades\DB::transaction(function () {
            \Illuminate\Support\Facades\DB::table('notifications')
                ->where('notifiable_type', LeadDashboardUser::class)
                ->whereIn('notifiable_id', $this->users()->select('id'))
                ->delete();
            $this->delete();
        });
    }

    public function url(): string
    {
        return route('lead-portal.home', $this->slug);
    }

    public function loginUrl(): string
    {
        return route('lead-portal.login', $this->slug);
    }

    public function intakeUrl(): string
    {
        return route('lead-intake.store', $this->intake_token);
    }

    public function snippetUrl(): string
    {
        return route('lead-intake.snippet', $this->intake_token);
    }

    /** Hostnames of the landing pages, without "www." */
    public function landingHosts(): array
    {
        return collect($this->landing_pages ?? [])
            ->map(fn ($url) => parse_url((string) $url, PHP_URL_HOST))
            ->filter()
            ->map(fn ($host) => preg_replace('/^www\./', '', Str::lower($host)))
            ->unique()
            ->values()
            ->all();
    }

    /** Is this URL on one of the landing page domains (or a subdomain of one)? */
    public function isLandingUrl(?string $url): bool
    {
        $host = $url ? parse_url($url, PHP_URL_HOST) : null;
        if (! $host) {
            return false;
        }
        $host = preg_replace('/^www\./', '', Str::lower($host));
        foreach ($this->landingHosts() as $allowed) {
            if ($host === $allowed || Str::endsWith($host, '.' . $allowed)) {
                return true;
            }
        }

        return false;
    }
}
