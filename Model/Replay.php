<?php

namespace Kanboard\Plugin\Footfall\Model;

use Kanboard\Core\Base;
use stdClass;

/**
 * Session replay storage. A recording starts only when the site's page calls footfall.replay.start() after the
 * visitor agrees, on a site that turned replay on, from a visitor with a counted page view. The recorder sends
 * rrweb events as pieces of serialized JSON in strict order; a piece starting "+" continues into the next one and
 * "." ends a group. Recordings are capped in size, per site per day and by idle time, and pruned after DAYS.
 */
final class Replay extends Base
{
    public const CHUNK_MAX = 49152;
    public const BODY_MAX = 131072;
    public const RECORDING_BYTES_MAX = 2097152;
    public const RECORDING_CHUNKS_MAX = 400;
    public const SITE_DAY_MAX = 200;
    public const IDLE_SECONDS = 1800;
    public const DAYS = 30;
    public const FREE_MIN = 268435456;
    private const TOKEN = '~\A[0-9a-f]{32}\z~';

    /** Off for the whole server: FOOTFALL_REPLAY_OFF in config.php, or the footfall_replay_off setting. */
    public function serverOff(): bool
    {
        return (defined('FOOTFALL_REPLAY_OFF') && FOOTFALL_REPLAY_OFF) || $this->configModel->get('footfall_replay_off', '0') === '1';
    }

    /** A stable 0–99 bucket from the visitor hash, so a sampled visitor stays sampled for the day. */
    public static function bucket(string $visitor): int
    {
        return hexdec(substr($visitor, 0, 4)) % 100;
    }

    /** @return array{int, ?array} */
    public function start(string $body, array $server, string $ip, int $now): array
    {
        $data = self::decode($body);
        if ($data === null || !is_string($data->s ?? null) || !is_string($data->h ?? null) || !is_string($data->p ?? null)) {
            return [400, ['message' => 'Bad request.']];
        }
        $site = $this->footfallSites->byPublicId($data->s) ?? $this->footfallSites->byUuid($data->s);
        $host = strtolower($data->h);
        if ($site === null || !$this->allowed($site, $host, $server)) {
            return [403, ['message' => 'Replay is not available.']];
        }
        $userAgent = $server['HTTP_USER_AGENT'] ?? '';
        if (!is_string($userAgent) || UserAgent::isBot($userAgent)) {
            return [403, ['message' => 'Replay is not available.']];
        }
        $siteId = (int) $site['id'];
        $visitor = $this->footfallIngest->visitor($siteId, $ip, $userAgent, $now);
        if (!$this->footfallIngest->hasRecentVisit($siteId, $ip, $userAgent, $now)) {
            return [403, ['message' => 'Replay needs a counted page view.']];
        }
        $path = str_starts_with($data->p, '/') ? Normalize::path($data->p) : '/';
        if ($this->footfallIngest->excludes($site, $path, $server, $ip)) {
            return [403, ['message' => 'Replay is not available.']];
        }

        $token = $data->t ?? null;
        if (is_string($token) && preg_match(self::TOKEN, $token) === 1) {
            $recording = $this->db->table('footfall_recordings')->eq('token', $token)->eq('site_id', $siteId)->findOne();
            if ($recording !== null && $this->open($recording, $now)) {
                $this->db->table('footfall_recordings')->eq('id', $recording['id'])->update(['pages' => (int) $recording['pages'] + 1, 'last_at' => $now]);
                return [200, ['t' => $token, 'q' => (int) $recording['chunks']]];
            }
        }

        if (self::bucket($visitor) >= (int) ($site['replay_sample'] ?? 100)) {
            return [204, null];
        }
        $day = (int) gmdate('Ymd', $now);
        if ($this->db->table('footfall_recordings')->eq('site_id', $siteId)->eq('day', $day)->count() >= self::SITE_DAY_MAX) {
            return [429, ['message' => 'This site has recorded enough today.']];
        }
        if ($this->diskLow()) {
            return [507, ['message' => 'The server is low on disk space.']];
        }
        $token = bin2hex(random_bytes(16));
        $this->db->table('footfall_recordings')->insert([
            'site_id' => $siteId, 'token' => $token, 'day' => $day, 'started_at' => $now, 'last_at' => $now,
            'entry' => $path, 'pages' => 1, 'device' => UserAgent::device($userAgent), 'browser' => UserAgent::browser($userAgent),
            'country' => $this->footfallLookup->country($ip, $server), 'bytes' => 0, 'chunks' => 0, 'clicks' => 0, 'rage' => 0,
        ]);
        return [201, ['t' => $token, 'q' => 0]];
    }

