<?php

namespace Kanboard\Plugin\Footfall\Model;

use Kanboard\Core\Base;
use Kanboard\Model\ProjectModel;
use PicoDb\Table;

final class Sites extends Base
{
    private const TABLE = 'footfall_sites';
    private const SITE_NAME_MAX = 80;
    private const PUBLIC_ID_ALPHABET = 'abcdefghijklmnopqrstuvwxyz0123456789';

    public function create(int $projectId, string $name, string $domain, int $now): int
    {
        $name = trim($name);
        $domain = $this->normalizeDomain($domain);
        if ($projectId <= 0 || !$this->validName($name) || $domain === '') {
            return 0;
        }

        $publicId = $this->randomPublicId();
        return (int) $this->db->transaction(function () use ($projectId, $name, $domain, $now, $publicId): int {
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
            ]);
        });
    }

    public function update(int $projectId, int $siteId, string $name, string $domain): bool
    {
        $name = trim($name);
        $domain = $this->normalizeDomain($domain);
        return $this->validName($name) && $domain !== ''
            && $this->updateSite($projectId, $siteId, ['name' => $name, 'domain' => $domain]);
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
    public function refusal(int $projectId, string $name, string $domain, ?int $siteId = null): string
    {
        return match (true) {
            !$this->validName(trim($name)) => e('Enter a name of 1 to %d characters.', self::SITE_NAME_MAX),
            $this->normalizeDomain($domain) === '' => e('Enter one domain such as example.com.'),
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
