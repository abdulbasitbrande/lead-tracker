<?php

namespace App\Services\LeadDashboard;

use App\Models\LeadDashboard;
use App\Models\LeadDashboardLead;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Turns a landing page form post (any field names: WordPress, Elementor, Unbounce, plain HTML, JSON
 * webhooks) into a lead on the dashboard. Bots that fill the honeypot are answered as if accepted and
 * dropped; the same submission twice within a few minutes (double click, refresh) is saved once.
 */
class LeadIntake
{
    /** Hidden fields a person never fills */
    public const HONEYPOTS = ['_hp', 'hp_website', 'website_url'];

    /** Posted field names (lower case, "-" and spaces as "_") mapped to lead columns, first match wins */
    public const ALIASES = [
        'name' => ['name', 'full_name', 'fullname', 'your_name', 'contact_name', 'customer_name', 'client_name'],
        'email' => ['email', 'email_address', 'your_email', 'e_mail', 'email_id', 'mail'],
        'phone' => ['phone', 'phone_number', 'mobile', 'mobile_number', 'tel', 'telephone', 'your_phone', 'contact_number', 'whatsapp', 'whatsapp_number', 'number'],
        'service_interest' => ['service', 'service_type', 'interested_in', 'interest', 'services', 'your_service', 'product', 'treatment', 'course', 'property_type'],
        'comments' => ['message', 'comments', 'comment', 'your_message', 'enquiry', 'inquiry', 'notes', 'details', 'requirements', 'description'],
        'lead_source' => ['lead_source'],
        // The landing page link's ?leadsource=ChatGPT-Ads (sent by the snippet), or a hidden field of that name
        'url_lead_source' => ['leadsource', 'url_lead_source', 'lead_source_url'],
        'landing_page_url' => ['landing_page_url', 'landing_page', 'landing_url', 'page_url'],
        // Which form on the page sent it ("Popup: Get a quote", "Footer"…): worked out by the lead script, or a field of that name
        'form_name' => ['_form', 'form_name', 'lead_form'],
        'referrer' => ['referrer', 'referer'],
    ];

    public const UTM = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content'];

    /** Other ad click IDs, kept with the lead's extra data */
    public const CLICK_IDS = ['msclkid', 'ttclid', 'gbraid', 'wbraid', 'li_fat_id', 'twclid', 'sccid'];

    /** Never stored as extra form fields */
    private const IGNORED = ['_token', '_method', '_t', '_format', 'redirect_to', 'redirect', 'g_recaptcha_response', 'h_captcha_response', 'cf_turnstile_response', 'action', 'form_id', 'submit', 'first_name', 'last_name', '_visit'];

