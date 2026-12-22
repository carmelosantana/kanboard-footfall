<?php

namespace Kanboard\Plugin\Footfall\Model;

/**
 * Pure cleaning of everything a tracker, an Umami client or an app SDK sends. Nothing here touches storage.
 * Privacy is enforced here: only what these functions return can be stored.
 */
final class Normalize
{
    public const PROP_STRING = 1;
    public const PROP_NUMBER = 2;
    public const PROP_BOOLEAN = 3;
    public const PROP_DATE = 4;
    public const PROP_ARRAY = 5;

    /** The largest amount one event may report; larger ones are left out. */
    public const REVENUE_MAX = 1_000_000_000;
    public const PROPS_MAX = 30;
    public const PROP_VALUE_MAX = 500;
    public const PROP_KEY_MAX = 64;
    public const TAG_MAX = 50;
    public const TITLE_MAX = 190;
    public const UTM_MAX = 64;
    public const SELECTOR_MAX = 160;
    public const LABEL_MAX = 40;
    public const UTM_KEYS = ['source', 'medium', 'campaign', 'content', 'term'];
    public const CLICK_IDS = ['gclid', 'gbraid', 'wbraid', 'fbclid', 'msclkid', 'ttclid', 'li_fat_id', 'twclid', 'dclid', 'yclid'];
    public const CHANNELS = ['Direct', 'Organic search', 'Paid search', 'Paid social', 'Paid other', 'Social', 'AI assistants', 'Email', 'Referral', 'Campaign'];

    private const AI = '~(?:^|\.)(?:chatgpt\.com|openai\.com|perplexity\.ai|claude\.ai|gemini\.google\.com|bard\.google\.com|copilot\.microsoft\.com|you\.com|poe\.com|deepseek\.com|meta\.ai|grok\.com|phind\.com|mistral\.ai|kagi\.com/assistant)$~';
    private const SEARCH = '~(?:^|\.)(?:google\.[a-z.]{2,6}|bing\.com|duckduckgo\.com|yahoo\.[a-z.]{2,6}|yandex\.[a-z.]{2,6}|baidu\.com|ecosia\.org|search\.brave\.com|startpage\.com|kagi\.com|qwant\.com|naver\.com|seznam\.cz)$~';
    private const SOCIAL = '~(?:^|\.)(?:facebook\.com|fb\.me|instagram\.com|t\.co|twitter\.com|x\.com|linkedin\.com|lnkd\.in|reddit\.com|news\.ycombinator\.com|youtube\.com|youtu\.be|tiktok\.com|pinterest\.[a-z.]{2,6}|bsky\.app|threads\.net|mastodon\.social|discord\.com|t\.me|telegram\.org|whatsapp\.com|snapchat\.com|vk\.com|weibo\.com|tumblr\.com|lemmy\.world)$~';
    private const MAIL = '~(?:^|\.)(?:mail\.google\.com|outlook\.live\.com|outlook\.office\.com|mail\.yahoo\.com|mail\.proton\.me|app\.fastmail\.com)$~';
    private const SOCIAL_NAMES = '/\A(?:facebook|fb|instagram|ig|twitter|x|linkedin|reddit|tiktok|youtube|pinterest|bluesky|threads|mastodon|hn|hackernews|discord|telegram|whatsapp)\z/';
    private const SEARCH_NAMES = '/\A(?:google|bing|duckduckgo|ddg|yahoo|yandex|baidu|ecosia|brave|kagi)\z/';

    public static function channel(string $source, string $utmSource, string $utmMedium, bool $paid): string
    {
        $medium = strtolower($utmMedium);
        $named = strtolower($utmSource);
        $isSearch = ($source !== '' && preg_match(self::SEARCH, $source)) || preg_match(self::SEARCH_NAMES, $named);
        $isSocial = ($source !== '' && preg_match(self::SOCIAL, $source)) || preg_match(self::SOCIAL_NAMES, $named);
        if ($paid || preg_match('/\A(?:cpc|ppc|cpm|paid|paidsearch|paid_search|paid-search|paidsocial|paid_social|paid-social|display|retargeting|affiliate)\z/', $medium)) {
            return match (true) {
                (bool) $isSearch && !str_contains($medium, 'social') => 'Paid search',
                (bool) $isSocial || str_contains($medium, 'social') => 'Paid social',
                default => 'Paid other',
            };
        }
        if (preg_match('/\A(?:e-?mail|newsletter)\z/', $medium) || ($source !== '' && preg_match(self::MAIL, $source))) {
            return 'Email';
        }
        if ($source !== '' && preg_match(self::AI, $source)) {
            return 'AI assistants';
        }
        if ($medium === 'social' || $isSocial) {
            return 'Social';
        }
        if ($isSearch || $medium === 'organic') {
            return 'Organic search';
        }
        if ($utmSource !== '' || $medium !== '') {
            return 'Campaign';
        }
        return $source === '' ? 'Direct' : 'Referral';
    }

