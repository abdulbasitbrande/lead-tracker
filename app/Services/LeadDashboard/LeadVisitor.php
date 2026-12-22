<?php

namespace App\Services\LeadDashboard;

use App\Models\LeadDashboardLead;
use Carbon\Carbon;
use Illuminate\Support\Str;

/**
 * What the lead script saw of the visitor before they sent the form: the first page and when, how many visits, the
 * pages they opened (pages with the script only), the time on the form's page, and their screen, language and time
 * zone. Kept in the lead's extra data under "visit". Device, browser and system come from the user agent, so older
 * leads show those too.
 */
class LeadVisitor
{
    public const MAX_PAGES = 15;

    /** The script's "_visit" field (JSON), checked and trimmed; null when there is nothing usable */
    public static function clean(mixed $raw): ?array
    {
        $data = is_string($raw) ? json_decode(Str::limit($raw, 20000, ''), true) : $raw;
        if (! is_array($data)) {
            return null;
        }

        $time = function ($ms) {
            if (! is_numeric($ms) || $ms <= 0) {
                return null;
            }
            $at = Carbon::createFromTimestampMs((int) $ms);
            // A visitor's clock can be off; anything in the future or before 2020 is not believed
            return $at->isFuture() || $at->year < 2020 ? null : $at->toIso8601String();
        };
        $url = fn ($v) => is_string($v) && preg_match('#^https?://#i', $v) ? Str::limit(trim($v), 500, '') : null;
        $text = fn ($v, int $max) => is_scalar($v) && trim((string) $v) !== '' ? Str::limit(trim(strip_tags((string) $v)), $max, '') : null;

        $pages = [];
        foreach (array_slice(is_array($data['pages'] ?? null) ? $data['pages'] : [], -self::MAX_PAGES) as $page) {
            if (is_array($page) && ($u = $url($page['url'] ?? null))) {
                $pages[] = array_filter(['url' => $u, 'title' => $text($page['title'] ?? null, 150), 'at' => $time($page['at'] ?? null)]);
            }
        }

        $visit = array_filter([
            'first_seen' => $time($data['first_seen'] ?? null),
            'first_page' => $url($data['first_page'] ?? null),
            'visits' => is_numeric($data['visits'] ?? null) ? max(1, min(999, (int) $data['visits'])) : null,
            'pages' => $pages,
            'on_page' => is_numeric($data['on_page'] ?? null) ? max(0, min(86400, (int) $data['on_page'])) : null,
            'screen' => is_string($data['screen'] ?? null) && preg_match('/^\d{2,5}x\d{2,5}$/', $data['screen']) ? $data['screen'] : null,
            'language' => is_string($data['language'] ?? null) && preg_match('/^[A-Za-z]{2,3}(-[A-Za-z0-9]{2,8})*$/', $data['language']) ? $data['language'] : null,
            'timezone' => is_string($data['timezone'] ?? null) && preg_match('#^[A-Za-z_]+(/[A-Za-z0-9_+\-]+)*$#', $data['timezone']) ? Str::limit($data['timezone'], 60, '') : null,
        ], fn ($v) => $v !== null && $v !== []);

        return $visit ?: null;
    }

    /** Mobile / Tablet / Desktop, the browser and the system, from a user agent */
    public static function device(?string $agent): array
    {
        $ua = (string) $agent;
        if ($ua === '') {
            return ['device' => null, 'browser' => null, 'os' => null];
        }

        $device = match (true) {
            (bool) preg_match('/iPad|Tablet|PlayBook|Silk|Android(?!.*Mobile)/i', $ua) => 'Tablet',
            (bool) preg_match('/Mobi|iPhone|iPod|Android.*Mobile|Windows Phone/i', $ua) => 'Mobile',
            (bool) preg_match('/bot|crawl|spider|curl|wget|python|headless/i', $ua) => 'Bot',
            default => 'Desktop',
        };
        $browser = match (true) {
            (bool) preg_match('/Edg(e|A|iOS)?\//', $ua) => 'Edge',
            (bool) preg_match('/OPR\/|Opera/', $ua) => 'Opera',
            (bool) preg_match('/SamsungBrowser/', $ua) => 'Samsung Internet',
            (bool) preg_match('/FBAN|FBAV|FB_IAB/', $ua) => 'Facebook app',
            (bool) preg_match('/Instagram/', $ua) => 'Instagram app',
            (bool) preg_match('/Firefox|FxiOS/', $ua) => 'Firefox',
            (bool) preg_match('/Chrome|CriOS/', $ua) => 'Chrome',
            (bool) preg_match('/Safari/', $ua) => 'Safari',
            default => null,
        };
        $os = match (true) {
            (bool) preg_match('/iPhone|iPad|iPod/', $ua) => 'iOS',
            (bool) preg_match('/Android/', $ua) => 'Android',
            (bool) preg_match('/Windows/', $ua) => 'Windows',
            (bool) preg_match('/Mac OS X|Macintosh/', $ua) => 'macOS',
            (bool) preg_match('/CrOS/', $ua) => 'ChromeOS',
            (bool) preg_match('/Linux/', $ua) => 'Linux',
            default => null,
        };

        return compact('device', 'browser', 'os');
    }

