<?php

namespace Kanboard\Plugin\Footfall\Model;

final class UserAgent
{
    public static function isBot(string $ua): bool
    {
        return $ua === '' || preg_match(
            '/bot|crawl|spider|slurp|headless|lighthouse|pingdom|uptime|monitor|curl|wget|python-requests|httpclient|scrapy|facebookexternalhit|preview/i',
            $ua
        ) === 1;
    }

    public static function device(string $ua): string
    {
        if (preg_match('/ipad|tablet|kindle|silk/i', $ua)
            || (stripos($ua, 'android') !== false && stripos($ua, 'mobile') === false)
        ) {
            return 'tablet';
        }

        return preg_match('/mobile|iphone|ipod|android|windows phone/i', $ua) ? 'phone' : 'desktop';
    }

    public static function os(string $ua): string
    {
        foreach ([
            'iPadOS' => '~\bipad\b~i',
            'iOS' => '~\b(?:iphone|ipod)\b~i',
            'Android' => '~\bandroid\b~i',
            'ChromeOS' => '~\bcros\b~i',
            'Windows' => '~\bwindows\b~i',
            'macOS' => '~\bmac os x\b|\bmacintosh\b~i',
            'Linux' => '~\blinux\b~i',
        ] as $os => $pattern) {
            if (preg_match($pattern, $ua)) {
                return $os;
            }
        }

        return 'Other';
    }

    public static function browser(string $ua): string
    {
        foreach ([
            'Edge' => '~\b(?:edge|edg|edga|edgios)/~i',
            'Opera' => '~\b(?:opera|opr|opios)/~i',
            'Firefox' => '~\b(?:firefox|fxios)/~i',
            'Chrome' => '~\b(?:chrome|chromium|crios)/~i',
            'Safari' => '~\bsafari/~i',
        ] as $browser => $pattern) {
            if (preg_match($pattern, $ua)) {
                return $browser;
            }
        }

        return 'Other';
    }
}
