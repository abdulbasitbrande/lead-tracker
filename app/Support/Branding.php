<?php

namespace App\Support;

use App\Models\LeadDashboard;
use App\Models\Organization;
use Illuminate\Support\Facades\Storage;

/**
 * The agency's name, logo, icon and privacy policy link on the sign-in pages and browser tabs. What an admin saved
 * on Lead Dashboards → Branding wins; config/branding.php (.env: BRAND_AGENCY_NAME, BRAND_FAVICON, BRAND_LOGO,
 * BRAND_PRIVACY_URL) is the fallback, and what shows before anything is saved.
 */
class Branding
{
    /** Folders of the public disk the "media" route serves */
    public const AVATARS = 'avatars';

    public const FILES = 'branding';

    private const REMEMBERED = 'branding.organization';

    /**
     * Whose branding this page shows: the signed-in person's organization, on a client's sign-in page the
     * organization of that dashboard, otherwise the first (usually the only) one.
     */
    public static function organization(): ?Organization
    {
        // Looked up once per request: a page asks for the name, the icon and the logo
        $request = request();
        if ($request->attributes->has(self::REMEMBERED)) {
            return $request->attributes->get(self::REMEMBERED);
        }

        $org = rescue(function () use ($request) {
            if ($orgId = auth('web')->user()?->org_id) {
                return Organization::find($orgId);
            }
            if ($dashboard = auth('lead_dashboard')->user()?->dashboard) {
                return Organization::find($dashboard->org_id);
            }
            $slug = $request->route('slug');
            if (is_string($slug) && ($orgId = LeadDashboard::where('slug', $slug)->value('org_id'))) {
                return Organization::find($orgId);
            }

            return Organization::orderBy('id')->first();
        }, null, false);
        $request->attributes->set(self::REMEMBERED, $org);

        return $org;
    }

    /** After the branding is changed, so the same request shows the new one */
    public static function forget(): void
    {
        request()->attributes->remove(self::REMEMBERED);
    }

    /** The agency's name, as its clients know it */
    public static function title(): string
    {
        return (string) (self::organization()?->brand_name ?: config('branding.agency') ?: config('app.name', 'Lead Tracker'));
    }

    public static function faviconUrl(): string
    {
        return self::mediaUrl(self::organization()?->favicon_path)
            ?? self::url((string) config('branding.favicon', 'favicon.ico'))
            ?? asset('favicon.ico');
    }

    /** Optional logo for the sign-in pages; null shows the name instead */
    public static function logoUrl(): ?string
    {
        return self::mediaUrl(self::organization()?->logo_path) ?? self::url((string) config('branding.logo', ''));
    }

    /** Optional link to the agency's privacy policy, shown under the password reset forms as in the CRM */
    public static function privacyUrl(): ?string
    {
        $url = trim((string) (self::organization()?->privacy_url ?: config('branding.privacy_url')));

        return preg_match('#^https?://#i', $url) ? $url : null;
    }

    /** An uploaded file's address (route "media"), or null when there is none or the file is gone */
    public static function mediaUrl(?string $path): ?string
    {
        $path = ltrim((string) $path, '/');
        if ($path === '' || ! preg_match('#^(' . self::AVATARS . '|' . self::FILES . ')/[A-Za-z0-9._-]+$#', $path)) {
            return null;
        }

        return Storage::disk('public')->exists($path) ? route('media', ['path' => $path]) : null;
    }

    /** A full URL as it is; anything else is a file under public/ */
    private static function url(string $value): ?string
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }

        if (preg_match('#^https?://#i', $value)) {
            return $value;
        }

        // The file's change time goes in the address: browsers and the host's CDN keep icons for a week, and
        // would go on showing the old one after it is replaced
        $path = ltrim($value, '/');
        $file = public_path($path);

        return asset($path) . (! str_contains($path, '?') && is_file($file) ? '?v=' . filemtime($file) : '');
    }
}
