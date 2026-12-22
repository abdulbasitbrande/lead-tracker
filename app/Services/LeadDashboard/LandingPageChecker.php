<?php

namespace App\Services\LeadDashboard;

use App\Models\LeadDashboard;
use Illuminate\Support\Facades\Http;

/**
 * "Check a landing page" on the dashboard's Connect tab: reads a landing page the way a visitor's browser gets it,
 * and reports whether the snippet is on it, which forms and fields it has, whether the saved field list matches
 * them, and a suggested field list for each form.
 *
 * The page is fetched by the server, so only public web addresses are allowed: the host must resolve to public IP
 * addresses only, the connection is pinned to the address checked, redirects are followed by hand (each one checked),
 * and only ports 80 and 443.
 *
 * Forms that a page builds with JavaScript after loading are not in the HTML and cannot be seen here.
 */
class LandingPageChecker
{
    private const MAX_BYTES = 3_000_000;

    private const MAX_REDIRECTS = 3;

    /** Hostname → IP addresses; tests replace it */
    public static $resolver = null;

    /** Never suggested: spam traps, security tokens, tracking the snippet already sends, buttons */
    private const SKIP_NAMES = '/^(_hp|hp|honeypot|_token|csrf.*|_wpnonce|nonce|g-recaptcha-response|recaptcha.*|cf-turnstile-response|h-captcha-response|utm_.*|gclid|fbclid|msclkid|ttclid|gbraid|wbraid|li_fat_id|landing_page_url|referrer|_format|action|_wp_http_referer)$/i';

    private const SKIP_TYPES = ['submit', 'button', 'reset', 'image', 'file', 'password'];

    /**
     * @return array{ok: bool, error?: string, url?: string, snippet?: string, forms?: array, missing?: array}
     */
    public static function check(LeadDashboard $dashboard, string $url): array
    {
        $url = trim($url);
        if (! preg_match('#^https?://#i', $url)) {
            $url = 'https://' . $url;
        }

        try {
            [$finalUrl, $html] = self::fetch($url);
        } catch (\RuntimeException $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }

        return ['ok' => true, 'url' => $finalUrl, ...self::inspect($dashboard, $html)];
    }

    /** What the HTML holds: the snippet, the forms and their fields, and how the saved field list fits */
    public static function inspect(LeadDashboard $dashboard, string $html): array
    {
        $doc = new \DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $xpath = new \DOMXPath($doc);

        // The snippet: this dashboard's, another key's, or none
        $snippet = 'missing';
        foreach ($xpath->query('//script[@src]') as $script) {
            $src = $script->getAttribute('src');
            if (preg_match('#/lead-intake/([A-Za-z0-9]{40})/snippet\.js#', $src, $m)) {
                $snippet = hash_equals($dashboard->intake_token, $m[1]) ? 'installed' : 'other_key';
                if ($snippet === 'installed') {
                    break;
                }
            }
        }

        $listed = collect($dashboard->field_map ?? [])->pluck('field')->filter()->values();
        $forms = [];
        foreach ($xpath->query('//form') as $i => $form) {
            $fields = self::fields($xpath, $form);
            if (! $fields) {
                continue;
            }
            $names = array_column($fields, 'name');
            $suggested = self::suggest($fields);
            $forms[] = [
                'number' => $i + 1,
                'base_label' => self::baseLabel($xpath, $form),
                'id' => $form->getAttribute('id') ?: null,
                'action' => $form->getAttribute('action') ?: null,
                'fields' => array_map(fn ($f) => [...$f, 'listed' => $listed->contains($f['name']), 'suggest' => $suggested[$f['name']] ?? null], $fields),
                'matches' => $listed->intersect($names)->isNotEmpty(),
                'lead_form' => (bool) array_intersect($suggested, ['email', 'phone']),
                'suggested' => collect($suggested)->map(fn ($as, $field) => ['field' => (string) $field, 'as' => $as])->values()->all(),
            ];
        }

        $onPage = collect($forms)->pluck('fields')->flatten(1)->pluck('name');

        // What leads from each form are marked with ("Popup: Get a quote", "Footer"), as the lead script works it out
        // (resources/lead-dashboard/snippet.js, formLabel): numbered among the lead forms when two would read the same
        $leadForms = collect($forms)->filter(fn ($f) => $listed->isEmpty() || $f['matches'])->values();
        foreach ($forms as &$f) {
            $position = $leadForms->search(fn ($l) => $l['number'] === $f['number']);
            $position = $position === false ? $leadForms->count() : $position;
            if ($f['base_label'] === '') {
                $f['label'] = 'Form ' . ($position + 1);
            } else {
                $same = $leadForms->filter(fn ($l) => $l['base_label'] === $f['base_label'])->pluck('number');
                $f['label'] = $same->count() > 1 && $same->contains($f['number'])
                    ? $f['base_label'] . ' ' . ($same->search($f['number']) + 1)
                    : $f['base_label'];
            }
            $f['label'] = mb_substr($f['label'], 0, 120);
            unset($f['base_label']);
        }
        unset($f);

        // The same form twice (header and footer, popup copy): shown once, as "forms 1 and 2"
        $forms = collect($forms)->groupBy(fn ($f) => implode('|', array_column($f['fields'], 'name')))
            ->map(fn ($same) => [...$same->first(), 'numbers' => $same->pluck('number')->all(), 'labels' => $same->pluck('label')->unique()->values()->all()])
            ->values()->all();

        return [
            'snippet' => $snippet,
            'forms' => $forms,
            'missing' => $listed->diff($onPage)->values()->all(),
        ];
    }

