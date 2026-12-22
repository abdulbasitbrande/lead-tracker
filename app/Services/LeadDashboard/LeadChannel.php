<?php

namespace App\Services\LeadDashboard;

use Illuminate\Support\Str;

/**
 * Where a landing page lead came from, in plain words (Google Ads, Meta Ads, Organic search, Direct…), worked out
 * from its ad click IDs, UTM tags and referrer. Click IDs are added by the ad platforms themselves (Google Ads
 * auto-tagging adds gclid), so ad clicks are recognised even when the ad's link has no UTM tags.
 */
class LeadChannel
{
    /** Every channel, with its badge colours (Tailwind classes, also listed in layouts/lead-portal for the build) */
    public const COLOURS = [
        'Google Ads' => 'bg-amber-50 text-amber-700 border-amber-200',
        'Meta Ads' => 'bg-amber-50 text-amber-700 border-amber-200',
        'Microsoft Ads' => 'bg-amber-50 text-amber-700 border-amber-200',
        'TikTok Ads' => 'bg-amber-50 text-amber-700 border-amber-200',
        'LinkedIn Ads' => 'bg-amber-50 text-amber-700 border-amber-200',
        'Snapchat Ads' => 'bg-amber-50 text-amber-700 border-amber-200',
        'X Ads' => 'bg-amber-50 text-amber-700 border-amber-200',
        'Other paid' => 'bg-amber-50 text-amber-700 border-amber-200',
        'Facebook / Instagram' => 'bg-sky-50 text-sky-700 border-sky-200',
        'Organic search' => 'bg-emerald-50 text-emerald-700 border-emerald-200',
        'Organic social' => 'bg-sky-50 text-sky-700 border-sky-200',
        'Email' => 'bg-violet-50 text-violet-700 border-violet-200',
        'Referral' => 'bg-slate-50 text-slate-700 border-slate-200',
        'Other campaign' => 'bg-slate-50 text-slate-700 border-slate-200',
        'Direct' => 'bg-gray-50 text-gray-600 border-gray-200',
    ];

    /** What each channel means, for the lead page */
    public const HELP = [
        'Direct' => 'No ad click ID, no UTM tags and no referring website: typed in, a bookmark, a WhatsApp or app link, or an ad whose link has no tracking.',
        'Facebook / Instagram' => 'Came from Facebook or Instagram (fbclid). Without UTM tags it cannot be told whether it was an ad or a post.',
        'Other campaign' => 'Has UTM tags that do not say which platform or whether it was paid.',
    ];

    private const PAID_MEDIUMS = ['cpc', 'ppc', 'paid', 'paidsearch', 'paidsocial', 'cpm', 'cpa', 'cpv', 'display', 'ads', 'ad', 'sem', 'retargeting', 'remarketing', 'paidmedia', 'sponsored', 'pmax', 'video'];

    private const PLATFORMS = [
        'Google Ads' => ['google', 'adwords', 'googleads', 'gads', 'youtube', 'yt'],
        'Meta Ads' => ['facebook', 'fb', 'instagram', 'ig', 'meta', 'messenger', 'audiencenetwork'],
        'Microsoft Ads' => ['bing', 'microsoft', 'msn'],
        'TikTok Ads' => ['tiktok'],
        'LinkedIn Ads' => ['linkedin'],
        'Snapchat Ads' => ['snapchat', 'snap'],
        'X Ads' => ['twitter', 'x'],
    ];

    private const SEARCH_HOSTS = ['google.', 'bing.com', 'yahoo.', 'duckduckgo.com', 'yandex.', 'baidu.com', 'ecosia.org', 'search.brave.com', 'naver.com'];

    private const SOCIAL_HOSTS = ['facebook.com', 'fb.com', 'instagram.com', 't.co', 'x.com', 'twitter.com', 'linkedin.com', 'lnkd.in', 'youtube.com', 'tiktok.com', 'pinterest.', 'snapchat.com', 'reddit.com', 'threads.net'];

    private const MAIL_HOSTS = ['mail.google.com', 'outlook.live.com', 'outlook.office.com', 'outlook.office365.com', 'mail.yahoo.com'];

    private const AD_HOSTS = ['googleadservices.com', 'googlesyndication.com', 'doubleclick.net', 'syndicatedsearch.goog'];

