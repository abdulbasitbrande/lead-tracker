<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;

/**
 * "Add to Home Screen": what a phone shows as the app's name and icon, and the page it opens on. A client's dashboard
 * has its own, so their app opens their dashboard; the team's opens the list of dashboards. No sign-in needed and
 * nothing about the client in it: the phone reads it from the sign-in page too.
 */
class AppManifestController extends Controller
{
    public function __invoke(?string $slug = null): JsonResponse
    {
        $start = $slug ? route('lead-portal.home', $slug, false) : route('lead-dashboards.index', [], false);
        $icon = fn (string $file) => asset('brand/' . $file) . '?v=' . @filemtime(public_path('brand/' . $file));

        return response()->json([
            'id' => $start,
            'name' => 'USEO Lead Tracker',
            'short_name' => 'Lead Tracker',
            'description' => 'Leads, follow-ups and reports.',
            'start_url' => $start,
            // A client's app stays inside their dashboard; the team's covers the client dashboards they open
            'scope' => $slug ? $start : '/',
            'display' => 'standalone',
            'orientation' => 'any',
            'background_color' => '#FFFFFF',
            'theme_color' => '#FFFFFF',
            'icons' => [
                ['src' => $icon('app-icon-192.png'), 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any'],
                ['src' => $icon('app-icon-512.png'), 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any'],
                ['src' => $icon('app-icon-maskable-512.png'), 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable'],
            ],
        ], 200, ['Content-Type' => 'application/manifest+json', 'Cache-Control' => 'public, max-age=3600'], JSON_UNESCAPED_SLASHES);
    }
}