    /**
     * @return array{lead: ?LeadDashboardLead, status: 'created'|'duplicate'|'spam'}
     *
     * @throws ValidationException when there is no email or phone, or they are not valid
     */
    public static function submit(LeadDashboard $dashboard, array $input, array $meta = []): array
    {
        // extra[Field name]=answer: "other answers" sent by the existing-form script, kept under the form's own field
        // names (never matched to name / phone / …, whatever they are called)
        $answers = [];
        foreach (is_array($input['extra'] ?? null) ? $input['extra'] : [] as $key => $value) {
            $value = is_array($value) ? implode(', ', array_filter($value, 'is_scalar')) : $value;
            if (is_scalar($value) && trim((string) $value) !== '' && count($answers) < 30) {
                $answers[Str::limit(trim(str_replace(['[', ']'], ' ', (string) $key)), 60, '')] = self::clip(trim((string) $value), 1000);
            }
        }
        unset($input['extra']);
        // The visitor's journey from the lead script (pages opened, visits, screen…): kept apart, never a form field
        $visit = LeadVisitor::clean($input['_visit'] ?? null);
        unset($input['_visit']);
        $input = self::flatten($input);

        foreach (self::HONEYPOTS as $field) {
            if (filled($input[$field] ?? null)) {
                return ['lead' => null, 'status' => 'spam'];
            }
        }

        $values = self::map($input);
        if (array_key_exists('form_name', $values)) {
            $values['form_name'] = self::clip(is_scalar($values['form_name']) ? trim(preg_replace('/\s+/', ' ', (string) $values['form_name'])) : null, 120);
        }
        if ($answers) {
            $values['extra']['fields'] = array_slice([...$answers, ...($values['extra']['fields'] ?? [])], 0, 30, true);
        }
        if ($visit) {
            $values['extra']['visit'] = $visit;
        }

        Validator::make($values, [
            'name' => ['nullable', 'string', 'max:190'],
            'email' => ['nullable', 'string', 'max:190', 'email:rfc'],
            'phone' => ['nullable', 'string', 'regex:/^[0-9+()\s.\-]{6,40}$/'],
            'comments' => ['nullable', 'string', 'max:5000'],
        ], [
            'phone.regex' => 'Enter a valid phone number.',
            'email.email' => 'Enter a valid email address.',
        ])->after(function ($validator) use ($values) {
            if (blank($values['email'] ?? null) && blank($values['phone'] ?? null)) {
                $validator->errors()->add('email', 'Enter an email address or phone number.');
            }
        })->validate();

        $hash = self::hash($dashboard, $values);
        $window = (int) config('lead_dashboards.dedupe_minutes', 30);

        // Two posts at the same moment (double click): only the first gets through
        if (! Cache::add('lead-intake:' . $hash, true, now()->addSeconds(20))) {
            return ['lead' => self::recentDuplicate($dashboard, $hash, $window), 'status' => 'duplicate'];
        }
        if ($existing = self::recentDuplicate($dashboard, $hash, $window)) {
            return ['lead' => $existing, 'status' => 'duplicate'];
        }
        // The same enquiry sent again (say after fixing a phone number the page refused): one lead. Until someone
        // updates it, the newer send's details win; after that only its blanks are filled in.
        if ($same = self::samePerson($dashboard, $values, $window)) {
            $untouched = ! $same->first_viewed_at;
            $fill = [];
            foreach (['name', 'phone', 'email', 'service_interest', 'comments', 'url_lead_source', 'form_name', ...self::UTM, 'gclid', 'fbclid'] as $column) {
                $new = $values[$column] ?? null;
                if (filled($new) && (blank($same->{$column}) || ($untouched && (string) $same->{$column} !== (string) $new))) {
                    $fill[$column] = $new;
                }
            }
            // The visitor's journey, when the first send had none
            if ($visit && empty($same->extra['visit'])) {
                $same->forceFill(['extra' => [...($same->extra ?? []), 'visit' => $visit]])->saveQuietly();
            }
            if ($fill) {
                $same->fill($fill)->save();
                LeadHistory::record($dashboard, $same, 'updated', 'Sent the form again: ' . implode(', ', array_map(fn ($c) => LeadDashboardLead::FIELD_LABELS[$c] ?? str_replace('_', ' ', $c), array_keys($fill))) . ' updated',
                    null, ['actor_type' => 'system', 'actor_id' => null, 'actor_name' => 'Landing page']);
            }

            return ['lead' => $same, 'status' => 'duplicate'];
        }

        $lead = LeadDashboardLead::create([
            ...$values,
            'lead_dashboard_id' => $dashboard->id,
            'lead_date' => today(),
            'lead_source' => self::source($values['lead_source'] ?? null) ?? 'Form Enquiry',
            'landing_page_url' => self::clip(self::webUrl($values['landing_page_url'] ?? null) ?? self::webUrl($meta['referer'] ?? null), 500),
            'referrer' => self::clip(self::webUrl($values['referrer'] ?? null), 500),
            'origin' => 'form',
            'ip_address' => $meta['ip'] ?? null,
            'user_agent' => self::clip($meta['user_agent'] ?? null, 255),
            'dedupe_hash' => $hash,
        ]);

        $dashboard->forceFill(['last_lead_at' => now()])->saveQuietly();

        $host = $lead->landing_page_url ? parse_url($lead->landing_page_url, PHP_URL_HOST) : null;
        LeadHistory::record($dashboard, $lead, 'created',
            'Lead received from ' . ($host ? 'landing page ' . $host : 'a landing page form') . ($lead->utm_campaign ? ' (campaign: ' . $lead->utm_campaign . ')' : ''),
            null, ['actor_type' => 'system', 'actor_id' => null, 'actor_name' => 'Landing page']);

        NewLeadNotifier::send($lead);

        return ['lead' => $lead, 'status' => 'created'];
    }