    /** @return array{int, ?array} */
    public function chunk(string $body, array $server, int $now): array
    {
        $data = self::decode($body);
        $token = $data->t ?? null;
        $seq = $data->q ?? null;
        $piece = $data->d ?? null;
        $more = $data->m ?? 0;
        $clicks = $data->c ?? 0;
        $rage = $data->r ?? 0;
        if (!is_string($token) || preg_match(self::TOKEN, $token) !== 1 || !is_int($seq) || $seq < 0 || !is_string($piece)
            || !in_array($more, [0, 1], true) || !is_int($clicks) || $clicks < 0 || $clicks > 1000 || !is_int($rage) || $rage < 0 || $rage > $clicks) {
            return [400, ['message' => 'Bad request.']];
        }
        if (strlen($piece) > self::CHUNK_MAX) {
            return [413, ['message' => 'Chunk too large.']];
        }
        [$recording, $site] = $this->recordingWithSite($token);
        if ($recording === null) {
            return [404, ['message' => 'No such recording.']];
        }
        if (!$this->allowed($site, null, $server)) {
            return [403, ['message' => 'Replay is not available.']];
        }
        if (!$this->open($recording, $now)) {
            return [410, ['message' => 'The recording is over.']];
        }
        $chunks = (int) $recording['chunks'];
        if ($seq < $chunks) {
            return [204, null];
        }
        if ($seq > $chunks) {
            return [409, ['message' => 'Expected chunk '.$chunks.'.']];
        }
        if ((int) $recording['bytes'] + strlen($piece) > self::RECORDING_BYTES_MAX || $chunks >= self::RECORDING_CHUNKS_MAX) {
            return [413, ['message' => 'The recording is full.']];
        }
        if ($this->diskLow(strlen($piece))) {
            return [507, ['message' => 'The server is low on disk space.']];
        }
        $this->db->table('footfall_chunks')->insert(['recording_id' => (int) $recording['id'], 'seq' => $seq, 'ts' => $now, 'data' => ($more === 1 ? '+' : '.').$piece]);
        $this->db->table('footfall_recordings')->eq('id', $recording['id'])->update([
            'chunks' => $chunks + 1, 'bytes' => (int) $recording['bytes'] + strlen($piece), 'last_at' => $now,
            'clicks' => (int) $recording['clicks'] + $clicks, 'rage' => (int) $recording['rage'] + $rage,
        ]);
        return [204, null];
    }

    /** The visitor withdrew consent: the recording and everything in it go. @return array{int, ?array} */
    public function stop(string $body, array $server): array
    {
        $token = self::decode($body)->t ?? null;
        if (!is_string($token) || preg_match(self::TOKEN, $token) !== 1) {
            return [400, ['message' => 'Bad request.']];
        }
        [$recording, $site] = $this->recordingWithSite($token);
        if ($recording !== null && ($server['HTTP_ORIGIN'] ?? null) !== null && !$this->footfallIngest->matchesOrigin($server['HTTP_ORIGIN'], $site['domain'])
            && !$this->footfallIngest->matchesOrigin($server['HTTP_ORIGIN'], 'www.'.$site['domain'])) {
            return [403, ['message' => 'Replay is not available.']];
        }
        if ($recording !== null) {
            $this->remove([(int) $recording['id']]);
        }
        return [204, null];
    }

    /** Recordings with something to watch, newest first. */
    public function recent(int $siteId, int $limit = 50): array
    {
        return $this->db->table('footfall_recordings')->eq('site_id', $siteId)->gt('chunks', 0)
            ->columns('id', 'started_at', 'last_at', 'entry', 'pages', 'device', 'browser', 'country', 'bytes', 'clicks', 'rage')
            ->desc('started_at')->limit(max(1, $limit))->findAll();
    }

    public function total(int $siteId): int
    {
        return $this->db->table('footfall_recordings')->eq('site_id', $siteId)->gt('chunks', 0)->count();
    }

    public function find(int $siteId, int $recordingId): ?array
    {
        return $this->db->table('footfall_recordings')->eq('site_id', $siteId)->eq('id', $recordingId)->findOne() ?: null;
    }

