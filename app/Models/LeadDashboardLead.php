<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * One lead on a client's lead dashboard: a row of the "Leads Tracking Sheet" template plus the pipeline
 * status, deal value and where the lead came from (UTM tags, click IDs, landing page, referrer).
 */
class LeadDashboardLead extends Model
{
    use SoftDeletes;

    /** The sheet's columns, in its order, with its headings (export and import use these) */
    public const SHEET_COLUMNS = [
        'lead_date' => 'Date',
        'name' => 'Name',
        'phone' => 'Phone',
        'email' => 'Email ID',
        'lead_source' => 'Lead Source',
        'service_interest' => 'Interested in (Service Type)',
        'comments' => 'Any Other Comments',
        'assigned_to' => 'Assigned To (Sales Person)',
        'quality' => 'Leads Quality (MQL)',
        'sql_status' => 'SQL',
        'sales_comments' => 'Status or Comments from Sales',
        'converted' => 'Converted (Yes No)',
        'followup_required' => 'Followup Required',
        'followup1_date' => '1st Followup Date',
        'followup1_status' => 'Status',
        'followup2_date' => '2nd Followup Date',
        'followup2_status' => 'Status',
    ];

    /** Columns added after the sheet's in exports */
    public const EXTRA_COLUMNS = [
        // The address of the landing page the lead was sent from
        'landing_page_url' => 'Lead Source (URL)',
        // The ?leadsource= tag of the landing page link (ChatGPT-Ads, Google-Ads…)
        'url_lead_source' => 'Lead Source Channel',
        'status' => 'Pipeline Status',
        'deal_value' => 'Deal Value',
        'channel' => 'Channel',
        'utm_source' => 'UTM Source',
        'utm_medium' => 'UTM Medium',
        'utm_campaign' => 'UTM Campaign',
        'utm_term' => 'UTM Term',
        'utm_content' => 'UTM Content',
        'gclid' => 'GCLID',
        'fbclid' => 'FBCLID',
        'form_name' => 'Form',
        'referrer' => 'Referrer',
        'created_at' => 'Received At',
    ];

    /** Readable field names for the activity history */
    public const FIELD_LABELS = [
        'lead_date' => 'Date',
        'name' => 'Name',
        'phone' => 'Phone',
        'email' => 'Email',
        'lead_source' => 'Lead source',
        'url_lead_source' => 'Lead source channel',
        'landing_page_url' => 'Lead source (URL)',
        'form_name' => 'Form',
        'service_interest' => 'Interested in',
        'comments' => 'Comments',
        'assigned_to' => 'Assigned to',
        'quality' => 'Lead quality',
        'sql_status' => 'SQL',
        'sales_comments' => 'Comments from sales',
        'converted' => 'Converted',
        'followup_required' => 'Follow-up required',
        'followup1_date' => '1st follow-up date',
        'followup1_status' => '1st follow-up status',
        'followup2_date' => '2nd follow-up date',
        'followup2_status' => '2nd follow-up status',
        'status' => 'Status',
        'deal_value' => 'Deal value',
    ];

    /** Sheet dropdown: Lead Source */
    public const LEAD_SOURCES = ['Form Enquiry', 'Whatsapp', 'Phone Call', 'Email', 'Online Chat Widget'];

    /** Sheet dropdown: Leads Quality (MQL) */
    public const QUALITIES = ['qualified' => 'Qualified', 'non_qualified' => 'Non Qualified'];

    /** Marketing-qualified, counted as MQL */
    public const MQL_QUALITIES = ['qualified'];

    /** Sheet dropdown: SQL (sales qualified) */
    public const SQL_OPTIONS = ['qualified' => 'Qualified', 'non_qualified' => 'Non Qualified'];

    /** Sheet dropdown used by Converted (Yes No) and Followup Required */
    public const ANSWERS = ['yes' => 'Yes', 'no' => 'No', 'in_progress' => 'In Progress', 'future_prospect' => 'Future Prospect'];

    /** The sheet's dropdown columns and their options, as in the Leads Tracking Sheet */
    public static function dropdowns(): array
    {
        return [
            'lead_source' => array_combine(self::LEAD_SOURCES, self::LEAD_SOURCES),
            'quality' => self::QUALITIES,
            'sql_status' => self::SQL_OPTIONS,
            'converted' => self::ANSWERS,
            'followup_required' => self::ANSWERS,
        ];
    }

