<?php

namespace App\Services\LeadDashboard;

use App\Models\LeadDashboardLead;
use App\Models\LeadDashboardUser;
use Illuminate\Database\Eloquent\Builder;

/**
 * The lead list's search, filters and sorting, shared by the list page and the export so an export
 * gives exactly the leads on screen.
 */
class LeadFilters
{
    public const KEYS = ['lead', 'search', 'status', 'quality', 'source', 'urlsource', 'channel', 'converted', 'sql', 'followup', 'assigned', 'campaign', 'landing', 'formname', 'from', 'to', 'origin'];

    public const SORTS = [
        'newest' => ['lead_date', 'desc'],
        'oldest' => ['lead_date', 'asc'],
        'name' => ['name', 'asc'],
        'status' => ['status', 'asc'],
        'value' => ['deal_value', 'desc'],
        'followup' => ['followup1_date', 'asc'],
    ];

    /** $viewer: a client login (sales managers see only their own leads); null for CRM admins (all leads) */
    public static function query(int $dashboardId, array $filters, string $sort = 'newest', ?LeadDashboardUser $viewer = null): Builder
    {
        $f = fn (string $key) => is_string($filters[$key] ?? null) ? trim($filters[$key]) : '';

        $query = LeadDashboardLead::where('lead_dashboard_id', $dashboardId)
            ->when($viewer && ! $viewer->seesAllLeads(), fn ($q) => $q->where('owner_id', $viewer->id))
            // One lead (links from notifications, tasks and the history)
            ->when(ctype_digit($f('lead')), fn ($q) => $q->whereKey((int) $f('lead')))
            ->when($f('search') !== '', function ($q) use ($f) {
                $term = '%' . addcslashes($f('search'), '%_\\') . '%';
                $digits = preg_replace('/\D/', '', $f('search'));
                $q->where(function ($q) use ($term, $digits) {
                    foreach (['name', 'email', 'service_interest', 'comments', 'sales_comments', 'assigned_to', 'utm_campaign', 'url_lead_source'] as $column) {
                        $q->orWhere($column, 'like', $term);
                    }
                    $q->orWhere('phone', 'like', $term);
                    if (strlen($digits) >= 4) {
                        $q->orWhereRaw("REPLACE(REPLACE(REPLACE(phone, ' ', ''), '-', ''), '+', '') like ?", ['%' . $digits . '%']);
                    }
                });
            })
            // "unseen": landing page leads nobody has updated yet (the NEW tag)
            ->when($f('status') === 'unseen', fn ($q) => $q->where('origin', 'form')->whereNull('first_viewed_at'))
            ->when(! in_array($f('status'), ['', 'unseen'], true), fn ($q) => $q->where('status', $f('status')))
            ->when($f('quality') === 'none', fn ($q) => $q->where(fn ($q) => $q->whereNull('quality')->orWhere('quality', '')))
            ->when($f('quality') === 'mql', fn ($q) => $q->whereIn('quality', LeadDashboardLead::MQL_QUALITIES))
            ->when(! in_array($f('quality'), ['', 'none', 'mql'], true), fn ($q) => $q->where('quality', $f('quality')))
            ->when($f('source') !== '', fn ($q) => $q->where('lead_source', $f('source')))
            ->when($f('urlsource') === 'none', fn ($q) => $q->where(fn ($q) => $q->whereNull('url_lead_source')->orWhere('url_lead_source', '')))
            ->when(! in_array($f('urlsource'), ['', 'none'], true), fn ($q) => $q->where('url_lead_source', $f('urlsource')))
            ->when($f('channel') === 'none', fn ($q) => $q->whereNull('channel'))
            ->when(! in_array($f('channel'), ['', 'none'], true), fn ($q) => $q->where('channel', $f('channel')))
            ->when($f('converted') !== '', fn ($q) => $q->where('converted', $f('converted')))
            ->when($f('sql') !== '', fn ($q) => $q->where('sql_status', $f('sql')))
            ->when($f('followup') === 'due', fn ($q) => $q->followupDue())
            ->when($f('followup') === 'required', fn ($q) => $q->where('followup_required', 'yes'))
            ->when(array_key_exists($f('followup'), LeadDashboardLead::ANSWERS), fn ($q) => $q->where('followup_required', $f('followup')))
            // Assigned to: a team member (id), "me", nobody; or a name typed in the sheet
            ->when($f('assigned') === 'none', fn ($q) => $q->whereNull('owner_id')->where(fn ($q) => $q->whereNull('assigned_to')->orWhere('assigned_to', '')))
            ->when($f('assigned') === 'me' && $viewer, fn ($q) => $q->where('owner_id', $viewer->id))
            ->when(ctype_digit($f('assigned')), fn ($q) => $q->where('owner_id', (int) $f('assigned')))
            ->when(! in_array($f('assigned'), ['', 'none', 'me'], true) && ! ctype_digit($f('assigned')), fn ($q) => $q->where('assigned_to', $f('assigned')))
            ->when($f('campaign') === 'none', fn ($q) => $q->where(fn ($q) => $q->whereNull('utm_campaign')->orWhere('utm_campaign', '')))
            ->when(! in_array($f('campaign'), ['', 'none'], true), fn ($q) => $q->where('utm_campaign', $f('campaign')))
            ->when($f('landing') !== '', fn ($q) => $q->where('landing_page_url', 'like', '%' . addcslashes($f('landing'), '%_\\') . '%'))
            // Which form on the landing page sent it ("none": leads without one, e.g. older or added by hand)
            ->when($f('formname') === 'none', fn ($q) => $q->where(fn ($q) => $q->whereNull('form_name')->orWhere('form_name', '')))
            ->when(! in_array($f('formname'), ['', 'none'], true), fn ($q) => $q->where('form_name', $f('formname')))
            ->when(self::date($f('from')), fn ($q, $d) => $q->where('lead_date', '>=', $d))
            // "< next day": SQLite keeps Eloquent's "Y-m-d 00:00:00" in date columns, MySQL only the date
            ->when(self::date($f('to')), fn ($q, $d) => $q->where('lead_date', '<', \Carbon\Carbon::parse($d)->addDay()->toDateString()))
            ->when(array_key_exists($f('origin'), LeadDashboardLead::ORIGINS), fn ($q) => $q->where('origin', $f('origin')));

        [$column, $direction] = self::SORTS[$sort] ?? self::SORTS['newest'];
        if (in_array($column, ['deal_value', 'followup1_date'], true)) {
            $query->orderByRaw("$column is null");
        }

        return $query->orderBy($column, $direction)->orderBy('id', $direction === 'asc' ? 'asc' : 'desc');
    }

    private static function date(string $value): ?string
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) ? $value : null;
    }
}
