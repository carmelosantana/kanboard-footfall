<?php

namespace Kanboard\Plugin\Footfall\Model;

use InvalidArgumentException;
use JsonRPC\Exception\AccessDeniedException;
use Kanboard\Core\Base;

/** Local handlers for mcp-tools.json. McpServer has signed the caller in; every handler still checks access itself. */
final class McpFootfall extends Base
{
    public function listSites(array $args): array
    {
        return ['sites' => $this->footfallAccess->sites($args['project_id'])];
    }

    public function siteSetup(array $args): array
    {
        return $this->setup($this->footfallAccess->viewSite($args['site_id']));
    }

    public function siteSummary(array $args): array
    {
        $compare = $args['compare'] ?? null;
        if ($compare !== null && !in_array($compare, Query::COMPARE, true)) {
            throw new InvalidArgumentException('compare is prev (the span just before) or yoy (the same span a year earlier).');
        }
        return $this->footfallAccess->stats($args['site_id'], $args['range'] ?? '7d', time(), $compare, self::filters($args));
    }

    public function siteTop(array $args): array
    {
        return $this->footfallAccess->top($args['site_id'], $args['range'] ?? '7d', $args['dimension'] ?? 'path', time(), self::filters($args));
    }

    /** @return array<string, string> */
    private static function filters(array $args): array
    {
        $filters = $args['filters'] ?? [];
        if (!is_array($filters)) {
            throw new InvalidArgumentException('filters is an object of dimension and value.');
        }
        foreach ($filters as $dim => $value) {
            if (!is_string($dim) || !isset(Query::FILTERS[$dim])) {
                throw new InvalidArgumentException('Unknown filter '.json_encode($dim).'. Use one of: '.implode(', ', array_keys(Query::FILTERS)).'.');
            }
            if (!is_string($value) || strlen($value) > Limits::PATH_MAX) {
                throw new InvalidArgumentException('Filter '.$dim.' needs a string of at most '.Limits::PATH_MAX.' bytes.');
            }
        }
        return $filters;
    }

    public function createSite(array $args): array
    {
        $project = $this->footfallAccess->manageProject($args['project_id'], 'save');
        $id = $this->footfallSites->create($project, $args['name'], $args['domain'], time());
        if ($id === 0) {
            $this->refuse($project, $args['name'], $args['domain']);
        }
        return $this->setup($this->footfallAccess->viewSite($id));
    }

    public function updateSite(array $args): array
    {
        $site = $this->footfallAccess->manageSite($args['site_id'], 'update');
        if (!isset($args['name']) && !isset($args['domain'])) {
            throw new InvalidArgumentException('Send a name, a domain or both.');
        }
        $project = (int) $site['project_id'];
        $id = (int) $site['id'];
        $name = $args['name'] ?? $site['name'];
        $domain = $args['domain'] ?? $site['domain'];
        if (!$this->footfallSites->update($project, $id, $name, $domain)) {
            $this->refuse($project, $name, $domain, $id);
        }
        return $this->setup($this->footfallAccess->viewSite($id));
    }

    public function pauseSite(array $args): array
    {
        return $this->setEnabled($args['site_id'], false);
    }

    public function resumeSite(array $args): array
    {
        return $this->setEnabled($args['site_id'], true);
    }

    public function removeSite(array $args): array
    {
        $site = $this->footfallAccess->manageSite($args['site_id'], 'remove');
        if (!$this->footfallSites->remove((int) $site['project_id'], (int) $site['id'])) {
            throw new AccessDeniedException();
        }
        return ['removed' => true, 'site' => Access::siteSummary($site)];
    }

    public function countryStatus(): array
    {
        $this->footfallAccess->requireAdmin();
        return $this->countries();
    }

    public function chooseCountrySource(array $args): array
    {
        $this->footfallAccess->requireAdmin();
        if (!$this->footfallInstaller->choose($args['source'], install: true)) {
            $this->refuseBusy();
        }
        return $this->countries();
    }

    public function retryCountryInstall(): array
    {
        $this->footfallAccess->requireAdmin();
        if ($this->footfallInstaller->state()['status'] !== 'failed') {
            throw new InvalidArgumentException('There is no failed install to retry. Use choose to start one.');
        }
        if ($this->footfallInstaller->start(resume: true)['status'] === 'failed') {
            $this->refuseBusy();
        }
        return $this->countries();
    }

    public function continueCountryInstall(): array
    {
        $this->footfallAccess->requireAdmin();
        $this->footfallInstaller->tick(time() + Limits::GEO_TICK_SECONDS);
        return $this->countries();
    }

    private function setEnabled(mixed $siteId, bool $enabled): array
    {
        $site = $this->footfallAccess->manageSite($siteId, 'toggle');
        if (!$this->footfallSites->setEnabled((int) $site['project_id'], (int) $site['id'], $enabled)) {
            throw new AccessDeniedException();
        }
        return $this->setup($this->footfallAccess->viewSite($siteId));
    }

    private function setup(array $site): array
    {
        $arrival = $this->footfallStats->arrival($site, time());
        $tag = $this->helper->footfall->tag($site);
        return [
            'site' => Access::siteSummary($site),
            'state' => $arrival['state'],
            'hint' => $this->helper->footfall->arrivalHint($site, $arrival),
            'tag' => $tag,
            'tag_blocked' => $tag === '' ? 'application_url' : '',
            'accepted_hosts' => [$site['domain'], 'www.'.$site['domain']],
            'last_hit_at' => $arrival['last_hit_at'],
            'hits_24h' => $arrival['hits_24h'],
            // An empty PHP array would reach the client as a JSON list.
            'dropped_7d' => $arrival['dropped_7d'] ?: new \stdClass(),
            'events' => ['script' => "footfall('signup')", 'attribute' => 'data-footfall-event="signup"'],
            'retention' => [
                'raw_days' => Limits::RAW_DAYS,
                'drop_days' => Limits::DROP_DAYS,
                'daily_totals' => 'until the site is removed',
            ],
        ];
    }

    private function countries(): array
    {
        return $this->helper->footfall->geoStatus($this->footfallInstaller->state());
    }

    private function refuse(int $project, string $name, string $domain, ?int $site = null): never
    {
        $reason = $this->footfallSites->refusal($project, $name, $domain, $site);
        throw new InvalidArgumentException($reason ?: 'The site could not be saved. Try again.');
    }

    private function refuseBusy(): never
    {
        throw new InvalidArgumentException(
            "Another country database task is running, or Kanboard's data folder is not writable. Try again in a moment."
        );
    }
}
