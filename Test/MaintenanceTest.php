<?php

namespace Kanboard\Plugin\Footfall\Test;

use Kanboard\Plugin\Footfall\Model\Geo\Paths;
use Kanboard\Plugin\Footfall\Model\Geo\Sources;
use Kanboard\Plugin\Footfall\Model\Limits;
use Kanboard\Plugin\Footfall\Test\Support\FakeFetcher;
use Kanboard\Plugin\Footfall\Test\Support\MmdbBuilder;
use RuntimeException;
use Symfony\Component\Console\Tester\CommandTester;

require_once __DIR__.'/Support/FakeFetcher.php';
require_once __DIR__.'/Support/MmdbBuilder.php';

final class MaintenanceTest extends FootfallTestCase
{
    public function testMaintenanceTreatsAReplacedOpenLockAsBusy(): void
    {
        $paths = new Paths($this->container);
        $path = $paths->maintenanceLock();
        $lock = $paths->openLock($path);
        $this->assertIsResource($lock);
        $this->assertTrue(rename($path, $path.'.old'));
        $replacement = $paths->openLock($path);
        $this->assertIsResource($replacement);
        fclose($replacement);

        $this->container['footfallGeoPaths'] = new class ($paths, $lock) {
            public function __construct(private Paths $paths, private $lock)
            {
            }

            public function maintenanceLock(): string
            {
                return $this->paths->maintenanceLock();
            }

            public function openLock(string $path)
            {
                return $this->lock;
            }

            public function lockStillCurrent($stream, string $path): bool
            {
                return $this->paths->lockStillCurrent($stream, $path);
            }
        };
        $this->assertSame(['status' => 'done', 'summary' => 'busy'], $this->container['footfallMaintenance']->run(time() + 10));
        $this->assertFalse(is_resource($lock));
    }

    public function testMaintenanceReplacesHardLinkedLockBeforeWorking(): void
    {
        $paths = $this->container['footfallGeoPaths'];
        $lock = $paths->maintenanceLock();
        $this->assertTrue(mkdir(dirname($lock), 0700));
        $target = dirname($lock, 2).'/target';
        file_put_contents($target, 'preserve');
        $this->hardLink($target, $lock);

        $result = $this->container['footfallMaintenance']->run(time() + 10);

        $this->assertSame('done', $result['status']);
        $this->assertStringEndsWith('; country database: not installed', $result['summary']);
        $this->assertSame(1, lstat($lock)['nlink']);
        $this->assertSame('preserve', file_get_contents($target));
    }

    public function testRunRollsUpAndPrunes(): void
    {
        $now = time();
        $ts = $now - (Limits::RAW_DAYS + 1) * 86400;
        $day = (int) gmdate('Ymd', $ts);
        $site = $this->sites->create($this->project(), 'Website', 'example.com', $now);
        $this->pageView($site, $ts);
        $db = $this->container['db'];
        $this->assertTrue($db->table('footfall_salts')->insert(['day' => $day, 'salt' => str_repeat('a', 64)]));

        $result = $this->container['footfallMaintenance']->run(time() + 10);

        $this->assertSame(['status' => 'done', 'summary' => 'Rolled 1 site-days and pruned 1 site-days; country database: not installed'], $result);
        $this->assertTrue($this->container['footfallStats']->isRolled($site, $day));
        $this->assertFalse($db->table('footfall_events')->eq('site_id', $site)->exists());
        $this->assertFalse($db->table('footfall_salts')->eq('day', $day)->exists());
    }

    public function testChangedValidatorStartsAnUpdateAndFallbackDoesNotDownload(): void
    {
        $now = time();
        $dir = $this->container['footfallGeoDir'];
        $this->assertTrue(mkdir($dir, 0700));
        $live = $this->container['footfallGeoPaths']->live();
        MmdbBuilder::write($live, ['8.8.8.0/24' => 'US', '1.1.1.0/24' => 'AU'], buildEpoch: $now - 86400);
        $state = $this->container['footfallState'];
        $state->set('geo_active', 'dbip');
        $state->set('geo_state', json_encode(['status' => 'installed', 'live_source' => 'dbip', 'live_etag' => '"old"']));

        $fetcher = new FakeFetcher();
        $url = Sources::urls('dbip', $now)[0];
        $fetcher->files[$url] = ['body' => gzencode(file_get_contents($live)), 'etag' => '"new"', 'modified' => ''];
        $this->container['footfallFetcher'] = $fetcher;
        $this->container['footfallClock'] = $this->container->protect(static fn (): int => $now);

        $maintenance = $this->container['footfallMaintenance'];
        $result = $maintenance->run($now);
        $this->assertStringEndsWith('; country database: checking', $result['summary']);
        $this->assertSame([], $fetcher->calls);
        $result = $maintenance->run(time() + Limits::GEO_MIN_BUDGET);
        $this->assertSame('more', $result['status']);
        $this->assertStringEndsWith('; country database: installing (preflight)', $result['summary']);
        $this->assertSame('running', $this->container['footfallInstaller']->state()['status']);
        $this->assertSame(['head'], array_column($fetcher->calls, 'method'));
        $this->assertTrue($maintenance->claimPageRun($now));
        $this->assertFalse($maintenance->claimPageRun($now + 600));
        $this->assertTrue($maintenance->claimPageRun($now + 601));

        $result = $maintenance->run(time() + 10);
        $this->assertSame('done', $result['status']);
        $this->assertStringEndsWith('; country database: up to date', $result['summary']);
        $this->assertContains('download', array_column($fetcher->calls, 'method'));
        $this->assertSame('installed', $this->container['footfallInstaller']->state()['status']);
    }