    /**
     * Where the form sits (Popup, Footer, Header) and its own name (data-lead-form, name, a hidden form_name field,
     * aria-label, id): "Popup: Get a quote". The same rules as the lead script's baseLabel().
     */
    private static function baseLabel(\DOMXPath $xpath, \DOMElement $form): string
    {
        $clean = fn (?string $v) => trim(preg_replace('/\s+/', ' ', (string) $v));
        $place = '';
        foreach (['Popup', 'Footer', 'Header'] as $candidate) {
            for ($el = $form->parentNode; $el instanceof \DOMElement && ! in_array($el->nodeName, ['body', 'html'], true); $el = $el->parentNode) {
                if (self::isPlace($el, $candidate)) {
                    $place = $candidate;
                    break 2;
                }
            }
        }
        $hidden = $xpath->query('.//input[@type="hidden"][@name="form_name"]', $form)->item(0);
        $own = '';
        foreach ([$form->getAttribute('data-lead-form'), $form->getAttribute('name'), $hidden?->getAttribute('value'), $form->getAttribute('aria-label'), $form->getAttribute('id')] as $candidate) {
            if (($candidate = $clean($candidate)) !== '') {
                $own = $candidate;
                break;
            }
        }

        return $own !== '' && $place !== '' ? $place . ': ' . $own : ($own !== '' ? $own : $place);
    }

    private static function isPlace(\DOMElement $el, string $place): bool
    {
        $tag = $el->nodeName;
        $role = strtolower($el->getAttribute('role'));
        $class = ' ' . strtolower($el->getAttribute('class')) . ' ';
        $id = strtolower($el->getAttribute('id'));

        return match ($place) {
            'Popup' => $tag === 'dialog' || $role === 'dialog' || strtolower($el->getAttribute('aria-modal')) === 'true'
                || str_contains($class, ' modal ') || str_contains($class, ' pum ') || str_contains($class, 'popup') || str_contains($id, 'popup'),
            'Footer' => $tag === 'footer' || $role === 'contentinfo' || str_contains($class, 'footer') || str_contains($id, 'footer'),
            'Header' => $tag === 'header' || $role === 'banner',
        };
    }

