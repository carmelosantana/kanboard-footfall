<?php

namespace Kanboard\Plugin\Footfall\Model;

use Kanboard\Core\Base;
use RuntimeException;
use stdClass;

class Ingest extends Base
{
    public function record(string $body, array $server, string $ip, int $now): string
    {
        $day = (int) gmdate('Ymd', $now);
        $hit = $this->decode($body);
        if ($hit === null) {
            return 'body';
        }

        $site = $this->footfallSites->byPublicId($hit->s);
        if ($site === null) {
            return 'site';
        }
        $siteId = (int) $site['id'];
        if ((int) $site['enabled'] !== 1) {
            return $this->drop($siteId, $day, 'site');
        }

        $domain = $site['domain'];
        $host = strtolower($hit->h);
        if (($host !== $domain && $host !== 'www.'.$domain)
            || (array_key_exists('HTTP_ORIGIN', $server) && !$this->matchesOrigin($server['HTTP_ORIGIN'], $host))
        ) {
            return $this->drop($siteId, $day, 'domain');
        }
        if (($server['HTTP_DNT'] ?? '') === '1' || ($server['HTTP_SEC_GPC'] ?? '') === '1') {
            return $this->drop($siteId, $day, 'dnt');
        }

        $userAgent = $server['HTTP_USER_AGENT'] ?? '';
        if (!is_string($userAgent) || UserAgent::isBot($userAgent)) {
            return $this->drop($siteId, $day, 'bot');
        }

        $path = preg_replace('/\p{Cc}/u', '', substr($hit->p, 0, strcspn($hit->p, '?#')));
        $isEvent = isset($hit->n);
        if (!str_starts_with($path, '/') || ($isEvent && !preg_match('/\A[A-Za-z0-9](?:[A-Za-z0-9 ._:-]{0,'.(Limits::NAME_MAX - 2).'}[A-Za-z0-9._:-])?\z/', $hit->n))) {
            return $this->drop($siteId, $day, 'body');
        }

        if ($this->recentHits($siteId, $now) >= Limits::SITE_PER_MINUTE) {
            return $this->drop($siteId, $day, 'rate');
        }
        $visitor = $this->visitor($siteId, $ip, $userAgent, $now);
        if ($this->recentHits($siteId, $now, $visitor) >= Limits::VISITOR_PER_MINUTE) {
            return $this->drop($siteId, $day, 'rate');
        }

        $stored = $this->db->table('footfall_events')->insert([
            'site_id' => $siteId,
            'ts' => $now,
            'day' => $day,
            'visitor' => $visitor,
            'kind' => (int) $isEvent,
            'path' => rtrim(mb_strcut($path, 0, Limits::PATH_MAX, 'UTF-8'), ' '),
            'source' => $this->source($hit->r ?? '', $hit->q ?? '', $domain),
            'device' => UserAgent::device($userAgent),
            'browser' => UserAgent::browser($userAgent),
            'country' => $this->footfallLookup->country($ip, $server),
            'name' => $hit->n ?? '',
        ]);
        if (!$stored) {
            throw new RuntimeException('Footfall could not store the hit.');
        }

        return 'stored';
    }

    public function visitor(int $siteId, string $ip, string $userAgent, int $now): string
    {
        $day = (int) gmdate('Ymd', $now);
        $salt = $this->db->table('footfall_salts')->eq('day', $day)->findOneColumn('salt');
        if ($salt === false) {
            $salt = bin2hex(random_bytes(32));
            if ($this->db->table('footfall_salts')->insert(['day' => $day, 'salt' => $salt])) {
                // Housekeeping may not be scheduled, so the first hit of a day ends the days before it.
                $this->db->table('footfall_salts')->lt('day', $day)->remove();
            } else {
                // A concurrent insert may have set the salt for this day.
                $salt = $this->db->table('footfall_salts')->eq('day', $day)->findOneColumn('salt');
                if ($salt === false) {
                    throw new RuntimeException('Footfall could not store the daily salt.');
                }
            }
        }

        return substr(hash('sha256', $salt.$siteId.$ip.$userAgent), 0, 32);
    }

    private function decode(string $body): ?stdClass
    {
        if (strlen($body) > Limits::BODY_MAX || str_contains($body, "\0")) {
            return null;
        }

        // json_decode also rejects invalid UTF-8.
        $hit = json_decode($body);
        if (!$hit instanceof stdClass || $this->containsNul($hit)) {
            return null;
        }
        foreach (['s', 'h', 'p'] as $field) {
            if (!is_string($hit->$field ?? null)) {
                return null;
            }
        }
        foreach (['r', 'q', 'n'] as $field) {
            if (property_exists($hit, $field) && !is_string($hit->$field)) {
                return null;
            }
        }

        return $hit;
    }

    private function containsNul(mixed $value): bool
    {
        if (is_string($value)) {
            return str_contains($value, "\0");
        }
        if (is_array($value) || $value instanceof stdClass) {
            foreach ($value as $key => $child) {
                if (str_contains((string) $key, "\0") || $this->containsNul($child)) {
                    return true;
                }
            }
        }
        return false;
    }

    private function matchesOrigin(mixed $origin, string $host): bool
    {
        return is_string($origin)
            && preg_match('~\Ahttps?://[a-z0-9.-]+(?::[0-9]{1,5})?\z~i', $origin) === 1
            && strcasecmp((string) parse_url($origin, PHP_URL_HOST), $host) === 0;
    }

    private function source(string $referrer, string $campaign, string $domain): string
    {
        if (preg_match('/\A[A-Za-z0-9._-]{1,64}\z/', $campaign)) {
            return 'utm:'.$campaign;
        }

        $referrer = strtolower($referrer);
        return $referrer !== $domain && $referrer !== 'www.'.$domain && Sites::isValidHost($referrer)
            ? $referrer
            : '';
    }

    private function recentHits(int $siteId, int $now, ?string $visitor = null): int
    {
        $sql = 'SELECT COUNT(*) FROM footfall_events WHERE site_id = ? AND ts > ? AND ts <= ?';
        $values = [$siteId, $now - 60, $now];
        if ($visitor !== null) {
            $sql .= ' AND visitor = ?';
            $values[] = $visitor;
        }

        $count = $this->db->getConnection()->prepare($sql);
        $count->execute($values);
        return (int) $count->fetchColumn();
    }

    /** Counted per known site only, so a request that names no site never writes. */
    private function drop(int $siteId, int $day, string $reason): string
    {
        $update = $this->db->getConnection()->prepare(
            'UPDATE footfall_drops SET hits = hits + 1 WHERE site_id = ? AND day = ? AND reason = ?'
        );
        $key = [$siteId, $day, $reason];
        $update->execute($key);
        if ($update->rowCount() === 0 && !$this->db->table('footfall_drops')->insert([
            'site_id' => $siteId,
            'day' => $day,
            'reason' => $reason,
            'hits' => 1,
        ])) {
            $update->execute($key);
            if ($update->rowCount() === 0) {
                throw new RuntimeException('Footfall could not store the drop tally.');
            }
        }

        return $reason;
    }
}
