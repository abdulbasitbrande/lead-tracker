<?php

namespace App\Services\LeadDashboard;

/**
 * Cleans what an admin types when creating or editing a lead dashboard.
 */
class DashboardInput
{
    /** "a.com\nhttps://b.com/x" → ["https://a.com", "https://b.com/x"] */
    public static function urls(string $text): array
    {
        return collect(preg_split('/[\s,]+/', $text))
            ->map(fn ($u) => trim($u))
            ->filter()
            ->map(fn ($u) => preg_match('#^https?://#i', $u) ? $u : 'https://' . $u)
            ->filter(fn ($u) => filter_var($u, FILTER_VALIDATE_URL) && parse_url($u, PHP_URL_HOST) && str_contains((string) parse_url($u, PHP_URL_HOST), '.'))
            ->map(fn ($u) => mb_substr($u, 0, 500))
            ->unique()->values()->take(25)->all();
    }

    public static function emails(string $text): array
    {
        return collect(preg_split('/[\s,;]+/', $text))->map(fn ($e) => mb_strtolower(trim($e)))
            ->filter(fn ($e) => filter_var($e, FILTER_VALIDATE_EMAIL))->unique()->values()->take(10)->all();
    }

    /** 12 characters without look-alikes (no 0/O, 1/l/I), easy to read out over the phone */
    public static function password(): string
    {
        $alphabet = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';

        return collect(range(1, 12))->map(fn () => $alphabet[random_int(0, strlen($alphabet) - 1)])->implode('');
    }
}
