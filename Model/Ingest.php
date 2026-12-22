<?php

namespace Kanboard\Plugin\Footfall\Model;

use Kanboard\Core\Base;
use PDO;
use RuntimeException;
use stdClass;
use Throwable;

/**
 * One pipeline for every sender. record() reads Footfall's own tracker; UmamiIngest and AppIngest build the same
 * normalised hit and call store(). Checks run in a fixed order: site, domain, privacy signals, bots, body,
 * exclusions, then rate limits. A request that names no known site never writes.
 */
class Ingest extends Base
{
    public const VISIT_GAP = 1800;
    public const VITALS = ['lcp' => 60000, 'inp' => 60000, 'cls' => 10, 'fcp' => 60000, 'ttfb' => 60000];

    /** One request (same IP, headers and time). Count successful hits forward per site and visitor. */
    private ?array $memo = null;

    /**
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public function batched(callable $work): mixed
    {
        $this->memo = ['site' => [], 'visitor' => [], 'salt' => [], 'country' => [], 'drops' => []];
        $pdo = $this->db->getConnection();
        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
            $result = $work();
            foreach ($this->memo['drops'] as [$siteId, $day, $reason, $count]) {
                $this->writeDrop($siteId, $day, $reason, $count);
            }
            if ($ownTx) {
                $pdo->commit();
            }
            return $result;
        } catch (Throwable $error) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $error;
        } finally {
            $this->memo = null;
        }
    }

    public function record(string $body, array $server, string $ip, int $now): string
    {
        $hit = $this->decode($body);
        if ($hit === null) {
            return 'body';
        }

        $site = $this->footfallSites->byPublicId($hit->s) ?? $this->footfallSites->byUuid($hit->s);
        if ($site === null || ($site['kind'] ?? 'web') !== 'web') {
            return 'site';
        }

        if (property_exists($hit, 'x')) {
            return $this->beacon($site, $hit, $server, $ip, $now);
        }

        $utm = array_fill_keys(Normalize::UTM_KEYS, '');
        if (isset($hit->u)) {
            foreach (Normalize::UTM_KEYS as $key) {
                $utm[$key] = is_string($hit->u->$key ?? null) ? Normalize::utmValue($hit->u->$key) : '';
            }
        }
        if ($utm['source'] === '' && isset($hit->q)) {
            $utm['source'] = Normalize::utmValue($hit->q);
        }

        return $this->store($site, [
            'host' => $hit->h,
            'path' => $hit->p,
            'event' => isset($hit->n),
            'name' => $hit->n ?? '',
            'props' => isset($hit->d) ? Normalize::props($hit->d) : [],
            'referrer' => $hit->r ?? '',
            'utm' => $utm,
            'paid' => !empty($hit->k),
            'lang' => $hit->l ?? '',
            'screen' => Normalize::screenBand((int) ($hit->w ?? 0)),
            'tag' => $hit->t ?? '',
            'title' => $hit->i ?? '',
        ], $server, $ip, $now);
    }

    /** Stores one normalised hit for a known site, or tallies why it was dropped. */
    public function store(array $site, array $hit, array $server, string $ip, int $now): string
    {
        $day = (int) gmdate('Ymd', $now);
        $siteId = (int) $site['id'];
        $app = ($site['kind'] ?? 'web') === 'app';
        if ((int) $site['enabled'] !== 1) {
            return $this->drop($siteId, $day, 'site');
        }

        $domain = $site['domain'];
        $host = strtolower((string) ($hit['host'] ?? ''));
        if (!$app && (($host !== $domain && $host !== 'www.'.$domain)
            || (array_key_exists('HTTP_ORIGIN', $server) && !$this->matchesOrigin($server['HTTP_ORIGIN'], $host)))
        ) {
            return $this->drop($siteId, $day, 'domain');
        }
        if (($server['HTTP_DNT'] ?? '') === '1' || ($server['HTTP_SEC_GPC'] ?? '') === '1') {
            return $this->drop($siteId, $day, 'dnt');
        }

        $userAgent = $hit['ua'] ?? ($server['HTTP_USER_AGENT'] ?? '');
        if (!is_string($userAgent) || (!$app && UserAgent::isBot($userAgent))) {
            return $this->drop($siteId, $day, 'bot');
        }

        $rawPath = (string) $hit['path'];
        $path = str_starts_with($rawPath, '/') ? Normalize::path($rawPath) : '';
        $event = (bool) $hit['event'];
        $name = $event ? Normalize::eventName((string) $hit['name']) : '';
        if ($path === '' || ($event && $name === '')) {
            return $this->drop($siteId, $day, 'body');
        }
        $exclude = Normalize::excludeRules((string) ($site['exclude'] ?? ''));
        if (Normalize::excluded($path, $exclude)) {
            return $this->drop($siteId, $day, 'exclude');
        }

        // App events are budgeted by AppIngest when they arrive, because they carry their own time.
        $siteHits = $app ? 0 : ($this->memo === null ? $this->siteHitsLastMinute($siteId, $now)
            : ($this->memo['site'][$siteId] ??= $this->siteHitsLastMinute($siteId, $now)));
        if ($siteHits >= Limits::SITE_PER_MINUTE) {
            return $this->drop($siteId, $day, 'rate');
        }
        $visitor = $this->visitor($siteId, $ip, $userAgent, $now);
        [$recent, $visit] = $this->visitorWindow($siteId, $visitor, $now);
        if (!$app && $recent >= Limits::VISITOR_PER_MINUTE) {
            return $this->drop($siteId, $day, 'rate');
        }
        // An app event may carry its own time, already clamped to the last hour.
        $ts = isset($hit['ts']) ? (int) $hit['ts'] : $now;

        if ($this->memo === null) {
            $country = $this->footfallLookup->country($ip, $server);
        } else {
            $cf = is_string($server['HTTP_CF_IPCOUNTRY'] ?? null) ? $server['HTTP_CF_IPCOUNTRY'] : '';
            $aws = is_string($server['HTTP_CLOUDFRONT_VIEWER_COUNTRY'] ?? null) ? $server['HTTP_CLOUDFRONT_VIEWER_COUNTRY'] : '';
            $country = $this->memo['country'][$ip."\0".$cf."\0".$aws] ??= $this->footfallLookup->country($ip, $server);
        }
        if (Normalize::excludedCountry($country, $exclude)) {
            return $this->drop($siteId, $day, 'exclude');
        }

        $source = Normalize::referrerHost((string) ($hit['referrer'] ?? ''), $domain);
        $utm = $hit['utm'] ?? array_fill_keys(Normalize::UTM_KEYS, '');
        $row = [
            'site_id' => $siteId,
            'ts' => $ts,
            'day' => (int) gmdate('Ymd', $ts),
            'visitor' => $visitor,
            'visit' => $visit ??= substr(hash('sha256', $visitor.':'.$now), 0, 16),
            'kind' => (int) $event,
            'path' => $path,
            'source' => $source,
            'device' => $hit['device'] ?? UserAgent::device($userAgent),
            'browser' => $hit['browser'] ?? UserAgent::browser($userAgent),
            'os' => $hit['os'] ?? UserAgent::os($userAgent),
            'country' => $country,
            'name' => $name,
            'screen' => (string) ($hit['screen'] ?? ''),
            'lang' => Normalize::language((string) ($hit['lang'] ?? '')),
            'utm_source' => $utm['source'],
            'utm_medium' => $utm['medium'],
            'utm_campaign' => $utm['campaign'],
            'utm_content' => $utm['content'],
            'utm_term' => $utm['term'],
            'channel' => Normalize::channel($source, $utm['source'], $utm['medium'], (bool) ($hit['paid'] ?? false)),
            'hostname' => $app ? '' : $host,
            'tag' => Normalize::tag((string) ($hit['tag'] ?? '')),
            'title' => (int) ($site['titles'] ?? 0) === 1 ? Normalize::title((string) ($hit['title'] ?? '')) : '',
            'app_version' => (string) ($hit['app_version'] ?? ''),
            'model' => (string) ($hit['model'] ?? ''),
            'debug' => (int) (bool) ($hit['debug'] ?? false),
        ];
        if (!$this->db->table('footfall_events')->insert($row)) {
            throw new RuntimeException('Footfall could not store the hit.');
        }
        if ($this->memo !== null) {
            $this->memo['site'][$siteId] = $siteHits + 1;
            $this->memo['visitor'][$siteId.':'.$visitor] = [$recent + 1, $visit];
        }
        if ($event && ($hit['props'] ?? []) !== []) {
            $this->storeProps((int) $this->db->getLastId(), $siteId, $day, $hit['props']);
        }

        return 'stored';
    }

