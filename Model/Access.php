<?php

namespace Kanboard\Plugin\Footfall\Model;

use JsonRPC\Exception\AccessDeniedException;
use Kanboard\Core\Base;
use Kanboard\Plugin\Footfall\Model\Geo\Sources;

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

    public function viewSite(mixed $siteId): array
    {
        return $this->siteFor($siteId) ?? throw new AccessDeniedException();
    }

    /** Applies the project access map's rule for a FootfallSiteController action. */
    public function manageProject(mixed $projectId, string $action): int
    {
        // Core grants administrators access to projects that do not exist, so check the project first.
        $id = $this->projectFor($projectId);
        if ($id === 0 || !$this->helper->user->hasProjectAccess('FootfallSiteController', $action, $id)) {
            throw new AccessDeniedException();
        }

        return $id;
    }

    public function manageSite(mixed $siteId, string $action): array
    {
        $site = $this->viewSite($siteId);
        $this->manageProject($site['project_id'], $action);
        return $site;
    }

    public function requireAdmin(): void
    {
        if ($this->userId() === 0 || !$this->userSession->isAdmin()) {
            throw new AccessDeniedException();
        }
    }

    public function sites(mixed $projectId): array
    {
        $id = $this->projectFor($projectId);
        if ($id === 0) {
            throw new AccessDeniedException();
        }

        return array_map(self::siteSummary(...), $this->footfallSites->forProject($id));
    }

    /**
     * A site's figures over a range. With a comparison or filters they come from the visit-aware report (visits,
     * bounce rate, time and events too) and the comparison carries the change in percent.
     */
    public function stats(mixed $siteId, mixed $range, int $now, ?string $compare = null, array $filters = []): array
    {
        $site = $this->requireStatsSite($siteId, $range);
        $id = (int) $site['id'];
        if ($compare !== null || $filters !== []) {
            $report = $this->footfallReport;
            $q = Query::fromRequest($id, ['range' => $range, 'f' => $filters, 'compare' => $compare ?? ''], $now);
            $totals = $report->summary($q);
            $out = [
                'site' => self::siteSummary($site),
                'range' => $range,
                'totals' => $totals,
                'series' => array_map(static fn (array $row): array => ['label' => $row['label'], 'views' => $row['views'], 'visitors' => $row['visitors'], 'visits' => $row['visits']],
                    $report->series($q)),
            ];
            if ($filters !== []) {
                $out['filters'] = $filters;
            }
            $before = $q->comparison();
            if ($compare !== null && $before !== null) {
                $then = $report->summary($before);
                $change = [];
                foreach (['views', 'visitors', 'visits', 'events', 'bounce_rate', 'visit_seconds'] as $key) {
                    $change[$key] = $then[$key] == 0 ? null : round(100 * ($totals[$key] - $then[$key]) / $then[$key], 1);
                }
                $out['compare'] = ['mode' => $compare] + $then + ['from' => gmdate('Y-m-d', $before->start), 'to' => gmdate('Y-m-d', $before->end), 'change' => $change];
            }
            return $out;
        }
        return [
            'site' => self::siteSummary($site),
            'range' => $range,
            'totals' => $this->footfallStats->totals($id, $range, $now),
            'series' => $this->footfallStats->series($id, $range, $now),
        ];
    }

    public function top(mixed $siteId, mixed $range, mixed $dimension, int $now, array $filters = []): array
    {
        $site = $this->requireStatsSite($siteId, $range);
        if (!is_string($dimension) || !in_array($dimension, Stats::DIMS, true)) {
            throw new AccessDeniedException();
        }
        if ($filters !== []) {
            $q = Query::fromRequest((int) $site['id'], ['range' => $range, 'f' => $filters], $now);
            return [
                'site' => self::siteSummary($site),
                'range' => $range,
                'dimension' => $dimension,
                'filters' => $filters,
                'rows' => array_map(static fn (array $r): array => ['label' => $r['label'], 'views' => $r['views'], 'visitors' => $r['visitors'], 'visits' => $r['visits']],
                    $this->footfallReport->top($q, $dimension)),
            ];
        }

        $attribution = $dimension === 'country' ? Sources::attribution($this->footfallState->get('geo_active', 'off')) : [];
        return [
            'site' => self::siteSummary($site),
            'range' => $range,
            'dimension' => $dimension,
            'rows' => $this->footfallStats->top((int) $site['id'], $range, $dimension, $now),
        ] + ($attribution === [] ? [] : ['attribution' => $attribution]);
    }

    private function requireStatsSite(mixed $siteId, mixed $range): array
    {
        $site = $this->viewSite($siteId);
        if (!is_string($range) || !in_array($range, Stats::RANGES, true)) {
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

    public static function siteSummary(array $site): array
    {
        return array_intersect_key($site, self::SITE_FIELDS);
    }
}