    /** Field values from the post, mapped onto lead columns; the rest is kept in "extra" */
    public static function map(array $input): array
    {
        $byKey = [];
        foreach ($input as $key => $value) {
            $byKey[self::key((string) $key)] ??= is_string($value) ? trim($value) : $value;
        }

        $values = [];
        $used = [];
        foreach (self::ALIASES as $column => $aliases) {
            foreach ($aliases as $alias) {
                if (filled($byKey[$alias] ?? null)) {
                    $values[$column] = $byKey[$alias];
                    $used[] = $alias;
                    break;
                }
            }
        }
        if (blank($values['name'] ?? null) && (filled($byKey['first_name'] ?? null) || filled($byKey['last_name'] ?? null))) {
            $values['name'] = trim(($byKey['first_name'] ?? '') . ' ' . ($byKey['last_name'] ?? ''));
        }

        foreach ([...self::UTM, 'gclid', 'fbclid'] as $param) {
            if (filled($byKey[$param] ?? null)) {
                $values[$param] = self::clip($byKey[$param], 255);
                $used[] = $param;
            }
        }

        $extra = [];
        foreach (self::CLICK_IDS as $param) {
            if (filled($byKey[$param] ?? null)) {
                $extra['click_ids'][$param] = self::clip($byKey[$param], 255);
                $used[] = $param;
            }
        }
        $skip = [...$used, ...self::IGNORED, ...self::HONEYPOTS];
        foreach ($byKey as $key => $value) {
            if (in_array($key, $skip, true) || blank($value) || count($extra['fields'] ?? []) >= 30) {
                continue;
            }
            $extra['fields'][Str::limit($key, 60, '')] = self::clip((string) $value, 1000);
        }
        if ($extra) {
            $values['extra'] = $extra;
        }

        foreach (['name', 'email', 'service_interest'] as $column) {
            if (isset($values[$column])) {
                $values[$column] = self::clip((string) $values[$column], 190);
            }
        }
        if (isset($values['url_lead_source'])) {
            $values['url_lead_source'] = self::clip((string) $values['url_lead_source'], 100);
        }
        if (isset($values['email'])) {
            $values['email'] = mb_strtolower($values['email']);
        }

        return $values;
    }

    /** "Your-Name", "your name" and "YOUR_NAME" are all "your_name" */
    private static function key(string $key): string
    {
        // Leading "_" is kept: _hp, _token and _format are ours, not form answers
        return preg_replace('/[\s\-]+/', '_', mb_strtolower(trim($key)));
    }

    /** Checkbox groups (["SEO","PPC"]) become "SEO, PPC"; deeper nesting is dropped */
    private static function flatten(array $input): array
    {
        $out = [];
        foreach ($input as $key => $value) {
            if (is_array($value)) {
                $scalars = array_filter($value, fn ($v) => is_scalar($v));
                if ($scalars && count($scalars) === count($value)) {
                    $out[$key] = implode(', ', array_map('strval', $scalars));
                }
            } elseif (is_scalar($value)) {
                $out[$key] = is_bool($value) ? ($value ? 'Yes' : 'No') : (string) $value;
            }
        }

        return $out;
    }