    /**
     * @param  array  $lead  utm_source, utm_medium, gclid, fbclid, extra (['click_ids' => …]), referrer, landing_page_url
     */
    public static function detect(array $lead): string
    {
        // Tags may also only be in the landing page address (?utm_source=…&gclid=…)
        parse_str((string) parse_url((string) ($lead['landing_page_url'] ?? ''), PHP_URL_QUERY), $query);
        $extra = is_array($lead['extra'] ?? null) ? $lead['extra'] : (json_decode((string) ($lead['extra'] ?? ''), true) ?: []);
        $get = fn (string $key) => mb_strtolower(trim((string) ($lead[$key] ?? $extra['click_ids'][$key] ?? (is_string($query[$key] ?? null) ? $query[$key] : ''))));

        // 1. Click IDs, added by the ad platforms themselves
        if ($get('gclid') !== '' || $get('gbraid') !== '' || $get('wbraid') !== '' || $get('dclid') !== '') {
            return 'Google Ads';
        }
        foreach (['msclkid' => 'Microsoft Ads', 'ttclid' => 'TikTok Ads', 'li_fat_id' => 'LinkedIn Ads', 'twclid' => 'X Ads', 'sccid' => 'Snapchat Ads'] as $param => $channel) {
            if ($get($param) !== '') {
                return $channel;
            }
        }

        // 2. UTM tags
        $source = preg_replace('/[^a-z0-9]/', '', $get('utm_source'));
        $medium = preg_replace('/[^a-z0-9]/', '', $get('utm_medium'));
        $platform = null;
        foreach (self::PLATFORMS as $channel => $names) {
            if ($source !== '' && (in_array($source, $names, true) || Str::startsWith($source, $names))) {
                $platform = $channel;
                break;
            }
        }
        if ($medium !== '' && (in_array($medium, self::PAID_MEDIUMS, true) || Str::contains($medium, ['paid', 'cpc', 'ppc']))) {
            return $platform ?? 'Other paid';
        }
        if ($get('fbclid') !== '') {
            // Facebook adds fbclid to every outgoing click, ads and posts alike
            return 'Facebook / Instagram';
        }
        if ($source !== '' || $medium !== '') {
            return match (true) {
                Str::contains($medium, ['email', 'newsletter', 'mail']) || Str::contains($source, ['newsletter', 'mailchimp', 'klaviyo']) => 'Email',
                Str::contains($medium, ['social']) || ($medium === '' && in_array($platform, ['Meta Ads', 'TikTok Ads', 'LinkedIn Ads', 'Snapchat Ads', 'X Ads'], true)) => $platform === 'Meta Ads' ? 'Facebook / Instagram' : 'Organic social',
                in_array($medium, ['organic', 'seo'], true) => 'Organic search',
                $medium === 'referral' => 'Referral',
                default => 'Other campaign',
            };
        }

        // 3. The website the visitor came from
        $referrer = self::host($lead['referrer'] ?? null);
        $landing = self::host($lead['landing_page_url'] ?? null);
        if ($referrer && $referrer !== $landing) {
            return match (true) {
                self::matches($referrer, self::AD_HOSTS) => 'Google Ads',
                in_array($referrer, self::MAIL_HOSTS, true) => 'Email',
                self::matches($referrer, self::SEARCH_HOSTS) => 'Organic search',
                self::matches($referrer, ['facebook.com', 'fb.com', 'instagram.com']) => 'Organic social',
                self::matches($referrer, self::SOCIAL_HOSTS) => 'Organic social',
                default => 'Referral',
            };
        }

        return 'Direct';
    }

    /** A short word on where exactly: the campaign, search engine, site or tag */
    public static function detail(?string $channel, array $lead): ?string
    {
        $referrer = self::host($lead['referrer'] ?? null);

        return match ($channel) {
            null, 'Direct' => null,
            'Organic search', 'Organic social', 'Referral', 'Email' => ($lead['utm_source'] ?? null) ?: $referrer,
            default => ($lead['utm_campaign'] ?? null) ?: (($lead['utm_source'] ?? null) ?: $referrer),
        };
    }

    public static function host(?string $url): ?string
    {
        $host = $url ? parse_url($url, PHP_URL_HOST) : null;

        return $host ? preg_replace('/^(www\.|m\.|l\.|lm\.)/', '', mb_strtolower($host)) : null;
    }

    private static function matches(string $host, array $patterns): bool
    {
        foreach ($patterns as $pattern) {
            if (str_ends_with($pattern, '.') ? (str_starts_with($host, $pattern) || str_contains($host, '.' . $pattern)) : ($host === $pattern || str_ends_with($host, '.' . $pattern))) {
                return true;
            }
        }

        return false;
    }
}
