<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * The agency running Lead Tracker. Team members and client dashboards belong to one organization and never see
 * another's.
 */
class Organization extends Model
{
    /** brand_name, logo_path, favicon_path, privacy_url: Lead Dashboards → Branding (App\Support\Branding) */
    protected $fillable = ['name', 'slug', 'brand_name', 'logo_path', 'favicon_path', 'privacy_url'];

    public function users(): HasMany
    {
        return $this->hasMany(User::class, 'org_id');
    }

    public function leadDashboards(): HasMany
    {
        return $this->hasMany(LeadDashboard::class, 'org_id');
    }
}