    /** Path, the five UTM values and whether an ad click id was present. Everything else in the URL is dropped. */
    public static function url(string $url): array
    {
        $empty = ['path' => '', 'utm' => array_fill_keys(self::UTM_KEYS, ''), 'paid' => false];
        $url = self::stripControl($url);
        if ($url === '') {
            return $empty;
        }
        if (str_starts_with($url, '/') && !str_starts_with($url, '//')) {
            $parts = parse_url('https://placeholder.invalid'.$url);
        } else {
            $parts = parse_url($url);
            $scheme = strtolower($parts['scheme'] ?? '');
            if ($scheme !== 'http' && $scheme !== 'https' && $scheme !== 'app') {
                return $empty;
            }
        }
        if ($parts === false) {
            return $empty;
        }

        $path = self::path($parts['path'] ?? '/');
        parse_str($parts['query'] ?? '', $query);
        $utm = [];
        foreach (self::UTM_KEYS as $key) {
            $value = $query['utm_'.$key] ?? '';
            $utm[$key] = is_string($value) ? self::utmValue($value) : '';
        }
        $paid = false;
        foreach (self::CLICK_IDS as $id) {
            $paid = $paid || (isset($query[$id]) && $query[$id] !== '');
        }

        return ['path' => $path, 'utm' => $utm, 'paid' => $paid];
    }

    public static function path(string $path): string
    {
        $path = self::stripControl(substr($path, 0, strcspn($path, '?#')));
        if (!str_starts_with($path, '/')) {
            $path = '/'.$path;
        }
        return rtrim(mb_strcut($path, 0, Limits::PATH_MAX, 'UTF-8'), ' ');
    }

    public static function utmValue(string $value): string
    {
        $value = trim((string) preg_replace('/\s+/u', ' ', self::stripControl($value)));
        $value = (string) preg_replace('/[^\p{L}\p{N} ._:+\/@-]/u', '', $value);
        return trim(mb_substr($value, 0, self::UTM_MAX, 'UTF-8'));
    }

    public static function referrerHost(string $referrer, string $domain): string
    {
        $referrer = trim($referrer);
        if ($referrer === '' || str_starts_with($referrer, '/')) {
            return '';
        }
        $host = str_contains($referrer, '//')
            ? (string) parse_url($referrer, PHP_URL_HOST)
            : $referrer;
        $host = strtolower($host);
        if (str_starts_with($host, 'www.')) {
            $host = substr($host, 4);
        }
        return $host !== $domain && Sites::isValidHost($host) ? $host : '';
    }

    public static function screenWidth(string $screen): int
    {
        return preg_match('/\A(\d{2,5})x\d{2,5}\z/', $screen, $match) ? (int) $match[1] : 0;
    }

    public static function screenBand(int $width): string
    {
        return match (true) {
            $width <= 0 || $width > 20000 => '',
            $width < 768 => '<768',
            $width < 1024 => '768-1023',
            $width < 1440 => '1024-1439',
            default => '1440+',
        };
    }

    public static function language(string $language): string
    {
        return preg_match('/\A([a-z]{2,3})(?:[-_][a-z0-9]{1,8})*\z/i', trim($language), $match) ? strtolower($match[1]) : '';
    }

    public static function tag(string $tag): string
    {
        return trim(mb_substr(trim(self::stripControl($tag)), 0, self::TAG_MAX, 'UTF-8'));
    }

    public static function title(string $title): string
    {
        $title = trim((string) preg_replace('/\s+/u', ' ', self::stripControl($title)));
        return trim(mb_substr($title, 0, self::TITLE_MAX, 'UTF-8'));
    }

    /** Footfall's event-name charset. A name is cleaned to fit instead of dropping the whole hit. */
    public static function eventName(string $name): string
    {
        $name = mb_check_encoding($name, 'UTF-8') ? $name : '';
        $name = (string) preg_replace('/[^A-Za-z0-9 ._:-]+/', ' ', $name);
        $name = (string) preg_replace('/ {2,}/', ' ', $name);
        $name = (string) preg_replace('/\A[^A-Za-z0-9]+/', '', $name);
        $name = substr($name, 0, Limits::NAME_MAX);
        return rtrim($name, ' ');
    }

    /**
     * Umami's event_data rules: nested objects flatten to dotted keys, at most 30 pairs, strings and arrays cut to
     * 500 characters, numbers rounded to four decimals. Each pair is [key, type, text value, number or null].
     */
    public static function props(mixed $data): array
    {
        if ($data instanceof \stdClass) {
            $data = json_decode((string) json_encode($data), true);
        }
        if (!is_array($data) || array_is_list($data)) {
            return [];
        }
        $out = [];
        self::flatten($data, '', $out, 0);
        return array_slice($out, 0, self::PROPS_MAX);
    }