    /** Web vitals from a page this visitor viewed in the last 30 minutes, one row per known metric. */
    public function storeVitals(array $site, string $host, string $path, array $metrics, array $server, string $ip, int $now): string
    {
        $siteId = (int) $site['id'];
        $path = str_starts_with($path, '/') ? Normalize::path($path) : '';
        $vitals = self::vitals($metrics);
        if ($path === '' || $vitals === []) {
            return 'body';
        }
        $refused = $this->refused($site, $host, $path, $server, $ip, $now);
        if ($refused !== null) {
            return $refused;
        }
        $this->insertVitals($siteId, $path, $vitals, $now);
        return 'stored';
    }

    /**
     * Why something other than a hit (a beacon, Umami's performance report) is not kept, or null. The same rules as
     * store(), plus a view from this visitor in the last 30 minutes and a budget per site and per address.
     */
    private function refused(array $site, string $host, string $path, array $server, string $ip, int $now): ?string
    {
        $siteId = (int) $site['id'];
        $host = strtolower($host);
        if ((int) $site['enabled'] !== 1 || ($host !== $site['domain'] && $host !== 'www.'.$site['domain'])
            || (array_key_exists('HTTP_ORIGIN', $server) && !$this->matchesOrigin($server['HTTP_ORIGIN'], $host))) {
            return 'site';
        }
        $userAgent = $server['HTTP_USER_AGENT'] ?? '';
        if (($server['HTTP_DNT'] ?? '') === '1' || ($server['HTTP_SEC_GPC'] ?? '') === '1' || !is_string($userAgent) || UserAgent::isBot($userAgent)) {
            return 'dnt';
        }
        if ($this->excludes($site, $path, $server, $ip)) {
            return 'exclude';
        }
        if (!$this->hasVisit($siteId, $this->visitor($siteId, $ip, $userAgent, $now), $now)) {
            return 'body';
        }
        return !$this->footfallRate->spent($siteId, 'beacon', $now, Limits::SITE_PER_MINUTE)
            && $this->footfallRate->take($siteId, 'beacon', $this->sender($siteId, $ip, $now), $now, 1, Limits::BEACONS_PER_MINUTE) === 1
            && $this->footfallRate->take($siteId, 'beacon', '', $now, 1, Limits::SITE_PER_MINUTE) === 1 ? null : 'rate';
    }

