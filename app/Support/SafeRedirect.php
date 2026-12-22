<?php

namespace App\Support;

/**
 * Turns a stored "where they were going" address into a path of this app, or null when it points anywhere else.
 * Used after sign-in so a crafted link can never send someone to another website.
 */
class SafeRedirect
{
    public static function localPath(?string $url): ?string
    {
        if (! is_string($url) || $url === '' || str_contains($url, '\\') || preg_match('/[\x00-\x1F]/', $url)) {
            return null;
        }

        $base = rtrim(url('/'), '/');
        if (str_starts_with($url, $base . '/') || $url === $base) {
            $path = substr($url, strlen($base)) ?: '/';
        } elseif (str_starts_with($url, '/') && ! str_starts_with($url, '//')) {
            $path = $url;
        } else {
            return null;
        }

        $path = parse_url($path, PHP_URL_PATH) ?: '/';

        return str_contains($path, '..') ? null : $path;
    }
}
