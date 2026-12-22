<?php

namespace Kanboard\Plugin\Footfall\Test;

use Kanboard\Core\Mail\Client;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Footfall\Model\Weekly;

final class WeeklyReportTest extends FootfallTestCase
{
    private int $projectId;
    private int $siteId;
    /** @var list<array{0: string, 1: string, 2: string, 3: string}> */
    private array $sent = [];
    private int $monday;

    protected function setUp(): void
    {
        parent::setUp();
        $mail = $this->createMock(Client::class);
        $mail->method('send')->willReturnCallback(function (string $email, string $name, string $subject, string $html): void {
            $this->sent[] = [$email, $name, $subject, $html];
        });
        $this->container['emailClient'] = $mail;

        $this->projectId = $this->project('Shop');
        $this->siteId = $this->sites->create($this->projectId, 'Demo <Shop>', 'shop.example', strtotime('2026-11-01 UTC'));
        $this->assertTrue($this->sites->updateOptions($this->projectId, $this->siteId, ['report_weekly' => 1]));

        $users = $this->container['userModel'];
        $manager = $users->create(['username' => 'boss', 'name' => 'Pat Boss', 'email' => 'boss@shop.example']);
        $member = $users->create(['username' => 'dev', 'email' => 'dev@shop.example']);
        $quiet = $users->create(['username' => 'nomail', 'email' => '']);
        $this->member($this->projectId, $manager, Role::PROJECT_MANAGER);
        $this->member($this->projectId, $member, Role::PROJECT_MEMBER);
        $this->member($this->projectId, $quiet, Role::PROJECT_MANAGER);

        $this->monday = strtotime('2026-12-21 09:00 UTC');
        // Last week (Mon 14 to Sun 20): three views from two visitors. The week before: one view.
        $this->hit(strtotime('2026-12-14 10:00 UTC'), 'a', '/pricing', 'news.example');
        $this->hit(strtotime('2026-12-14 10:01 UTC'), 'a', '/pricing', 'news.example');
        $this->hit(strtotime('2026-12-20 23:59 UTC'), 'b', '/<blog>', '');
        $this->hit(strtotime('2026-12-08 12:00 UTC'), 'c', '/', '');
        // This week's hit belongs to next Monday's email.
        $this->hit(strtotime('2026-12-21 08:00 UTC'), 'd', '/today', '');
    }

    public function testOnMondayManagersGetLastWeekOnce(): void
    {
        $this->assertSame(1, $this->container['footfallWeekly']->run($this->monday));
        $this->assertCount(1, $this->sent, 'Only managers with an address are written to.');
        [$email, $name, $subject, $html] = $this->sent[0];
        $this->assertSame(['boss@shop.example', 'Pat Boss'], [$email, $name]);
        $this->assertSame('Demo <Shop>: your week, 14–20 Dec 2026', $subject);
        $this->assertStringContainsString('Demo &lt;Shop&gt;', $html);
        $this->assertStringNotContainsString('Demo <Shop>', $html);
        $this->assertMatchesRegularExpression('~>3</td>.*?\+200%~s', $html, 'Views and the change from the week before.');
        $this->assertStringContainsString('/pricing', $html);
        $this->assertStringContainsString('/&lt;blog&gt;', $html);
        $this->assertStringContainsString('news.example', $html);
        $this->assertStringNotContainsString('/today', $html);
        $this->assertStringContainsString('site_id='.$this->siteId, $html, 'It links to the dashboard.');

        $this->assertSame(0, $this->container['footfallWeekly']->run($this->monday + 3600));
        $this->assertSame(0, $this->container['footfallWeekly']->run(strtotime('2026-12-24 09:00 UTC')));
        $this->assertCount(1, $this->sent, 'A week is reported once.');

        $this->container['footfallWeekly']->run(strtotime('2026-12-28 00:30 UTC'));
        $this->assertCount(2, $this->sent, 'The next week has its own email.');
        $this->assertStringContainsString('21–27 Dec 2026', $this->sent[1][2]);
    }

    public function testSwitchedOffDisabledOrSilentSitesSendNothing(): void
    {
        $this->assertTrue($this->sites->updateOptions($this->projectId, $this->siteId, ['report_weekly' => 0]));
        $this->assertSame(0, $this->container['footfallWeekly']->run($this->monday));

        $this->assertTrue($this->sites->updateOptions($this->projectId, $this->siteId, ['report_weekly' => 1]));
        $this->assertTrue($this->sites->setEnabled($this->projectId, $this->siteId, false));
        $this->assertSame(0, $this->container['footfallWeekly']->run($this->monday));

        $this->assertTrue($this->sites->setEnabled($this->projectId, $this->siteId, true));
        $this->assertSame(0, $this->container['footfallWeekly']->run(strtotime('2027-02-01 09:00 UTC')), 'No visits in either week: nothing to say.');
        $this->assertSame([], $this->sent);
    }

    public function testMaintenanceSendsIt(): void
    {
        $thisMonday = strtotime('monday this week 00:00 UTC', time());
        $this->hit($thisMonday - 2 * 86400, 'e', '/recent', '');
        $this->container['footfallMaintenance']->run(time() + 30);
        $this->assertCount(1, $this->sent);
        $this->assertStringContainsString('/recent', $this->sent[0][3]);
    }

    public function testSpansNameMonthsAndYearsOnlyWhenTheyChange(): void
    {
        $span = static fn (string $a, string $b): string => Weekly::span(strtotime($a.' UTC'), strtotime($b.' UTC'));
        $this->assertSame('14–20 Dec 2026', $span('2026-12-14', '2026-12-20'));
        $this->assertSame('30 Nov – 6 Dec 2026', $span('2026-11-30', '2026-12-06'));
        $this->assertSame('28 Dec 2026 – 3 Jan 2027', $span('2026-12-28', '2027-01-03'));
    }

    private function hit(int $ts, string $visitor, string $path, string $source): void
    {
        $this->assertTrue($this->container['db']->table('footfall_events')->insert([
            'site_id' => $this->siteId, 'ts' => $ts, 'day' => (int) gmdate('Ymd', $ts),
            'visitor' => str_repeat($visitor, 32), 'visit' => str_repeat($visitor, 16), 'kind' => 0,
            'path' => $path, 'name' => '', 'source' => $source, 'device' => 'desktop', 'browser' => 'Firefox', 'country' => '',
        ]));
    }
}
