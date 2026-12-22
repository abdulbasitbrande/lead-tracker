<?php

namespace App\Http\Controllers\LeadDashboard;

use App\Http\Controllers\Controller;
use App\Models\LeadDashboard;
use App\Services\LeadDashboard\LeadIntake;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Where landing page forms send their leads (docs/lead-dashboards.md). No login: the dashboard's
 * unguessable token in the URL only allows adding leads to that dashboard. Rate limited per IP,
 * honeypot-checked, double submits saved once. Answers JSON (fetch / AJAX, snippet, webhooks) or
 * redirects (plain HTML forms) to the thank-you page. CORS headers: LeadIntakeCors middleware.
 */
class IntakeController extends Controller
{
    private function dashboard(string $token): LeadDashboard
    {
        return LeadDashboard::where('intake_token', $token)->where('is_active', true)->firstOrFail();
    }

    private function wantsJson(Request $request): bool
    {
        return $request->expectsJson() || $request->isJson() || $request->input('_format') === 'json';
    }

    /** CORS preflight: answered by the lead.cors middleware */
    public function options()
    {
        return response()->noContent();
    }

    public function store(Request $request, string $token)
    {
        $dashboard = $this->dashboard($token);
        $json = $this->wantsJson($request);

        if ($dashboard->restrict_to_landing_pages) {
            $from = $request->headers->get('origin') ?: $request->headers->get('referer') ?: $request->input('landing_page_url');
            if (! $dashboard->isLandingUrl($from)) {
                return response()->json(['ok' => false, 'message' => 'This website is not allowed to send leads to this dashboard.'], 403);
            }
        }

        try {
            $result = LeadIntake::submit($dashboard, $request->except(['_token']), [
                'ip' => $request->ip(),
                'user_agent' => $request->userAgent(),
                'referer' => $request->headers->get('referer'),
            ]);
        } catch (ValidationException $e) {
            if ($json) {
                return response()->json(['ok' => false, 'message' => $e->validator->errors()->first(), 'errors' => $e->errors()], 422);
            }

            return redirect()->route('lead-intake.thanks', ['token' => $token, 'error' => $e->validator->errors()->first()]);
        }

        if ($json) {
            return response()->json([
                'ok' => true,
                'message' => 'Thank you. We will be in touch shortly.',
                // Bots get the same answer as people
                'duplicate' => $result['status'] === 'duplicate',
            ], $result['status'] === 'duplicate' ? 200 : 201);
        }

        $redirect = (string) $request->input('redirect_to', '');
        if ($redirect !== '' && $dashboard->isLandingUrl($redirect) && preg_match('#^https?://#i', $redirect)) {
            return redirect()->away($redirect);
        }

        return redirect()->route('lead-intake.thanks', ['token' => $token]);
    }

    public function thanks(Request $request, string $token)
    {
        $dashboard = $this->dashboard($token);
        $back = collect($dashboard->landing_pages ?? [])->first();

        return response()->view('lead-dashboard.thanks', [
            'error' => is_string($request->query('error')) ? mb_substr($request->query('error'), 0, 200) : null,
            'back' => $back,
        ]);
    }

    /**
     * The embeddable script: remembers the visitor's UTM tags and ad click IDs (90 days, on the
     * landing page's own domain), and sends forms marked data-lead-dashboard (or all forms, with
     * data-forms="all") to the intake URL with that attribution, the landing page and the referrer.
     */
    public function snippet(string $token)
    {
        $dashboard = $this->dashboard($token);

        $js = strtr(file_get_contents(resource_path('lead-dashboard/snippet.js')), [
            '__ENDPOINT__' => json_encode($dashboard->intakeUrl(), JSON_UNESCAPED_SLASHES),
            '__PARAMS__' => json_encode([...LeadIntake::UTM, 'gclid', 'fbclid', ...LeadIntake::CLICK_IDS, 'leadsource']),
            '__STORAGE_KEY__' => json_encode('ld_attr_' . substr(hash('sha256', $dashboard->intake_token), 0, 8)),
            // The field list saved in the CRM (escaped so a field name can never end the script)
            '__FIELDS__' => json_encode(array_values(array_map(fn ($f) => ['field' => (string) $f['field'], 'as' => (string) $f['as']], $dashboard->field_map ?? [])), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT),
            '__FORM__' => json_encode((string) $dashboard->form_selector, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT),
        ]);

        return response($js, 200, [
            'Content-Type' => 'application/javascript; charset=utf-8',
            // Short cache: a field list changed in the CRM reaches the landing page within a minute
            'Cache-Control' => 'public, max-age=60',
            'Access-Control-Allow-Origin' => '*',
        ]);
    }
}
