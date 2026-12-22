<?php

namespace Kanboard\Plugin\Footfall\Model;

use Kanboard\Core\Base;
use Kanboard\Model\ProjectModel;
use PicoDb\Table;

use function Kanboard\Plugin\Footfall\Schema\uuid4;

final class Sites extends Base
{
    private const TABLE = 'footfall_sites';
    private const SITE_NAME_MAX = 80;
    private const PUBLIC_ID_ALPHABET = 'abcdefghijklmnopqrstuvwxyz0123456789';

    public const OPTIONS = ['heatmaps', 'replay', 'titles', 'report_weekly'];

    public function create(int $projectId, string $name, string $domain, int $now, string $kind = 'web'): int
    {
        $name = trim($name);
        $domain = $kind === 'app' ? '' : $this->normalizeDomain($domain);
        if ($projectId <= 0 || !$this->validName($name) || ($kind === 'web' && $domain === '') || !in_array($kind, ['web', 'app'], true)) {
            return 0;
        }

        $publicId = $this->randomPublicId();
        $extra = ['uuid' => self::uuid(), 'kind' => $kind, 'app_key' => $kind === 'app' ? self::appKey() : ''];
        return (int) $this->db->transaction(function () use ($projectId, $name, $domain, $now, $publicId, $extra): int {
            // Lock the project before checking the cap so concurrent creates see earlier inserts.
            $project = $this->db->table(ProjectModel::TABLE)->eq('id', $projectId);
            if (!$project->update(['id' => $projectId]) || !$project->exists()) {
                return 0;
            }

            $count = $this->db->getConnection()->prepare('SELECT COUNT(*) FROM footfall_sites WHERE project_id = ?');
            $count->execute([$projectId]);
            if ((int) $count->fetchColumn() >= Limits::SITES_PER_PROJECT) {
                return 0;
            }

            return (int) $this->db->table(self::TABLE)->persist([
                'project_id' => $projectId,
                'public_id' => $publicId,
                'name' => $name,
                'domain' => $domain,
                'enabled' => 1,
                'created_at' => $now,
            ] + $extra);
        });
    }

    public function update(int $projectId, int $siteId, string $name, string $domain): bool
    {
        $name = trim($name);
        $site = $this->find($projectId, $siteId);
        if ($site === null || !$this->validName($name)) {
            return false;
        }
        if (($site['kind'] ?? 'web') === 'app') {
            return $this->updateSite($projectId, $siteId, ['name' => $name]);
        }
        $domain = $this->normalizeDomain($domain);
        return $domain !== '' && $this->updateSite($projectId, $siteId, ['name' => $name, 'domain' => $domain]);
    }

    /** Per-site switches (heatmaps, replay, titles, weekly report), replay sampling and path exclusions. */
    public function updateOptions(int $projectId, int $siteId, array $values): bool
    {
        $changes = [];
        foreach (self::OPTIONS as $option) {
            if (array_key_exists($option, $values)) {
                $changes[$option] = (int) (bool) $values[$option];
            }
        }
        if (array_key_exists('replay_sample', $values)) {
            $changes['replay_sample'] = max(1, min(100, (int) $values['replay_sample']));
        }
        if (array_key_exists('exclude', $values)) {
            $changes['exclude'] = implode("\n", Normalize::excludeRules((string) $values['exclude']));
        }
        return $changes !== [] && $this->updateSite($projectId, $siteId, $changes);
    }

    public function rotateAppKey(int $projectId, int $siteId): string
    {
        $site = $this->find($projectId, $siteId);
        if ($site === null || $site['kind'] !== 'app') {
            return '';
        }
        $key = self::appKey();
        return $this->updateSite($projectId, $siteId, ['app_key' => $key]) ? $key : '';
    }

    /** A new share link token, shown once. Only its hash is kept. An empty string turns sharing off. */
    public function setShare(int $projectId, int $siteId, bool $on): string
    {
        $token = $on ? bin2hex(random_bytes(16)) : '';
        $hash = $on ? hash('sha256', $token) : '';
        return $this->updateSite($projectId, $siteId, ['share_hash' => $hash]) ? $token : '';
    }

    public function byShareToken(string $token): ?array
    {
        if (!preg_match('/\A[0-9a-f]{32}\z/', $token)) {
            return null;
        }
        return $this->db->table(self::TABLE)->eq('share_hash', hash('sha256', $token))->findOne();
    }

    public function byUuid(string $uuid): ?array
    {
        $uuid = strtolower($uuid);
        if (!preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/', $uuid)) {
            return null;
        }
        return $this->db->table(self::TABLE)->eq('uuid', $uuid)->findOne();
    }

