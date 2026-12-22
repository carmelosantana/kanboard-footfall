<?php

namespace Kanboard\Plugin\Footfall\Model;

use Kanboard\Core\Base;
use Throwable;

/**
 * Umami's HTTP contract on top of Footfall: /api/send and /api/batch for ingest, the recorder stub, and the read
 * API (delegated to UmamiApi). Every reply is an array of status, headers and body so the controller stays thin.
 */
final class Umami extends Base
{
    private const CORS = [
        'Access-Control-Allow-Origin' => '*',
        'Access-Control-Allow-Methods' => 'GET, POST, OPTIONS',
        'Access-Control-Allow-Headers' => 'Content-Type, Authorization, x-umami-website-id, x-umami-hostname, x-umami-cache, x-umami-share-token, x-umami-api-key, App-Key',
        'Access-Control-Max-Age' => '86400',
    ];

    public function handle(string $method, string $path, array $query, string $body, array $server, string $ip, int $now): array
    {
        if ($method === 'OPTIONS') {
            return $this->reply(204, null);
        }
        if ($path === '/api/app') {
            if ($method !== 'POST') {
                return $this->reply(405, ['message' => 'Method not allowed.']);
            }
            if (strlen($body) > Limits::COMPAT_BODY_MAX) {
                return $this->reply(413, ['message' => 'Request too large.']);
            }
            [$status, $data] = $this->footfallApp->handle($body, $server, $ip, $now);
            return $this->reply($status, $data);
        }
        if ($path === '/api/replay' || $path === '/api/replay/start' || $path === '/api/replay/stop') {
            if ($method !== 'POST') {
                return $this->reply(405, ['message' => 'Method not allowed.']);
            }
            if (strlen($body) > Replay::BODY_MAX) {
                return $this->reply(413, ['message' => 'Request too large.']);
            }
            [$status, $data] = match ($path) {
                '/api/replay/start' => $this->footfallReplay->start($body, $server, $ip, $now),
                '/api/replay/stop' => $this->footfallReplay->stop($body, $server),
                default => $this->footfallReplay->chunk($body, $server, $now),
            };
            return $this->reply($status, $data);
        }
        if ($path === '/api/send' || $path === '/api/batch' || $path === '/api/record') {
            if ($method !== 'POST') {
                return $this->reply(405, ['message' => 'Method not allowed.']);
            }
            if (strlen($body) > Limits::COMPAT_BODY_MAX) {
                return $this->reply(413, ['message' => 'Request too large.']);
            }
            return match ($path) {
                '/api/send' => $this->send($body, $server, $ip, $now),
                '/api/batch' => $this->batch($body, $server, $ip, $now),
                // Umami's recorder has no consent hook. Footfall's own replay needs footfall.replay.start().
                default => $this->reply(403, ['message' => 'Recording is not supported. Use Footfall replay.']),
            };
        }
        if ($method === 'GET' && $path === '/api/heat') {
            [$status, $data] = $this->footfallHeat->overlay(is_string($query['token'] ?? null) ? $query['token'] : '', $now);
            return $this->reply($status, $data);
        }
        if ($method === 'GET' && preg_match('~\A/api/websites/[0-9a-fA-F-]{36}/recorder\z~', $path)) {
            return $this->reply(200, ['enabled' => false]);
        }
        if ($method === 'GET' && (str_starts_with($path, '/api/websites') || str_starts_with($path, '/api/realtime/') || $path === '/api/me')) {
            [$status, $data] = $this->footfallUmamiApi->get($path, $query, $server, $now);
            return $this->reply($status, $data);
        }

        return $this->reply(404, ['message' => 'Not found.']);
    }

    private function send(string $body, array $server, string $ip, int $now): array
    {
        $data = json_decode($body, true);
        if (!is_array($data) || array_is_list($data)) {
            return $this->reply(400, ['message' => 'Bad request.']);
        }
        $sites = [];
        [$status, $reply] = $this->one($data, $server, $ip, $now, $sites);
        return $this->reply($status, $reply);
    }