    /** Pipeline */
    public const STATUSES = ['new' => 'New', 'contacted' => 'Contacted', 'qualified' => 'Qualified', 'won' => 'Won', 'lost' => 'Lost'];

    public const STATUS_COLOURS = [
        'new' => 'bg-blue-50 text-blue-700 border-blue-200',
        'contacted' => 'bg-amber-50 text-amber-700 border-amber-200',
        'qualified' => 'bg-violet-50 text-violet-700 border-violet-200',
        'won' => 'bg-emerald-50 text-emerald-700 border-emerald-200',
        'lost' => 'bg-rose-50 text-rose-700 border-rose-200',
    ];

    /** Dot next to the status (the CRM's stylesheet keeps every <select> white) */
    public const STATUS_DOTS = [
        'new' => 'bg-blue-500',
        'contacted' => 'bg-amber-400',
        'qualified' => 'bg-violet-500',
        'won' => 'bg-emerald-500',
        'lost' => 'bg-rose-400',
    ];

    public const ORIGINS = ['form' => 'Landing page', 'import' => 'Imported', 'manual' => 'Added by hand'];

    protected $fillable = [
        'lead_dashboard_id',
        'lead_date', 'name', 'phone', 'email', 'lead_source', 'url_lead_source', 'service_interest', 'comments', 'assigned_to', 'owner_id',
        'quality', 'sql_status', 'sales_comments', 'converted', 'followup_required',
        'followup1_date', 'followup1_status', 'followup2_date', 'followup2_status',
        'status', 'deal_value', 'origin', 'channel',
        'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content', 'gclid', 'fbclid',
        'landing_page_url', 'form_name', 'referrer', 'extra', 'ip_address', 'user_agent', 'dedupe_hash', 'first_viewed_at',
    ];

    protected $attributes = [
        'status' => 'new',
        'origin' => 'form',
    ];

    protected function casts(): array
    {
        return [
            'lead_date' => 'date',
            'followup1_date' => 'date',
            'followup2_date' => 'date',
            'deal_value' => 'decimal:2',
            'extra' => 'array',
            'first_viewed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        // Keep the sheet's Yes/No columns and the pipeline status telling the same story
        static::saving(function (LeadDashboardLead $lead) {
            // The sheet's "Assigned To (Sales Person)" shows the team member who owns the lead
            if ($lead->isDirty('owner_id')) {
                $lead->assigned_to = $lead->owner_id ? LeadDashboardUser::whereKey($lead->owner_id)->value('name') : null;
            }

            // Where a landing page lead (or any lead with ad tags) came from: Google Ads, Organic search, Direct…
            if (blank($lead->channel) && ($lead->origin === 'form' || filled($lead->utm_source) || filled($lead->utm_medium) || filled($lead->gclid) || filled($lead->fbclid) || filled($lead->referrer))) {
                $lead->channel = \App\Services\LeadDashboard\LeadChannel::detect($lead->getAttributes() + ['extra' => $lead->extra]);
            }

            // "Lead Source Channel": the ?leadsource= tag of the landing page link, when nothing else set it
            if (blank($lead->url_lead_source) && $lead->isDirty('landing_page_url')) {
                $lead->url_lead_source = \App\Services\LeadDashboard\LeadIntake::urlLeadSource($lead->landing_page_url);
            }

            if ($lead->isDirty('status')) {
                if ($lead->status === 'won') {
                    $lead->converted = 'yes';
                } elseif ($lead->getOriginal('status') === 'won' && $lead->converted === 'yes' && ! $lead->isDirty('converted')) {
                    $lead->converted = $lead->status === 'lost' ? 'no' : 'in_progress';
                } elseif ($lead->status === 'lost' && blank($lead->converted)) {
                    $lead->converted = 'no';
                }
            } elseif ($lead->isDirty('converted') && $lead->converted === 'yes') {
                $lead->status = 'won';
            }

            // The client works the sheet's columns; the pipeline status behind them follows Converted
            if (! $lead->isDirty('status') && $lead->isDirty('converted')) {
                if ($lead->converted === 'no') {
                    $lead->status = 'lost';
                } elseif (in_array($lead->status, ['won', 'lost'], true) && $lead->converted !== 'yes') {
                    $lead->status = 'contacted';
                }
            }

            if (in_array($lead->status, ['new', 'contacted'], true) && $lead->sql_status === 'qualified' && $lead->isDirty('sql_status')) {
                $lead->status = 'qualified';
            }

            if ($lead->status === 'new' && ! $lead->isDirty('status') && (
                ($lead->isDirty('followup1_status') && filled($lead->followup1_status))
                || ($lead->isDirty('followup1_date') && filled($lead->followup1_date))
                || ($lead->isDirty('sales_comments') && filled($lead->sales_comments))
            )) {
                $lead->status = 'contacted';
            }
        });
    }

    public function dashboard(): BelongsTo
    {
        return $this->belongsTo(LeadDashboard::class, 'lead_dashboard_id');
    }

    /** The team member the lead is assigned to (sales managers see only their own) */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(LeadDashboardUser::class, 'owner_id');
    }

