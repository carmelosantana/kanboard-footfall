<?php

namespace Kanboard\Plugin\Footfall\Model;

use Kanboard\Core\Base;
use Throwable;

/**
 * App events: POST /footfall/api/app with the site's App-Key header and up to 25 screens or events. The reply tells
 * an SDK what to do with its queue: 202 (sent), 4xx (drop the batch), 429 (keep it and retry later).
 */
final class AppIngest extends Base
{
    public const TYPES = ['screen', 'event'];
    public const MAX_AGE = 3600;

    /** @return array{int, array} */
    public function handle(string $body, array $server, string $ip, int $now): array
    {
        $site = $this->footfallSites->byAppKey((string) ($server['HTTP_APP_KEY'] ?? ''));
        if ($site === null) {
            return [401, ['message' => 'Unknown app key.']];
        }
        $data = json_decode($body, true);
        $events = is_array($data) ? ($data['events'] ?? null) : null;
        if (!is_array($events) || !array_is_list($events) || $events === [] || count($events) > Limits::BATCH_MAX) {
            return [400, ['message' => 'Send 1 to '.Limits::BATCH_MAX.' events.']];
        }
        $system = is_array($data['system'] ?? null) ? $data['system'] : [];
        $text = static fn (string $key, int $max): string => is_string($system[$key] ?? null) ? mb_substr(trim(Normalize::stripControl($system[$key])), 0, $max) : '';
        $os = $text('os', 16);
        $model = $text('model', 40);
        $version = $text('appVersion', 50);
        $base = [
            'host' => '',
            'referrer' => '',
            'lang' => $text('locale', 35),
            'os' => $os,
            'browser' => '',
            'device' => self::device($model, $os),
            'model' => $model,
            'app_version' => $version,
            'debug' => ($system['debug'] ?? false) === true,
            // The daily visitor hash needs a user agent; this one says only what the app already reported.
            'ua' => 'Footfall-App/'.$version.' ('.$os.' '.$text('osVersion', 16).'; '.$model.')',
        ];

        $results = $this->footfallIngest->batched(function () use ($events, $base, $site, $server, $ip, $now): array {
            $results = [];
            $fits = $this->budget((int) $site['id'], $base['ua'], $ip, count($events), $now);
            $late = count($events) - $fits;
            for ($i = 0; $i < $late; $i++) {
                $results[] = $this->footfallIngest->drop((int) $site['id'], (int) gmdate('Ymd', $now), 'rate');
            }
            $events = array_slice($events, 0, $fits);
            foreach ($events as $event) {
                $hit = self::hit($event, $now);
                try {
                    $results[] = $hit === null ? 'body' : $this->footfallIngest->store($site, $hit + $base, $server, $ip, $now);
                } catch (Throwable) {
                    $results[] = 'error';
                }
            }
            return $results;
        });

        $accepted = count(array_keys($results, 'stored', true));
        if ($accepted === 0 && $results !== [] && count(array_keys($results, 'rate', true)) === count($results)) {
            return [429, ['message' => 'Too many events. Retry later.']];
        }
        return [202, ['accepted' => $accepted, 'rejected' => count($results) - $accepted]];
    }

    /** How many of a batch fit the budgets of the site, the address and the device, counted by arrival. */
    private function budget(int $siteId, string $userAgent, string $ip, int $n, int $now): int
    {
        $rate = $this->footfallRate;
        if ($rate->spent($siteId, 'app', $now, Limits::SITE_PER_MINUTE)) {
            return 0;
        }
        // The app claims its own device, so the address is counted first: a refused address starts no device rows.
        $ingest = $this->footfallIngest;
        $n = $rate->take($siteId, 'sender', $ingest->sender($siteId, $ip, $now), $now, $n, Limits::SENDER_PER_MINUTE);
        $n = $n === 0 ? 0 : $rate->take($siteId, 'device', $ingest->visitor($siteId, $ip, $userAgent, $now), $now, $n, Limits::VISITOR_PER_MINUTE);
        return $n === 0 ? 0 : $rate->take($siteId, 'app', '', $now, $n, Limits::SITE_PER_MINUTE);
    }

    /** One screen or event as Ingest::store() takes it, or null when it is malformed. */
    private static function hit(mixed $event, int $now): ?array
    {
        if (!is_array($event) || !in_array($event['type'] ?? null, self::TYPES, true) || !is_string($event['name'] ?? null) || $event['name'] === '') {
            return null;
        }
        $isEvent = $event['type'] === 'event';
        $screen = $isEvent ? ($event['screen'] ?? '/') : $event['name'];
        if (!is_string($screen)) {
            return null;
        }
        $ts = is_int($event['ts'] ?? null) || is_float($event['ts'] ?? null) ? (int) floor($event['ts'] / 1000) : $now;
        return [
            'path' => '/'.ltrim($screen, '/'),
            'event' => $isEvent,
            'name' => $isEvent ? $event['name'] : '',
            'props' => $isEvent ? Normalize::props($event['props'] ?? null) : [],
            'ts' => max($now - self::MAX_AGE, min($now, $ts)),
        ];
    }

    public static function device(string $model, string $os): string
    {
        $model = strtolower($model);
        $os = strtolower($os);
        if (str_contains($model, 'ipad') || str_contains($os, 'ipados') || str_contains($model, 'tablet')) {
            return 'tablet';
        }
        if (preg_match('/iphone|ipod|pixel|galaxy|sm-|phone/', $model) || in_array($os, ['ios', 'android'], true)) {
            return 'mobile';
        }
        return 'desktop';
    }
}