    private function batch(string $body, array $server, string $ip, int $now): array
    {
        $items = json_decode($body, true);
        if (!is_array($items) || !array_is_list($items) || count($items) > 100) {
            return $this->reply(400, ['message' => 'Bad request.']);
        }
        [$details, $cache] = $this->footfallIngest->batched(function () use ($items, $server, $ip, $now): array {
            $details = [];
            $sites = [];
            $cache = null;
            foreach ($items as $index => $item) {
                [$status, $reply] = is_array($item) && !array_is_list($item)
                    ? $this->one($item, $server, $ip, $now, $sites)
                    : [400, ['message' => 'Bad request.']];
                if ($status >= 400) {
                    $details[] = ['index' => $index, 'response' => $reply];
                } else {
                    $cache ??= $reply['cache'] ?? null;
                }
            }
            return [$details, $cache];
        });
        return $this->reply(200, [
            'size' => count($items),
            'processed' => count($items) - count($details),
            'errors' => count($details),
            'details' => $details,
            'cache' => $cache,
        ]);
    }

    /** @return array{int, array} */
    private function one(array $data, array $server, string $ip, int $now, array &$sites): array
    {
        $type = $data['type'] ?? null;
        $payload = $data['payload'] ?? null;
        if (!is_string($type) || !is_array($payload) || array_is_list($payload) || !is_string($payload['website'] ?? null)) {
            return [400, ['message' => 'Bad request.']];
        }
        $uuid = strtolower($payload['website']);
        if (!array_key_exists($uuid, $sites)) {
            $sites[$uuid] = $this->footfallSites->byUuid($uuid);
        }
        $site = $sites[$uuid];
        if ($site === null || $site['kind'] !== 'web') {
            return [400, ['message' => 'Website not found.']];
        }

        $userAgent = $server['HTTP_USER_AGENT'] ?? '';
        if (!is_string($userAgent) || UserAgent::isBot($userAgent)) {
            return [200, ['beep' => 'boop']];
        }

        try {
            if ($type === 'event') {
                $this->event($site, $payload, $server, $ip, $now);
            } elseif ($type === 'performance') {
                $url = Normalize::url(is_string($payload['url'] ?? null) ? $payload['url'] : '');
                $metrics = array_intersect_key($payload, Ingest::VITALS);
                $host = is_string($payload['hostname'] ?? null) ? $payload['hostname'] : '';
                $this->footfallIngest->storeVitals($site, $host, $url['path'], $metrics, $server, $ip, $now);
            }
            // identify, salt, error and any later type are accepted and discarded: no identity, by design.
        } catch (Throwable) {
            // The public reply stays the same even if recording fails.
        }

        return [200, $this->token()];
    }

    private function event(array $site, array $payload, array $server, string $ip, int $now): void
    {
        $text = static fn (string $key): string => is_string($payload[$key] ?? null) ? $payload[$key] : '';
        $url = Normalize::url($text('url'));
        $name = $payload['name'] ?? null;
        $this->footfallIngest->store($site, [
            'host' => $text('hostname'),
            'path' => $url['path'],
            'event' => is_string($name) && $name !== '',
            'name' => is_string($name) ? $name : '',
            'props' => Normalize::props($payload['data'] ?? null),
            'referrer' => $text('referrer'),
            'utm' => $url['utm'],
            'paid' => $url['paid'],
            'lang' => $text('language'),
            'screen' => Normalize::screenBand(Normalize::screenWidth($text('screen'))),
            'tag' => $text('tag'),
            'title' => $text('title'),
        ], $server, $ip, $now);
    }

    /** Fresh random values every time: the tracker echoes cache back, and nothing on the server can match it. */
    private function token(): array
    {
        return ['cache' => bin2hex(random_bytes(16)), 'sessionId' => Sites::uuid(), 'visitId' => Sites::uuid()];
    }

    private function reply(int $status, ?array $data): array
    {
        $headers = self::CORS + ['Cache-Control' => 'no-store'];
        if ($data !== null) {
            $headers['Content-Type'] = 'application/json';
        }
        return [
            'status' => $status,
            'headers' => $headers,
            'body' => $data === null ? '' : (string) json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        ];
    }
}
