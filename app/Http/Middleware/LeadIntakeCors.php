<?php

namespace App\Http\Middleware;

use App\Models\LeadDashboard;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * CORS for the lead intake (docs/lead-dashboards.md), so a landing page can send its form with fetch()
 * and read the JSON answer. Any website may post, unless the dashboard only accepts its landing page
 * domains: then only those origins are allowed. Runs outside the rate limiter so 404 / 422 / 429
 * answers are readable too. No cookies are involved (no Allow-Credentials).
 */
class LeadIntakeCors
{
    public function handle(Request $request, Closure $next): Response
    {
        $origin = $request->headers->get('Origin');
        $dashboard = LeadDashboard::where('intake_token', (string) $request->route('token'))->first();

        $allow = '*';
        if ($dashboard?->restrict_to_landing_pages) {
            $allow = $origin && $dashboard->isLandingUrl($origin) ? $origin : null;
        }

        // Preflight (fetch with Content-Type: application/json)
        $response = $request->isMethod('OPTIONS') ? response()->noContent() : $next($request);

        if ($allow) {
            $response->headers->set('Access-Control-Allow-Origin', $allow);
            $response->headers->set('Access-Control-Allow-Methods', 'POST, OPTIONS');
            $response->headers->set('Access-Control-Allow-Headers', 'Content-Type, Accept, X-Requested-With');
            $response->headers->set('Access-Control-Max-Age', '86400');
        }
        if ($allow !== '*') {
            $response->headers->set('Vary', trim($response->headers->get('Vary', '') . ', Origin', ', '));
        }

        return $response;
    }
}