    /** The named fields of one form, in page order, one entry per name */
    private static function fields(\DOMXPath $xpath, \DOMElement $form): array
    {
        $out = [];
        foreach ($xpath->query('.//input | .//textarea | .//select', $form) as $el) {
            $name = trim($el->getAttribute('name'));
            $type = $el->nodeName === 'input' ? strtolower($el->getAttribute('type') ?: 'text') : $el->nodeName;
            if ($name === '' || isset($out[$name]) || in_array($type, self::SKIP_TYPES, true)) {
                continue;
            }
            $style = strtolower(str_replace(' ', '', $el->getAttribute('style')));
            $out[$name] = [
                'name' => $name,
                'type' => $type,
                'label' => self::labelFor($xpath, $el),
                'hidden' => $type === 'hidden' || str_contains($style, 'display:none') || str_contains($style, 'visibility:hidden'),
                'required' => $el->hasAttribute('required'),
            ];
        }

        return array_values(array_slice($out, 0, 40));
    }

    private static function labelFor(\DOMXPath $xpath, \DOMElement $el): ?string
    {
        $text = null;
        if ($id = $el->getAttribute('id')) {
            $label = $xpath->query('//label[@for="' . str_replace('"', '', $id) . '"]')->item(0);
            $text = $label?->textContent;
        }
        if (! $text) {
            for ($parent = $el->parentNode; $parent instanceof \DOMElement; $parent = $parent->parentNode) {
                if ($parent->nodeName === 'label') {
                    $text = $parent->textContent;
                    break;
                }
                if ($parent->nodeName === 'form') {
                    break;
                }
            }
        }
        $text = $text ?: ($el->getAttribute('placeholder') ?: $el->getAttribute('aria-label'));
        $text = trim(preg_replace('/\s+/', ' ', (string) $text), " *:\u{00A0}");

        return $text !== '' ? mb_substr($text, 0, 80) : null;
    }

    /**
     * A field list for one form: field name → what it saves as. Name, phone and email go to one field each (a
     * "full" international phone number wins over the visible one); spam traps, tokens and tracking are left out.
     *
     * @return array<string, string>
     */
    public static function suggest(array $fields): array
    {
        $guesses = [];
        foreach ($fields as $f) {
            if (preg_match(self::SKIP_NAMES, $f['name'])) {
                continue;
            }
            $guess = self::guess($f);
            if ($guess === null) {
                continue;
            }
            $guesses[] = [$f['name'], $guess, self::rank($f, $guess)];
        }

        $out = [];
        $taken = [];
        // Best candidate first for the one-per-form targets, page order otherwise
        usort($guesses, fn ($a, $b) => $b[2] <=> $a[2]);
        foreach ($guesses as [$name, $as]) {
            if (in_array($as, ['name', 'first_name', 'last_name', 'phone', 'email', 'service', 'message'], true)) {
                if (isset($taken[$as])) {
                    continue;
                }
                $taken[$as] = true;
            }
            $out[$name] = $as;
        }
        // Keep the page's order
        $order = array_flip(array_column($fields, 'name'));
        uksort($out, fn ($a, $b) => $order[$a] <=> $order[$b]);

        return $out;
    }

    private static function guess(array $f): ?string
    {
        $n = strtolower($f['name'] . ' ' . ($f['label'] ?? ''));
        $key = strtolower(preg_replace('/[^a-z]/i', '', $f['name']));

        $target = match (true) {
            $f['type'] === 'email' || str_contains($n, 'email') || str_contains($n, 'e-mail') => 'email',
            $f['type'] === 'tel' || (bool) preg_match('/phone|mobile|whatsapp|\btel\b|contact.?number|cell/', $n) => 'phone',
            (bool) preg_match('/^(first|fname|firstname|givenname)/', $key) || str_contains($n, 'first name') => 'first_name',
            (bool) preg_match('/^(last|lname|lastname|surname|familyname)/', $key) || str_contains($n, 'last name') => 'last_name',
            (bool) preg_match('/name/', $key) && ! preg_match('/company|business|user|file|domain|site/', $key) => 'name',
            (bool) preg_match('/message|comment|note|enquiry|inquiry|details|requirement|description/', $n) || $f['type'] === 'textarea' => 'message',
            (bool) preg_match('/service|interest|treatment|product|package/', $n) => 'service',
            default => null,
        };

        // Hidden fields only count when they carry the phone the page works out itself (e.g. with a country code)
        if ($f['hidden']) {
            return $target === 'phone' && preg_match('/full|intl|international|e164|complete/', strtolower($f['name'])) ? 'phone' : null;
        }
        if ($target === null && in_array($f['type'], ['checkbox', 'radio'], true) && preg_match('/consent|agree|terms|privacy|gdpr|newsletter/', $n)) {
            return null;
        }

        return $target ?? 'extra';
    }