    public function testHeldLockSkipsAllWorkAndThrowablesReportOnlyTheirClass(): void
    {
        $this->container['footfallStats'] = new class {
            public int $calls = 0;

            public function maintain(int $now, int $deadline): array
            {
                ++$this->calls;
                throw new RuntimeException('private detail');
            }
        };
        $maintenance = $this->container['footfallMaintenance'];
        $dir = $this->container['footfallGeoDir'];
        $this->assertTrue(mkdir($dir, 0700));
        $lock = fopen($dir.'/.maintain.lock', 'c');
        try {
            $this->assertTrue(flock($lock, LOCK_EX | LOCK_NB));
            $this->assertSame(['status' => 'done', 'summary' => 'busy'], $maintenance->run(time() + 10));
            $this->assertSame(0, $this->container['footfallStats']->calls);
        } finally {
            fclose($lock);
        }
        $this->assertSame(['status' => 'failed', 'summary' => RuntimeException::class], $maintenance->run(time() + 10));
        $this->assertSame(1, $this->container['footfallStats']->calls);
    }

    public function testAFailingWeeklyEmailDoesNotStopTheCountryCheck(): void
    {
        $this->container['footfallWeekly'] = new class {
            public function run(int $now): int
            {
                throw new RuntimeException('private detail');
            }
        };
        $result = $this->container['footfallMaintenance']->run(time() + 10);
        $this->assertSame('done', $result['status']);
        $this->assertStringEndsWith('; country database: not installed', $result['summary']);
        $this->assertStringNotContainsString('private detail', $result['summary']);
    }

    public function testMaintenanceReportsCheckingWhenAValidatorCheckWillBeRetried(): void
    {
        $now = time();
        $this->container['footfallClock'] = $this->container->protect(static fn (): int => $now);
        $paths = $this->container['footfallGeoPaths'];
        $this->assertTrue($paths->ensure());
        MmdbBuilder::write($paths->live(), ['8.8.8.0/24' => 'US']);
        $state = $this->container['footfallState'];
        $state->set('geo_active', 'dbip');
        $state->set('geo_state', json_encode(['status' => 'installed']));
        $fetcher = new FakeFetcher();
        $fetcher->statuses['head'][Sources::urls('dbip', $now)[0]] = 500;
        $this->container['footfallFetcher'] = $fetcher;

        $result = $this->container['footfallMaintenance']->run($now + 10);

        $this->assertSame(['head'], array_column($fetcher->calls, 'method'));
        $this->assertStringEndsWith('; country database: checking', $result['summary']);
    }

    public function testForemanAndCliRunMaintenance(): void
    {
        $jobs = [];
        $this->container['hook']->merge('foreman:jobs', $jobs);
        $this->assertCount(1, $jobs);
        $job = $jobs[0];
        $this->assertMatchesRegularExpression('/^[a-z0-9][a-z0-9:._-]{0,63}$/', $job['id']);
        $this->assertSame('footfall.maintain', $job['id']);
        $this->assertSame('Footfall', $job['plugin']);
        $this->assertSame('Roll up analytics and check the country database', $job['title']);
        $this->assertSame(3600, $job['interval']);
        $this->assertSame(10, $job['budget']);
        $this->assertIsCallable($job['run']);

        $this->container['footfallStats'] = new class {
            public function maintain(int $now, int $deadline): array
            {
                return ['status' => 'more', 'summary' => 'More to roll up'];
            }
        };
        $this->assertSame(['status' => 'more', 'summary' => 'More to roll up; country database: not installed'], $job['run'](time() + 10, 'web'));
        $command = new CommandTester($this->container['cli']->get('footfall:maintain'));
        $this->assertSame(0, $command->execute([]));
        $this->assertSame("More to roll up; country database: not installed\n", $command->getDisplay(true));
    }

    public function testForemanDisablesPageClaims(): void
    {
        $this->container['foreman'] = new \stdClass();
        $this->assertFalse($this->container['footfallMaintenance']->claimPageRun(time()));
        $this->assertSame('0', $this->container['footfallState']->get('maintain_at', '0'));
    }
}
