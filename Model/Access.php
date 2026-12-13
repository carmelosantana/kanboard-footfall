<?php

namespace Kanboard\Plugin\Footfall\Model;

use JsonRPC\Exception\AccessDeniedException;
use Kanboard\Core\Base;

final class Access extends Base
{
    private const SITE_FIELDS = [
        'id' => true, 'project_id' => true, 'name' => true,
        'domain' => true, 'enabled' => true, 'public_id' => true,
    ];

    public function userId(): int
    {
        if (isset($this->container['api']) && $this->api->getUsername() === 'jsonrpc') {
            return 0;
        }

        return (int) $this->userSession->getId();
    }

    public function siteFor(mixed $siteId): ?array
    {
        $id = $this->positiveId($siteId);
        if ($id === 0 || $this->userId() === 0) {
            return null;
        }

        $site = $this->footfallSites->byId($id);
        return $site !== null && $this->projectFor($site['project_id']) !== 0 ? $site : null;
    }

    public function projectFor(mixed $projectId): int
    {
        $id = $this->positiveId($projectId);
        $userId = $this->userId();
        return $id !== 0 && $userId !== 0 && $this->projectModel->exists($id)
            && $this->projectPermissionModel->isUserAllowed($id, $userId) ? $id : 0;
    }

    public function sites(mixed $projectId): array
    {
        $id = $this->projectFor($projectId);
        if ($id === 0) {
            throw new AccessDeniedException();
        }

        return array_map(self::siteSummary(...), $this->footfallSites->forProject($id));
    }

    public function stats(mixed $siteId, mixed $range, int $now): array
    {
        $site = $this->requireStatsSite($siteId, $range);
        $id = (int) $site['id'];
        return [
            'site' => self::siteSummary($site),
            'range' => $range,
            'totals' => $this->footfallStats->totals($id, $range, $now),
            'series' => $this->footfallStats->series($id, $range, $now),
        ];
    }

    public function top(mixed $siteId, mixed $range, mixed $dimension, int $now): array
    {
        $site = $this->requireStatsSite($siteId, $range);
        if (!is_string($dimension) || !in_array($dimension, Stats::DIMS, true)) {
            throw new AccessDeniedException();
        }

        return [
            'site' => self::siteSummary($site),
            'range' => $range,
            'dimension' => $dimension,
            'rows' => $this->footfallStats->top((int) $site['id'], $range, $dimension, $now),
        ];
    }

    private function requireStatsSite(mixed $siteId, mixed $range): array
    {
        $site = $this->siteFor($siteId);
        if ($site === null || !is_string($range) || !in_array($range, Stats::RANGES, true)) {
            throw new AccessDeniedException();
        }

        return $site;
    }

    private function positiveId(mixed $id): int
    {
        if (is_string($id) && ctype_digit($id)) {
            $id = filter_var(ltrim($id, '0'), FILTER_VALIDATE_INT);
        }

        // PostgreSQL's project and site primary keys are signed 32-bit integers.
        $maxId = DB_DRIVER === 'pgsql' || DB_DRIVER === 'postgres' ? 2147483647 : PHP_INT_MAX;
        return is_int($id) && $id > 0 && $id <= $maxId ? $id : 0;
    }

    private static function siteSummary(array $site): array
    {
        return array_intersect_key($site, self::SITE_FIELDS);
    }
}