    /** Higher wins when two fields of a form would save as the same thing */
    private static function rank(array $f, string $as): int
    {
        $name = strtolower($f['name']);

        return match ($as) {
            'phone' => preg_match('/full|intl|international|e164|complete/', $name) ? 3 : ($f['type'] === 'tel' ? 2 : 1),
            'email' => $f['type'] === 'email' ? 2 : 1,
            'name' => preg_match('/full|your/', $name) ? 2 : 1,
            default => $f['required'] ? 1 : 0,
        };
    }

    /** @return array{0: string, 1: string} final URL and HTML */
    private static function fetch(string $url): array
    {
        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            [$host, $port, $ip] = self::safeTarget($url);
            try {
                $response = Http::withoutRedirecting()
                    ->timeout(12)->connectTimeout(6)
                    ->withHeaders(['User-Agent' => 'Mozilla/5.0 (compatible; LeadDashboardCheck/1.0)', 'Accept' => 'text/html,application/xhtml+xml'])
                    // Connect to the address that was checked, not whatever the name resolves to a moment later
                    ->withOptions(['curl' => [CURLOPT_RESOLVE => [$host . ':' . $port . ':' . $ip]]])
                    ->get($url);
            } catch (\Throwable) {
                throw new \RuntimeException('The page did not answer. Check the address and that the site is up.');
            }

            if ($response->redirect()) {
                $location = $response->header('Location');
                if (! $location) {
                    break;
                }
                $url = self::absolute($url, $location);
                continue;
            }
            if (! $response->successful()) {
                throw new \RuntimeException('The page answered with an error (HTTP ' . $response->status() . ').');
            }
            $body = $response->body();
            if (! str_contains(strtolower(substr($body, 0, 5000)), '<') || ! preg_match('/html|xml|^$/i', (string) $response->header('Content-Type'))) {
                throw new \RuntimeException('That address is not a web page.');
            }

            return [$url, substr($body, 0, self::MAX_BYTES)];
        }

        throw new \RuntimeException('The page redirects too many times.');
    }

    /** @return array{0: string, 1: int, 2: string} host, port and a public IP address of it */
    private static function safeTarget(string $url): array
    {
        $parts = parse_url($url);
        $scheme = strtolower($parts['scheme'] ?? '');
        $host = strtolower(trim($parts['host'] ?? '', '[]'));
        if (! in_array($scheme, ['http', 'https'], true) || $host === '' || isset($parts['user'])) {
            throw new \RuntimeException('Enter the landing page address, like https://offer.example.com/page.');
        }
        $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
        if (! in_array($port, [80, 443], true)) {
            throw new \RuntimeException('Only normal web addresses can be checked (ports 80 and 443).');
        }

        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : (self::$resolver ? (self::$resolver)($host) : (gethostbynamel($host) ?: []));
        if (! $ips) {
            throw new \RuntimeException('Could not find the site ' . $host . '. Check the address.');
        }
        foreach ($ips as $ip) {
            if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                throw new \RuntimeException('Only public websites can be checked.');
            }
        }

        return [$host, $port, $ips[0]];
    }

    private static function absolute(string $base, string $location): string
    {
        if (preg_match('#^https?://#i', $location)) {
            return $location;
        }
        $p = parse_url($base);
        $root = $p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '');
        if (str_starts_with($location, '//')) {
            return $p['scheme'] . ':' . $location;
        }
        if (str_starts_with($location, '/')) {
            return $root . $location;
        }
        $dir = preg_replace('#/[^/]*$#', '/', $p['path'] ?? '/');

        return $root . $dir . $location;
    }
}