    /** Everything known about the visitor, ready to show; pages oldest first, the form's page marked */
    public static function describe(LeadDashboardLead $lead): array
    {
        $visit = is_array($lead->extra['visit'] ?? null) ? $lead->extra['visit'] : [];
        $views = collect($visit['pages'] ?? [])->map(fn ($p) => [
            'url' => self::withoutIndexFile($p['url']),
            'key' => self::pageKey($p['url']),
            'title' => $p['title'] ?? null,
            'at' => isset($p['at']) ? Carbon::parse($p['at'])->timezone(config('app.timezone')) : null,
        ])->values();

        // One line per page opened, in order. The same page opened again straight after (a reload, or /index.html
        // and / of the same page) is one line with each time; opened again later, it gets its own line, marked
        $pages = [];
        $seen = [];
        foreach ($views as $view) {
            $last = array_key_last($pages);
            if ($last !== null && $pages[$last]['key'] === $view['key']) {
                $pages[$last]['times'][] = $view['at'];
                $pages[$last]['title'] = $view['title'] ?: $pages[$last]['title'];
                $seen[$view['key']]++;

                continue;
            }
            $seen[$view['key']] = ($seen[$view['key']] ?? 0) + 1;
            $pages[] = [
                'url' => $view['url'],
                'key' => $view['key'],
                'path' => self::path($view['url']),
                'title' => $view['title'],
                'at' => $view['at'],
                'times' => [$view['at']],
                // 2 for the second time this page shows up in the list (counting every time it was opened)
                'nth' => $seen[$view['key']],
            ];
        }
        $pages = collect($pages)->map(fn ($p) => [...$p, 'times' => array_values(array_filter($p['times']))]);
        $firstSeen = isset($visit['first_seen']) ? Carbon::parse($visit['first_seen'])->timezone(config('app.timezone')) : null;
        $sent = $lead->created_at;

        return [
            'tracked' => $visit !== [],
            ...self::device($lead->user_agent),
            'pages' => $pages,
            // "6 page views of 2 pages, over 2 days"
            'views' => $views->count(),
            'unique_pages' => $views->pluck('key')->unique()->count(),
            'days' => $views->pluck('at')->filter()->map(fn ($at) => $at->toDateString())->unique()->count(),
            // The page before the form's own page, when they opened more than one
            'previous' => $pages->count() > 1 ? $pages[$pages->count() - 2] : null,
            'form_page' => $lead->landing_page_url,
            'first_page' => $visit['first_page'] ?? ($pages->first()['url'] ?? null),
            'first_seen' => $firstSeen,
            'visits' => $visit['visits'] ?? null,
            'on_page' => $visit['on_page'] ?? null,
            // From the first visit to sending the form
            'took' => $firstSeen && $sent && $firstSeen->lt($sent) ? $firstSeen->diffForHumans($sent, ['syntax' => Carbon::DIFF_ABSOLUTE, 'parts' => 2]) : null,
            'screen' => $visit['screen'] ?? null,
            'language' => $visit['language'] ?? null,
            'timezone' => $visit['timezone'] ?? null,
            'referrer' => $lead->referrer,
        ];
    }

    /** Short one-line summary for the sheet: "Mobile · 3 pages" */
    public static function summary(LeadDashboardLead $lead): ?string
    {
        $device = self::device($lead->user_agent)['device'];
        // Different pages (the same page opened again is counted once)
        $pages = collect($lead->extra['visit']['pages'] ?? [])->map(fn ($p) => self::pageKey((string) ($p['url'] ?? '')))->unique()->count();

        return collect([$device, $pages ? $pages . ' ' . Str::plural('page', $pages) : null])->filter()->implode(' · ') ?: null;
    }

    /** The same page whatever the address: no www, no query, no index.html, no trailing slash */
    public static function pageKey(string $url): string
    {
        $parts = parse_url($url) ?: [];
        $path = preg_replace('#/index\.(html?|php)$#i', '/', $parts['path'] ?? '/');

        return mb_strtolower(preg_replace('/^www\./i', '', $parts['host'] ?? '')) . rtrim((string) $path, '/');
    }

    /** "https://site.ae/lp/seo/index.html?x=1" → "https://site.ae/lp/seo/?x=1" */
    public static function withoutIndexFile(string $url): string
    {
        return preg_replace('#/index\.(html?|php)(?=$|[?\#])#i', '/', $url);
    }

    /** "convertly.ae/lp/google-ads/" from a full link */
    public static function path(?string $url): ?string
    {
        if (! $url) {
            return null;
        }
        $parts = parse_url($url);

        return Str::limit(preg_replace('/^www\./', '', $parts['host'] ?? '') . ($parts['path'] ?? '/'), 80);
    }
}