    /** Whether the owner asked to ignore this path or the visitor's country. */
    public function excludes(array $site, string $path, array $server, string $ip): bool
    {
        $rules = Normalize::excludeRules((string) ($site['exclude'] ?? ''));
        return $rules !== [] && (Normalize::excluded($path, $rules) || Normalize::excludedCountry($this->footfallLookup->country($ip, $server), $rules));
    }

    /** Who a budget belongs to: the address alone (an IPv6 /64), so changing the user agent does not start a new one. */
    public function sender(int $siteId, string $ip, int $now): string
    {
        $bytes = str_contains($ip, ':') ? @inet_pton($ip) : false;
        if ($bytes !== false && !str_starts_with($bytes, str_repeat("\0", 10)."\xff\xff")) {
            $ip = bin2hex(substr($bytes, 0, 8));
        }
        return $this->visitor($siteId, $ip, "\0sender", $now);
    }

    /**
     * The tracker's page-leave beacon: web vitals, clicks and scroll depth for a page this visitor viewed in the
     * last 30 minutes. It is not a page view and has its own rate budget. Any malformed part refuses it.
     */
    private function beacon(array $site, stdClass $hit, array $server, string $ip, int $now): string
    {
        $siteId = (int) $site['id'];
        $path = str_starts_with($hit->p, '/') ? Normalize::path($hit->p) : '';
        $vitals = property_exists($hit, 'v') ? ($hit->v instanceof stdClass ? self::vitals((array) $hit->v) : null) : [];
        $clicks = property_exists($hit, 'c') ? Heat::clicks($hit->c) : [];
        $band = $hit->y ?? null;
        if ($hit->x !== 1 || $path === '' || $vitals === null || $clicks === null
            || ($band !== null && (!is_int($band) || $band < 0 || $band > Heat::BANDS))) {
            return 'body';
        }
        $heat = (int) ($site['heatmaps'] ?? 0) === 1 && ($clicks !== [] || $band !== null);
        if ($vitals === [] && !$heat) {
            return 'body';
        }
        $refused = $this->refused($site, $hit->h, $path, $server, $ip, $now);
        if ($refused !== null) {
            return $refused;
        }
        $userAgent = $server['HTTP_USER_AGENT'] ?? '';
        $pdo = $this->db->getConnection();
        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
            $this->insertVitals($siteId, $path, $vitals, $now);
            if ($heat) {
                $this->footfallHeat->add($siteId, (int) gmdate('Ymd', $now), $path, UserAgent::device($userAgent), $clicks, $band,
                    $this->visitor($siteId, $ip, $userAgent, $now));
            }
            if ($ownTx) {
                $pdo->commit();
            }
        } catch (Throwable $error) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $error;
        }
        return 'stored';
    }

    /** @return array<string, float> the known metrics within range */
    private static function vitals(array $metrics): array
    {
        $out = [];
        foreach (self::VITALS as $metric => $max) {
            $value = $metrics[$metric] ?? null;
            if ((is_int($value) || is_float($value)) && $value >= 0 && $value <= $max) {
                $out[$metric] = round((float) $value, 4);
            }
        }
        return $out;
    }

    private function insertVitals(int $siteId, string $path, array $vitals, int $now): int
    {
        if ($vitals === []) {
            return 0;
        }
        $day = (int) gmdate('Ymd', $now);
        $placeholders = implode(', ', array_fill(0, count($vitals), '(?, ?, ?, ?, ?, ?)'));
        $params = [];
        foreach ($vitals as $metric => $value) {
            array_push($params, $siteId, $now, $day, $path, $metric, $value);
        }
        $this->db->getConnection()->prepare(
            "INSERT INTO footfall_vitals (site_id, ts, day, path, metric, value) VALUES $placeholders"
        )->execute($params);
        return count($vitals);
    }

    public function visitor(int $siteId, string $ip, string $userAgent, int $now): string
    {
        $day = (int) gmdate('Ymd', $now);
        $salt = $this->memo !== null && array_key_exists($day, $this->memo['salt'])
            ? $this->memo['salt'][$day]
            : $this->dailySalt($day);
        if ($this->memo !== null) {
            $this->memo['salt'][$day] = $salt;
        }
        return substr(hash('sha256', $salt.$siteId.$ip.$userAgent), 0, 32);
    }

    private function dailySalt(int $day): string
    {
        $salt = $this->db->table('footfall_salts')->eq('day', $day)->findOneColumn('salt');
        if ($salt !== false) {
            return $salt;
        }
        $salt = bin2hex(random_bytes(32));
        $pdo = $this->db->getConnection();
        $sql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
            ? 'INSERT IGNORE INTO footfall_salts (day, salt) VALUES (?, ?)'
            : 'INSERT INTO footfall_salts (day, salt) VALUES (?, ?) ON CONFLICT (day) DO NOTHING';
        $stmt = $pdo->prepare($sql);
        if ($stmt->execute([$day, $salt]) && $stmt->rowCount() > 0) {
            // Housekeeping may not be scheduled, so the first hit of a day ends the days before it.
            $this->db->table('footfall_salts')->lt('day', $day)->remove();
            $this->db->table('footfall_heat_seen')->lt('day', $day)->remove();
            return $salt;
        }
        // A concurrent insert may have set the salt for this day.
        $salt = $this->db->table('footfall_salts')->eq('day', $day)->findOneColumn('salt');
        if ($salt === false) {
            throw new RuntimeException('Footfall could not store the daily salt.');
        }
        return $salt;
    }

    /** Whether this visitor's hash had a hit in the last 30 minutes (for heat and vitals), without storing anything. */
    public function hasRecentVisit(int $siteId, string $ip, string $userAgent, int $now): bool
    {
        return $this->hasVisit($siteId, $this->visitor($siteId, $ip, $userAgent, $now), $now);
    }

    public function drop(int $siteId, int $day, string $reason): string
    {
        if ($this->memo !== null) {
            $key = $siteId.':'.$day.':'.$reason;
            if (!isset($this->memo['drops'][$key])) {
                $this->memo['drops'][$key] = [$siteId, $day, $reason, 0];
            }
            $this->memo['drops'][$key][3]++;
            return $reason;
        }
        $this->writeDrop($siteId, $day, $reason, 1);
        return $reason;
    }

    private function writeDrop(int $siteId, int $day, string $reason, int $count): void
    {
        $pdo = $this->db->getConnection();
        $sql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
            ? 'INSERT INTO footfall_drops (site_id, day, reason, hits) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE hits = hits + VALUES(hits)'
            : 'INSERT INTO footfall_drops (site_id, day, reason, hits) VALUES (?, ?, ?, ?) ON CONFLICT (site_id, day, reason) DO UPDATE SET hits = footfall_drops.hits + excluded.hits';
        if (!$pdo->prepare($sql)->execute([$siteId, $day, $reason, $count])) {
            throw new RuntimeException('Footfall could not store the drop tally.');
        }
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
        foreach (['r', 'q', 'n', 't', 'l', 'i'] as $field) {
            if (property_exists($hit, $field) && !is_string($hit->$field)) {
                return null;
            }
        }
        if ((property_exists($hit, 'u') && !$hit->u instanceof stdClass)
            || (property_exists($hit, 'd') && !$hit->d instanceof stdClass)
            || (property_exists($hit, 'w') && !is_int($hit->w))
            || (property_exists($hit, 'k') && !is_int($hit->k) && !is_bool($hit->k))
            || (property_exists($hit, 'x') && $hit->x !== 1)
        ) {
            return null;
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

    public function matchesOrigin(mixed $origin, string $host): bool
    {
        return is_string($origin)
            && preg_match('~\Ahttps?://[a-z0-9.-]+(?::[0-9]{1,5})?\z~i', $origin) === 1
            && strcasecmp((string) parse_url($origin, PHP_URL_HOST), $host) === 0;
    }

    private function storeProps(int $eventId, int $siteId, int $day, array $props): void
    {
        $placeholders = implode(', ', array_fill(0, count($props), '(?, ?, ?, ?, ?, ?, ?)'));
        $params = [];
        foreach ($props as [$key, $type, $value, $number]) {
            array_push($params, $eventId, $siteId, $day, $key, $type, $value, $number);
        }
        $this->db->getConnection()->prepare(
            "INSERT INTO footfall_props (event_id, site_id, day, pkey, ptype, pvalue, pnum) VALUES $placeholders"
        )->execute($params);
    }

    /** Inside a batch the shared visitor window answers; alone, one LIMIT 1 probe is cheaper. */
    private function hasVisit(int $siteId, string $visitor, int $now): bool
    {
        if ($this->memo !== null) {
            return $this->visitorWindow($siteId, $visitor, $now)[1] !== null;
        }
        $query = $this->db->getConnection()->prepare(
            "SELECT 1 FROM footfall_events WHERE site_id = ? AND visitor = ? AND ts > ? AND ts <= ? AND visit <> '' LIMIT 1"
        );
        $query->execute([$siteId, $visitor, $now - self::VISIT_GAP, $now]);
        return $query->fetchColumn() !== false;
    }

    /** At most 600 index entries are read, however busy the site is. */
    private function siteHitsLastMinute(int $siteId, int $now): int
    {
        $query = $this->db->getConnection()->prepare(
            'SELECT COUNT(*) FROM (SELECT 1 FROM footfall_events WHERE site_id = ? AND ts > ? AND ts <= ? LIMIT '
            .Limits::SITE_PER_MINUTE.') AS recent'
        );
        $query->execute([$siteId, $now - 60, $now]);
        return (int) $query->fetchColumn();
    }

    /**
     * One indexed read gives both the per-minute count and the visit to continue: the visitor's latest hits in the
     * last 30 minutes, newest first, capped just past the rate limit.
     *
     * @return array{int, ?string}
     */
    private function visitorWindow(int $siteId, string $visitor, int $now): array
    {
        $key = $siteId.':'.$visitor;
        if (isset($this->memo['visitor'][$key])) {
            return $this->memo['visitor'][$key];
        }
        $query = $this->db->getConnection()->prepare(
            'SELECT ts, visit FROM footfall_events WHERE site_id = ? AND visitor = ? AND ts > ? AND ts <= ?
             ORDER BY ts DESC LIMIT '.(Limits::VISITOR_PER_MINUTE + 1)
        );
        $query->execute([$siteId, $visitor, $now - self::VISIT_GAP, $now]);
        $recent = 0;
        $visit = null;
        while ($row = $query->fetch(PDO::FETCH_ASSOC)) {
            $visit ??= $row['visit'] !== '' ? $row['visit'] : null;
            if ((int) $row['ts'] > $now - 60) {
                $recent++;
            }
        }
        if ($this->memo !== null) {
            $this->memo['visitor'][$key] = [$recent, $visit];
        }
        return [$recent, $visit];
    }
}
