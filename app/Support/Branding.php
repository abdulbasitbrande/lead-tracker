<?php

namespace App\Support;

/**
 * Names and icon on the sign-in pages and browser tabs, from config/branding.php (.env: BRAND_AGENCY_NAME,
 * BRAND_FAVICON, BRAND_LOGO).
 */
class Branding
{
    /** The agency's name, as its clients know it */
    public static function title(): string
    {
        return (string) (config('branding.agency') ?: config('app.name', 'Lead Tracker'));
    }

    public static function faviconUrl(): string
    {
        return self::url((string) config('branding.favicon', 'favicon.ico')) ?? asset('favicon.ico');
    }

    /** Optional logo for the sign-in pages; null shows the name instead */
    public static function logoUrl(): ?string
    {
        return self::url((string) config('branding.logo', ''));
    }

    /** A full URL as it is; anything else is a file under public/ */
    private static function url(string $value): ?string
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }

        return preg_match('#^https?://#i', $value) ? $value : asset(ltrim($value, '/'));
    }
}