    private static function flatten(array $data, string $prefix, array &$out, int $depth): void
    {
        foreach ($data as $key => $value) {
            if (count($out) >= self::PROPS_MAX) {
                return;
            }
            $key = trim((string) preg_replace('/[^A-Za-z0-9._:-]+/', '_', self::stripControl((string) $key)), '_');
            if ($key === '') {
                continue;
            }
            $key = substr($prefix.$key, 0, self::PROP_KEY_MAX);
            if (is_array($value) && !array_is_list($value)) {
                if ($depth < 3) {
                    self::flatten($value, $key.'.', $out, $depth + 1);
                }
                continue;
            }
            $pair = match (true) {
                is_bool($value) => [$key, self::PROP_BOOLEAN, $value ? 'true' : 'false', null],
                is_int($value), is_float($value) => is_finite((float) $value) && ($key !== 'revenue' || abs($value) <= self::REVENUE_MAX)
                    ? [$key, self::PROP_NUMBER, self::number((float) $value), round((float) $value, 4)]
                    : null,
                is_string($value) => self::stringProp($key, $value),
                is_array($value) => self::arrayProp($key, $value),
                default => null,
            };
            if ($pair !== null) {
                $out[] = $pair;
            }
        }
    }

    private static function stringProp(string $key, string $value): ?array
    {
        $value = mb_substr(self::stripControl($value), 0, self::PROP_VALUE_MAX, 'UTF-8');
        $type = preg_match('/\A\d{4}-\d{2}-\d{2}(?:[T ]\d{2}:\d{2}(?::\d{2}(?:\.\d+)?)?(?:Z|[+-]\d{2}:?\d{2})?)?\z/', $value)
            ? self::PROP_DATE
            : self::PROP_STRING;
        return [$key, $type, $value, null];
    }

    private static function arrayProp(string $key, array $value): ?array
    {
        $json = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return is_string($json) && mb_strlen($json, 'UTF-8') <= self::PROP_VALUE_MAX && !str_contains($json, '\u0000')
            ? [$key, self::PROP_ARRAY, $json, null]
            : null;
    }

    private static function number(float $value): string
    {
        $text = rtrim(rtrim(number_format(round($value, 4), 4, '.', ''), '0'), '.');
        return $text === '-0' ? '0' : $text;
    }

    /**
     * One rule per line: an exact path, a prefix ending in "/*" ("/admin" also covers "/admin/…"), or a two-letter
     * country code. Anything else is dropped.
     */
    public static function excludeRules(string $text): array
    {
        $rules = [];
        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            $line = trim($line);
            if ($line !== '' && str_starts_with($line, '/')) {
                $rules[] = mb_strcut($line, 0, Limits::PATH_MAX, 'UTF-8');
            } elseif (preg_match('/\A[A-Za-z]{2}\z/', $line) === 1) {
                $rules[] = strtoupper($line);
            }
        }
        return array_slice(array_values(array_unique($rules)), 0, 50);
    }

    public static function excludedCountry(string $country, array $rules): bool
    {
        return $country !== '' && in_array($country, $rules, true);
    }

    public static function excluded(string $path, array $rules): bool
    {
        foreach ($rules as $rule) {
            if (!str_starts_with($rule, '/')) {
                continue;
            }
            if (str_ends_with($rule, '/*')) {
                $prefix = substr($rule, 0, -1);
                if (str_starts_with($path, $prefix) && strlen($path) > strlen($prefix)) {
                    return true;
                }
            } elseif ($path === $rule || str_starts_with($path, rtrim($rule, '/').'/')) {
                return true;
            }
        }
        return false;
    }

    /** A CSS selector made of tags, classes, ids, attributes and nth-of-type. Long digit runs are masked. */
    public static function selector(string $selector): string
    {
        $selector = trim($selector);
        if ($selector === '' || preg_match('/[^A-Za-z0-9 _#.:\[\]="\'>()+~*,-]/', $selector)) {
            return '';
        }
        $selector = (string) preg_replace('/\d{5,}/', '#', $selector);
        return substr($selector, 0, self::SELECTOR_MAX);
    }

    /** Visible text of a clicked control, without email addresses or long numbers. */
    public static function label(string $label): string
    {
        $label = self::stripControl($label);
        $label = (string) preg_replace('/[^\s@]+@[^\s@]+\.[^\s@]+/u', '', $label);
        $label = (string) preg_replace('/\d{4,}/', '#', $label);
        $label = trim((string) preg_replace('/\s+/u', ' ', $label));
        return trim(mb_substr($label, 0, self::LABEL_MAX, 'UTF-8'));
    }

    public static function stripControl(string $value): string
    {
        if (!mb_check_encoding($value, 'UTF-8')) {
            return '';
        }
        return (string) preg_replace('/[\p{Cc}\p{Cf}]/u', '', $value);
    }
}