    public function tasks(): HasMany
    {
        return $this->hasMany(LeadDashboardTask::class, 'lead_id');
    }

    /** Leads this login may see: all of the dashboard's, or a sales manager's own */
    public function scopeVisibleTo($query, LeadDashboardUser $user)
    {
        $query->where('lead_dashboard_id', $user->lead_dashboard_id);

        return $user->seesAllLeads() ? $query : $query->where('owner_id', $user->id);
    }

    public function activities(): HasMany
    {
        return $this->hasMany(LeadDashboardActivity::class, 'lead_id');
    }

    public function displayName(): string
    {
        return $this->name ?: ($this->email ?: ($this->phone ?: 'Unnamed lead'));
    }

    public function initials(): string
    {
        return mb_strtoupper(mb_substr($this->name ?: ($this->email ?: '?'), 0, 2));
    }

    /** Channel for display: the detected one, or how the lead was added (by hand, imported) */
    public function channelLabel(): string
    {
        return $this->channel ?: (self::ORIGINS[$this->origin] ?? 'Unknown');
    }

    public function channelDetail(): ?string
    {
        return \App\Services\LeadDashboard\LeadChannel::detail($this->channel, $this->only(['utm_source', 'utm_campaign', 'referrer']));
    }

    public function channelColour(): string
    {
        return \App\Services\LeadDashboard\LeadChannel::COLOURS[$this->channel] ?? 'bg-gray-50 text-gray-600 border-gray-200';
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? ucfirst((string) $this->status);
    }

    /** A dropdown value as the sheet shows it (Yes, In Progress, Non Qualified…) */
    public static function label(string $field, $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }
        if ($value instanceof \DateTimeInterface) {
            return $value->format('d M Y');
        }

        return match ($field) {
            'quality' => self::QUALITIES[$value] ?? (string) $value,
            'sql_status' => self::SQL_OPTIONS[$value] ?? self::ANSWERS[$value] ?? (string) $value,
            'converted', 'followup_required' => self::ANSWERS[$value] ?? (string) $value,
            'status' => self::STATUSES[$value] ?? (string) $value,
            default => (string) $value,
        };
    }

    /** A follow-up is due today or overdue and the lead is still open */
    public function followupDue(): ?\Carbon\CarbonInterface
    {
        if (in_array($this->status, ['won', 'lost'], true)) {
            return null;
        }
        $next = $this->nextFollowupDate();

        return $next && $next->lte(today()) ? $next : null;
    }

    /** The follow-up date that has not been done yet (2nd once the 1st has a status) */
    public function nextFollowupDate(): ?\Carbon\CarbonInterface
    {
        if ($this->followup2_date && blank($this->followup2_status)) {
            return $this->followup2_date;
        }
        if ($this->followup1_date && blank($this->followup1_status)) {
            return $this->followup1_date;
        }

        return null;
    }

    /** Leads with a follow-up date today or earlier that has no status yet, still open */
    public function scopeFollowupDue($query)
    {
        // "< tomorrow" rather than "<= today": works whether the date column holds a date or a date-time
        $tomorrow = today()->addDay()->toDateString();

        return $query->whereNotIn('status', ['won', 'lost'])->where(function ($q) use ($tomorrow) {
            $q->where(fn ($q) => $q->whereNotNull('followup1_date')->where('followup1_date', '<', $tomorrow)
                ->where(fn ($q) => $q->whereNull('followup1_status')->orWhere('followup1_status', '')))
              ->orWhere(fn ($q) => $q->whereNotNull('followup2_date')->where('followup2_date', '<', $tomorrow)
                ->where(fn ($q) => $q->whereNull('followup2_status')->orWhere('followup2_status', '')));
        });
    }
}
