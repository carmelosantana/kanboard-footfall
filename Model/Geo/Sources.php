<?php

namespace Kanboard\Plugin\Footfall\Model\Geo;

final class Sources
{
    public const IDS = ['dbip', 'sapics', 'header', 'off'];
    private const DBIP = 'https://download.db-ip.com/free/dbip-country-lite-';
    private const SAPICS = 'https://github.com/sapics/ip-location-db/releases/download/';
    private const ASSET_HOST = 'release-assets.githubusercontent.com';

    public static function options(): array
    {
        return [
            'dbip' => ['label' => t('DB-IP Country Lite'), 'note' => t('Updated monthly. No account required. CC BY 4.0 with credit beside country tables.')],
            'sapics' => ['label' => t('sapics user-country'), 'note' => t('Community database with SHA-256 checksums. Public domain (PDDL).')],
            'header' => ['label' => t('CDN country header only'), 'note' => t('Reads CF-IPCountry or CloudFront-Viewer-Country.')],
            'off' => ['label' => t('Off'), 'note' => t('Turn off country lookup.')],
        ];
    }

    public static function urls(string $source, int $now): array
    {
        if ($source === 'sapics') {
            return [self::SAPICS.'latest/user-country.mmdb'];
        }
        if ($source !== 'dbip') {
            return [];
        }

        $current = gmdate('Y-m', $now);
        $monthStart = gmmktime(0, 0, 0, (int) gmdate('n', $now), 1, (int) gmdate('Y', $now));
        return [
            self::DBIP.$current.'.mmdb.gz',
            self::DBIP.gmdate('Y-m', $monthStart - 1).'.mmdb.gz',
        ];
    }

    public static function checksumUrl(string $source): string
    {
        return $source === 'sapics' ? self::SAPICS.'checksum/user-country.mmdb.sha256' : '';
    }

    public static function gzip(string $source): bool
    {
        return $source === 'dbip';
    }

    public static function attribution(string $source): array
    {
        return $source === 'dbip' ? ['text' => 'IP Geolocation by DB-IP', 'url' => 'https://db-ip.com'] : [];
    }

    public static function allowed(string $url): bool
    {
        if (preg_match('/[\x00-\x20\x7f]/', $url) || str_contains($url, '\\')) {
            return false;
        }
        $parts = parse_url($url);
        if (($parts['scheme'] ?? '') !== 'https'
            || isset($parts['user']) || isset($parts['pass'])
            || ($parts['port'] ?? 443) !== 443) {
            return false;
        }

        $host = $parts['host'] ?? '';
        if ($host === self::ASSET_HOST) {
            return true;
        }
        if (isset($parts['query'])) {
            return false;
        }

        $path = $parts['path'] ?? '';
        return match ($host) {
            'download.db-ip.com' => preg_match('~\A/free/dbip-country-lite-[0-9]{4}-[0-9]{2}\.mmdb\.gz\z~', $path) === 1,
            'github.com' => preg_match('~\A/sapics/ip-location-db/releases/download/(latest|checksum)/user-country\.mmdb(\.sha256)?\z~', $path) === 1,
            default => false,
        };
    }

    public static function redirectAllowed(string $from, string $to): bool
    {
        return self::allowed($from) && self::allowed($to)
            && parse_url($from, PHP_URL_HOST) === 'github.com'
            && parse_url($to, PHP_URL_HOST) === self::ASSET_HOST;
    }
}
