<?php

namespace Kanboard\Plugin\Footfall\Model;

use Kanboard\Core\Base;
use Kanboard\Core\Security\Role;

/**
 * The weekly email: on or after Monday (UTC), each site with the switch on sends its project managers last
 * week's figures beside the week before, the top pages and sources, and a link to the dashboard. Each week is
 * claimed in footfall_state before anything is sent, so two maintenance runs never send it twice.
 */
final class Weekly extends Base
{
    private const DAY = 86400;
    public const SITES_PER_RUN = 10;
    public const TOP = 5;

    /** Sends what is due and returns how many emails went out. */
    public function run(int $now): int
    {
        $thisMonday = intdiv($now, self::DAY) * self::DAY - ((int) gmdate('N', $now) - 1) * self::DAY;
        $week = $thisMonday - 7 * self::DAY;
        $sites = $this->db->table('footfall_sites')->eq('report_weekly', 1)->eq('enabled', 1)->asc('id')->findAll();
        $state = $this->footfallState;
        $sent = $handled = 0;
        foreach ($sites as $site) {
            if ($handled >= self::SITES_PER_RUN) {
                break;
            }
            $key = 'weekly_'.(int) $site['id'];
            $last = $state->get($key, '0');
            if ((int) $last >= $week || !$state->compareAndSet($key, $last, (string) $week, missing: '0')) {
                continue;
            }
            $handled++;
            $sent += $this->send($site, $week, $now);
        }
        return $sent;
    }

    private function send(array $site, int $week, int $now): int
    {
        $id = (int) $site['id'];
        $q = Query::fromRequest($id, ['range' => 'custom', 'from' => gmdate('Y-m-d', $week), 'to' => gmdate('Y-m-d', $week + 6 * self::DAY)], $now);
        $report = $this->footfallReport;
        $totals = $report->summary($q);
        $before = $report->summary($q->previous());
        if ($totals['views'] === 0 && $before['views'] === 0) {
            return 0;
        }
        $recipients = $this->managers((int) $site['project_id']);
        if ($recipients === []) {
            return 0;
        }

        $span = self::span($week, $week + 6 * self::DAY);
        $subject = $site['name'].': '.t('your week, %s', $span);
        $html = $this->template->render('Footfall:email/weekly', [
            'site' => $site,
            'span' => $span,
            'totals' => $totals,
            'before' => $before,
            'pages' => $report->top($q, 'path', self::TOP),
            'sources' => $report->top($q, 'source', self::TOP),
            'url' => $this->helper->url->to('FootfallController', 'show', ['plugin' => 'Footfall', 'project_id' => (int) $site['project_id'], 'site_id' => $id, 'range' => 'custom', 'from' => gmdate('Y-m-d', $week), 'to' => gmdate('Y-m-d', $week + 6 * self::DAY), 'compare' => 'prev'], '', true),
        ]);
        foreach ($recipients as $user) {
            $this->emailClient->send($user['email'], $user['name'] ?: $user['username'], $subject, $html);
        }
        return count($recipients);
    }

    /** Active project managers, directly or through a group, who have an address. */
    private function managers(int $projectId): array
    {
        $ids = [];
        foreach ([$this->projectUserRoleModel->getUsers($projectId), $this->projectGroupRoleModel->getUsers($projectId)] as $members) {
            foreach ($members as $member) {
                if ($member['role'] === Role::PROJECT_MANAGER) {
                    $ids[(int) $member['id']] = true;
                }
            }
        }
        if ($ids === []) {
            return [];
        }
        return $this->db->table('users')->columns('id', 'username', 'name', 'email')
            ->in('id', array_keys($ids))->eq('is_active', 1)->neq('email', '')->notNull('email')->asc('id')->findAll();
    }

    /** "14–20 Dec 2026", "28 Nov – 4 Dec 2026" or "29 Dec 2026 – 4 Jan 2027". */
    public static function span(int $from, int $to): string
    {
        return match (true) {
            gmdate('Y-m', $from) === gmdate('Y-m', $to) => gmdate('j', $from).'–'.gmdate('j M Y', $to),
            gmdate('Y', $from) === gmdate('Y', $to) => gmdate('j M', $from).' – '.gmdate('j M Y', $to),
            default => gmdate('j M Y', $from).' – '.gmdate('j M Y', $to),
        };
    }
}