    /** Every complete, well-formed group of events in order, cleaned. A group that does not parse is skipped. */
    public function events(int $recordingId): array
    {
        $events = [];
        $group = '';
        $scrub = new ReplayScrub();
        foreach ($this->db->table('footfall_chunks')->eq('recording_id', $recordingId)->asc('seq')->findAllByColumn('data') as $data) {
            $group .= substr($data, 1);
            if ($data[0] === '+') {
                continue;
            }
            $decoded = json_decode($group, true, 64);
            if (is_array($decoded) && array_is_list($decoded)) {
                foreach ($decoded as $event) {
                    $event = is_array($event) ? $scrub->event($event) : null;
                    if ($event !== null) {
                        $events[] = $event;
                    }
                }
            }
            $group = '';
        }
        return $events;
    }

    public function logView(int $siteId, int $recordingId, int $userId, int $now): void
    {
        $this->db->table('footfall_replay_views')->insert(['site_id' => $siteId, 'recording_id' => $recordingId, 'user_id' => $userId, 'ts' => $now]);
    }

    /** The latest views of this site's recordings, with who watched. */
    public function views(int $siteId, int $limit = 10): array
    {
        return $this->db->table('footfall_replay_views')
            ->columns('footfall_replay_views.recording_id', 'footfall_replay_views.ts', 'users.username', 'users.name')
            ->left('users', 'users', 'id', 'footfall_replay_views', 'user_id')
            ->eq('footfall_replay_views.site_id', $siteId)->desc('footfall_replay_views.ts')->limit(max(1, $limit))->findAll();
    }

    /** Recordings past retention, and empty ones a day old, go with their chunks. Views are kept as the audit log. */
    public function prune(int $now): void
    {
        $ids = array_map('intval', array_merge(
            $this->db->table('footfall_recordings')->lt('started_at', $now - self::DAYS * 86400)->findAllByColumn('id'),
            $this->db->table('footfall_recordings')->eq('chunks', 0)->lt('last_at', $now - 86400)->findAllByColumn('id'),
        ));
        $this->remove(array_values(array_unique($ids)));
        $this->db->table('footfall_replay_views')->lt('ts', $now - Limits::DROP_DAYS * 86400)->remove();
    }

    /** @param list<int> $ids */
    private function remove(array $ids): void
    {
        foreach (array_chunk($ids, 500) as $batch) {
            $this->db->table('footfall_chunks')->in('recording_id', $batch)->remove();
            $this->db->table('footfall_recordings')->in('id', $batch)->remove();
        }
    }

    /** The site records: replay on, a web site, enabled, the server switch on, and the request from its own pages. */
    private function allowed(array $site, ?string $host, array $server): bool
    {
        if ($this->serverOff() || (int) $site['enabled'] !== 1 || (int) ($site['replay'] ?? 0) !== 1 || $site['kind'] !== 'web') {
            return false;
        }
        if (($server['HTTP_DNT'] ?? '') === '1' || ($server['HTTP_SEC_GPC'] ?? '') === '1') {
            return false;
        }
        $domain = $site['domain'];
        if ($host !== null && $host !== $domain && $host !== 'www.'.$domain) {
            return false;
        }
        if (!array_key_exists('HTTP_ORIGIN', $server)) {
            return true;
        }
        return $this->footfallIngest->matchesOrigin($server['HTTP_ORIGIN'], $host ?? $domain)
            || ($host === null && $this->footfallIngest->matchesOrigin($server['HTTP_ORIGIN'], 'www.'.$domain));
    }

    private function open(array $recording, int $now): bool
    {
        return (int) $recording['last_at'] >= $now - self::IDLE_SECONDS;
    }

    /** @return array{?array, ?array} */
    private function recordingWithSite(string $token): array
    {
        $recording = $this->db->table('footfall_recordings')->eq('token', $token)->findOne();
        if ($recording === null) {
            return [null, null];
        }
        $site = $this->footfallSites->byId((int) $recording['site_id']);
        return $site === null ? [null, null] : [$recording, $site];
    }

    /** Whether writing this much more would leave less than FREE_MIN. */
    private function diskLow(int $bytes = 0): bool
    {
        $free = isset($this->container['footfallFreeBytes']) ? ($this->container['footfallFreeBytes'])()
            : (defined('DATA_DIR') ? @disk_free_space(DATA_DIR) : false);
        return $free !== false && $free - $bytes < self::FREE_MIN;
    }

    private static function decode(string $body): ?stdClass
    {
        $data = json_decode($body, false, 8);
        return $data instanceof stdClass ? $data : null;
    }
}