    public function byAppKey(string $key): ?array
    {
        if (!preg_match('/\AFF-A-[a-z0-9]{20}\z/', $key)) {
            return null;
        }
        return $this->db->table(self::TABLE)->eq('app_key', $key)->eq('kind', 'app')->findOne();
    }

    public static function uuid(): string
    {
        require_once __DIR__.'/../Schema/V2.php';
        return uuid4();
    }

    private static function appKey(): string
    {
        $alphabet = self::PUBLIC_ID_ALPHABET;
        $key = '';
        while (strlen($key) < 20) {
            $index = ord(random_bytes(1));
            if ($index < 252) {
                $key .= $alphabet[$index % 36];
            }
        }
        return 'FF-A-'.$key;
    }

    public function setEnabled(int $projectId, int $siteId, bool $enabled): bool
    {
        return $this->updateSite($projectId, $siteId, ['enabled' => (int) $enabled]);
    }

    public function remove(int $projectId, int $siteId): bool
    {
        return $this->db->transaction(function () use ($projectId, $siteId): bool {
            $delete = $this->db->getConnection()->prepare('DELETE FROM footfall_sites WHERE project_id = ? AND id = ?');
            $delete->execute([$projectId, $siteId]);
            if ($delete->rowCount() === 0) {
                return false;
            }

            $this->db->table('footfall_drops')->eq('site_id', $siteId)->remove();
            return true;
        });
    }

    /** The reason create() or update() would refuse these values, as plain text, or an empty string. */
    public function refusal(int $projectId, string $name, string $domain, ?int $siteId = null, string $kind = 'web'): string
    {
        return match (true) {
            !$this->validName(trim($name)) => e('Enter a name of 1 to %d characters.', self::SITE_NAME_MAX),
            $kind === 'web' && $this->normalizeDomain($domain) === '' => e('Enter one domain such as example.com.'),
            $siteId === null && !$this->projectModel->exists($projectId) => e('This project no longer exists.'),
            $siteId === null && count($this->forProject($projectId)) >= Limits::SITES_PER_PROJECT
                => e('This project already has %d sites. Remove one first.', Limits::SITES_PER_PROJECT),
            $siteId !== null && $this->find($projectId, $siteId) === null => e('This site no longer exists.'),
            default => '',
        };
    }

    public function forProject(int $projectId): array
    {
        return $this->db->table(self::TABLE)->eq('project_id', $projectId)->orderBy('name')->findAll();
    }

    public function find(int $projectId, int $siteId): ?array
    {
        return $this->scopedSite($projectId, $siteId)->findOne();
    }

    public function byId(int $siteId): ?array
    {
        return $this->db->table(self::TABLE)->eq('id', $siteId)->findOne();
    }

    public function byPublicId(string $publicId): ?array
    {
        if (!preg_match('/\A[a-z0-9]{16}\z/', $publicId)) {
            return null;
        }

        return $this->db->table(self::TABLE)->eq('public_id', $publicId)->findOne();
    }

    public function normalizeDomain(string $input): string
    {
        $input = trim($input, " \t\r\n");
        if (preg_match('/[\x00-\x20\x7f]/', $input)) {
            return '';
        }
        if (!preg_match('~\A(?:[a-z][a-z0-9+.-]*:)?//~i', $input)) {
            $input = '//'.$input;
        }

        $host = strtolower(parse_url($input, PHP_URL_HOST) ?: '');
        if (str_starts_with($host, 'www.')) {
            $host = substr($host, 4);
        }

        return self::isValidHost($host) ? $host : '';
    }

    public static function isValidHost(string $host): bool
    {
        return $host === 'localhost' || (
            strlen($host) <= Limits::SOURCE_MAX
            && preg_match('/\A(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}\z/', $host) === 1
        );
    }

    private function scopedSite(int $projectId, int $siteId): Table
    {
        return $this->db->table(self::TABLE)->eq('project_id', $projectId)->eq('id', $siteId);
    }

    private function updateSite(int $projectId, int $siteId, array $values): bool
    {
        $site = $this->scopedSite($projectId, $siteId);
        return $site->exists() && $site->update($values);
    }

    private function validName(string $name): bool
    {
        return $name !== '' && !str_contains($name, "\0") && mb_check_encoding($name, 'UTF-8')
            && mb_strlen($name, 'UTF-8') <= self::SITE_NAME_MAX;
    }

    private function randomPublicId(): string
    {
        $id = '';
        while (strlen($id) < 16) {
            foreach (str_split(random_bytes(16 - strlen($id))) as $byte) {
                $index = ord($byte);
                // Discard the incomplete final group of 36 to avoid modulo bias.
                if ($index < 252) {
                    $id .= self::PUBLIC_ID_ALPHABET[$index % 36];
                }
            }
        }
        return $id;
    }
}