    /** One of the sheet's lead sources, in its spelling; anything else as posted */
    public static function source(?string $value): ?string
    {
        if (blank($value)) {
            return null;
        }
        $normal = preg_replace('/[^a-z]/', '', mb_strtolower($value));
        foreach (LeadDashboardLead::LEAD_SOURCES as $source) {
            if (preg_replace('/[^a-z]/', '', mb_strtolower($source)) === $normal) {
                return $source;
            }
        }

        return self::clip(trim($value), 64);
    }

    /** "ChatGPT-Ads" from https://site.ae/lp/?leadsource=ChatGPT-Ads (also LeadSource=, lead_source=, lead-source=) */
    public static function urlLeadSource(?string $url): ?string
    {
        $query = is_string($url) ? parse_url($url, PHP_URL_QUERY) : null;
        if (! is_string($query) || $query === '') {
            return null;
        }
        foreach (explode('&', $query) as $pair) {
            [$key, $value] = array_pad(explode('=', $pair, 2), 2, '');
            if (preg_replace('/[^a-z]/', '', mb_strtolower(urldecode($key))) === 'leadsource' && trim(urldecode($value)) !== '') {
                return self::clip(trim(urldecode($value)), 100);
            }
        }

        return null;
    }

    private static function hash(LeadDashboard $dashboard, array $values): string
    {
        return hash('sha256', implode('|', [
            $dashboard->id,
            mb_strtolower(trim((string) ($values['email'] ?? ''))),
            preg_replace('/\D/', '', (string) ($values['phone'] ?? '')),
            mb_strtolower(trim((string) ($values['name'] ?? ''))),
            mb_strtolower(trim((string) ($values['service_interest'] ?? ''))),
            preg_replace('/\s+/', ' ', mb_strtolower(trim((string) ($values['comments'] ?? '')))),
        ]));
    }

    private static function recentDuplicate(LeadDashboard $dashboard, string $hash, int $minutes): ?LeadDashboardLead
    {
        return LeadDashboardLead::where('lead_dashboard_id', $dashboard->id)
            ->where('dedupe_hash', $hash)
            ->where('created_at', '>=', now()->subMinutes($minutes))
            ->latest('id')
            ->first();
    }

    /**
     * A landing page lead from the last few minutes with the same email or phone number and the same message: the
     * same enquiry sent again (a different message is a new lead)
     */
    private static function samePerson(LeadDashboard $dashboard, array $values, int $minutes): ?LeadDashboardLead
    {
        $message = fn ($v) => preg_replace('/\s+/', ' ', mb_strtolower(trim((string) $v)));
        $email = mb_strtolower(trim((string) ($values['email'] ?? '')));
        $digits = substr(preg_replace('/\D/', '', (string) ($values['phone'] ?? '')), -9);
        if ($email === '' && strlen($digits) < 7) {
            return null;
        }

        return LeadDashboardLead::where('lead_dashboard_id', $dashboard->id)
            ->where('origin', 'form')
            ->where('created_at', '>=', now()->subMinutes($minutes))
            ->latest('id')
            ->take(50)
            ->get()
            ->first(fn ($lead) => $message($lead->comments) === $message($values['comments'] ?? '') && (
                ($email !== '' && mb_strtolower((string) $lead->email) === $email)
                || (strlen($digits) >= 7 && substr(preg_replace('/\D/', '', (string) $lead->phone), -9) === $digits)
            ));
    }

    /** Only http(s) addresses are kept: the dashboard shows the landing page as a link */
    private static function webUrl($value): ?string
    {
        $value = is_string($value) ? trim($value) : '';

        return preg_match('#^https?://[^\s]+$#i', $value) && parse_url($value, PHP_URL_HOST) ? $value : null;
    }

    private static function clip(?string $value, int $max): ?string
    {
        return $value === null || $value === '' ? null : mb_substr($value, 0, $max);
    }
}
