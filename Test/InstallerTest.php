<?php

namespace Kanboard\Plugin\Footfall\Test;

use Kanboard\Plugin\Footfall\Model\Geo\Installer;
use Kanboard\Plugin\Footfall\Model\Geo\Paths;
use Kanboard\Plugin\Footfall\Model\Geo\Sources;
use Kanboard\Plugin\Footfall\Model\Limits;
use Kanboard\Plugin\Footfall\Model\State;
use Kanboard\Plugin\Footfall\Test\Support\FakeFetcher;
use Kanboard\Plugin\Footfall\Test\Support\MmdbBuilder;

require_once __DIR__.'/Support/MmdbBuilder.php';

final class InstallerTest extends FootfallTestCase
{
    private const CURRENT = 'https://download.db-ip.com/free/dbip-country-lite-2026-12.mmdb.gz';
    private const PREVIOUS = 'https://download.db-ip.com/free/dbip-country-lite-2026-11.mmdb.gz';
    private const SAPICS = 'https://github.com/sapics/ip-location-db/releases/download/latest/user-country.mmdb';
    private const CHECKSUM = 'https://github.com/sapics/ip-location-db/releases/download/checksum/user-country.mmdb.sha256';

    private Installer $installer;
    private Paths $paths;
    private State $store;
    private FakeFetcher $fetcher;
    private int $now = 1797206400;
    private string $fixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixture = $this->geoFixtureDir();
        $this->container['footfallGeoDir'] = $this->fixture.'/geo';
        $this->installer = new Installer($this->container);
        require_once __DIR__.'/Support/FakeFetcher.php';
        $this->fetcher = new FakeFetcher();
        $this->fetcher->afterDownload = function (int $seconds): void {
            $this->now += $seconds;
        };
        $this->container['footfallFetcher'] = $this->fetcher;
        $this->container['footfallClock'] = $this->container->protect(fn (): int => $this->now);
        $this->paths = $this->container['footfallGeoPaths'];
        $this->store = $this->container['footfallState'];
    }

    public function testExistingGeoFolderIsMadePrivate(): void
    {
        $this->assertTrue(mkdir($this->paths->dir(), 0700));
        $this->assertTrue(chmod($this->paths->dir(), 0777));
        $this->assertTrue($this->paths->ensure());
        $this->assertSame(0700, fileperms($this->paths->dir()) & 0777);
    }

    public function testPreflightDiscardsSymlinkedPartWithoutFollowingIt(): void
    {
        $this->assertTrue($this->paths->ensure());
        $target = $this->fixture.'/untouched';
        file_put_contents($target, 'preserve');
        $this->assertTrue(symlink($target, $this->paths->part()));

        $this->serve(self::CURRENT, gzencode($this->database()));
        $this->installer->start();
        $state = $this->tick();
        $this->assertSame('download', $state['step']);
        $this->assertFalse(is_link($this->paths->part()));
        $this->assertSame('preserve', file_get_contents($target));
    }

    public function testInstallerReplacesHardLinkedLockBeforeWorking(): void
    {
        $this->assertTrue(mkdir($this->paths->dir(), 0777));
        $this->assertTrue(chmod($this->paths->dir(), 0777));
        $target = $this->fixture.'/target';
        file_put_contents($target, 'preserve');
        $this->hardLink($target, $this->paths->lock());

        $this->begin(gzencode($this->database()));
        $this->assertSame(0700, fileperms($this->paths->dir()) & 0777);
        $this->assertSame(1, lstat($this->paths->lock())['nlink']);
        $this->assertSame('preserve', file_get_contents($target));
    }

    public function testInstallerRestartsDownloadWhenPartIsHardLinked(): void
    {
        $body = gzencode($this->database());
        $this->begin($body);
        $target = $this->fixture.'/target';
        $prefix = substr($body, 0, 12);
        file_put_contents($target, $prefix);
        $this->hardLink($target, $this->paths->part());
        $this->assertSame('"a"', $this->privateState()['etag']);

        $this->assertSame('decompress', $this->tick()['step']);
        $this->assertSame(['method' => 'download', 'url' => self::CURRENT, 'offset' => 0], end($this->fetcher->calls));
        $this->assertSame($prefix, file_get_contents($target));
        $this->assertSame('installed', $this->finish()['status']);
    }

    public function testRefusesSymlinkedGeoParent(): void
    {
        $target = $this->fixture.'/target';
        $parent = $this->fixture.'/footfall';
        $this->assertTrue(mkdir($target));
        $this->assertTrue(symlink($target, $parent));
        $this->container['footfallGeoDir'] = $parent.'/geo';
        $this->assertFalse($this->paths->ensure());
        $this->assertFalse(is_dir($target.'/geo'));
    }

    public function testFullInstallAndFallback(): void
    {
        $this->assertSame('dbip', $this->installer->state()['selected']);
        $this->assertInstanceOf(Installer::class, $this->container['footfallInstaller']);
        $body = $this->database();
        $this->serve(self::PREVIOUS, gzencode($body));
        $this->assertSame('preflight', $this->installer->start()['step']);
        foreach (['download', 'decompress', 'verify', 'activate'] as $step) {
            $this->assertSame($step, $this->tick()['step']);
            $this->assertFileDoesNotExist($this->paths->live());
        }
        $state = $this->tick();
        $this->assertSame('installed', $state['status']);
        $this->assertSame('dbip', $state['active']);
        $this->assertSame('dbip', $this->store->get('geo_active'));
        $this->assertSame($body, file_get_contents($this->paths->live()));
        $this->assertSame('US', $this->container['footfallLookup']->country('8.8.8.8'));
        $this->assertSame([self::CURRENT, self::PREVIOUS, self::PREVIOUS], array_column($this->fetcher->calls, 'url'));
    }

    public function testDownloadResumesAfterTimeoutAndRetriesAfterZeroByteFailure(): void
    {
        $this->begin(gzencode($this->database()));
        $this->fetcher->cut = 12;
        $this->fetcher->timeout = true;
        $state = $this->tick();
        $this->assertSame('running', $state['status']);
        $this->assertSame(12, $state['bytes']);
        $this->fetcher->cut = 0;
        $this->assertSame('failed', $this->tick()['status']);
        $this->assertSame(12, filesize($this->paths->part()));
        $this->installer->start();
        $this->assertSame('download', $this->tick()['step']);
        $this->fetcher->cut = null;
        $this->fetcher->timeout = false;
        $this->assertSame('decompress', $this->tick()['step']);
        $this->assertSame(12, end($this->fetcher->calls)['offset']);
        $this->assertSame('installed', $this->finish()['status']);
    }

    public function testWrongRangeAndOversizePartAreDeleted(): void
    {
        $body = gzencode($this->database());
        $this->begin($body);
        file_put_contents($this->paths->part(), substr($body, 0, 12));
        $this->fetcher->wrongStart = 2;
        $this->assertSame('failed', $this->tick()['status']);
        $this->assertFileDoesNotExist($this->paths->part());

        $this->begin($body);
        $part = fopen($this->paths->part(), 'wb');
        ftruncate($part, Limits::GEO_DOWNLOAD_MAX + 1);
        fclose($part);
        $this->assertSame('failed', $this->tick()['status']);
        $this->assertFileDoesNotExist($this->paths->part());
    }

    public function testInterruptedTransfersKeepProgressUnlessTheSizeLimitAbortedTheWrite(): void
    {
        $body = gzencode($this->database());
        $this->begin($body);
        $this->fetcher->cut = 12;
        $this->fetcher->timeout = true;
        $this->assertSame(12, $this->tick()['bytes']);
        $this->fetcher->timeout = false;
        foreach ([0, 503] as $index => $status) {
            $this->fetcher->cutStatus = $status;
            $state = $this->tick();
            $this->assertSame('running', $state['status'], 'Transfer status '.$status);
            $this->assertSame('download', $state['step']);
            $this->assertSame(12 * ($index + 2), $state['bytes']);
            $this->assertSame(substr($body, 0, $state['bytes']), file_get_contents($this->paths->part()));
        }

        $this->fetcher->aborted = true;
        $this->assertSame('failed', $this->tick()['status']);
        $this->assertFileDoesNotExist($this->paths->part());
    }

    public function testChangedValidatorRestartsFromByteZeroAndUsesNewLength(): void
    {
        $this->begin(gzencode($this->database()));
        $this->fetcher->cut = 12;
        $this->fetcher->timeout = true;
        $this->assertSame(12, $this->tick()['bytes']);
        $body = $this->database('CA', type: 'A Different Country Database');
        $this->serve(self::CURRENT, gzencode($body), '"b"');
        $this->fetcher->cut = null;
        $this->fetcher->timeout = false;
        $this->assertSame(12, $this->installer->state()['bytes']);
        $this->assertSame('installed', $this->finish()['status']);
        $this->assertSame(
            [['head', 0], ['download', 0], ['download', 12], ['head', 0], ['download', 0]],
            array_map(static fn (array $call): array => [$call['method'], $call['offset']], $this->fetcher->calls)
        );
        $this->assertSame($body, file_get_contents($this->paths->live()));
        $this->assertSame('"b"', $this->privateState()['live_etag']);
    }

    public function testCompletePartAndPostRenameRecoveryDoNotFetch(): void
    {
        $body = $this->database();
        $compressed = gzencode($body);
        $this->begin($compressed);
        file_put_contents($this->paths->part(), $compressed);
        $this->assertSame('decompress', $this->tick()['step']);
        $this->assertSame('verify', $this->tick()['step']);
        $this->assertSame('activate', $this->tick()['step']);
        $this->assertSame(hash('sha256', $body), $this->privateState()['sha256']);
        $this->assertTrue(rename($this->paths->candidate(), $this->paths->live()));
        $this->assertSame('installed', $this->tick()['status']);
        $this->assertCount(1, $this->fetcher->calls);
        $this->assertFileDoesNotExist($this->paths->part());
    }

    public function testActivationRenameFailurePreservesLiveAndGenuineRollback(): void
    {
        $live = $this->installDbip();
        $this->assertTrue($this->installer->choose('sapics'));
        $candidate = $this->database('CA', epoch: 1764547201);
        $this->serveSapics($candidate);
        $this->container['footfallActivateRename'] = $this->container->protect(
            static fn (string $from, string $to): bool => false
        );
        $this->installer->start();
        $state = $this->finish();
        $this->assertSame('failed', $state['status']);
        $this->assertFalse($state['has_prev']);
        $this->assertFileDoesNotExist($this->paths->previousCopy());
        $this->assertSame($live, file_get_contents($this->paths->live()));

        unset($this->container['footfallActivateRename']);
        $this->installer->start();
        $this->assertSame('installed', $this->finish()['status']);
        $this->assertSame($live, file_get_contents($this->paths->prev()));
        $before = $this->privateState();
        $this->serveSapics($this->database('GB', epoch: 1764547202));
        $this->container['footfallActivateRename'] = $this->container->protect(
            static fn (string $from, string $to): bool => false
        );
        $this->installer->start();
        $state = $this->finish();
        $this->assertSame('failed', $state['status']);
        $this->assertTrue($state['has_prev']);
        $this->assertSame($candidate, file_get_contents($this->paths->live()));
        $this->assertSame($live, file_get_contents($this->paths->prev()));
        $this->assertSame($before['prev_source'], $this->privateState()['prev_source']);
        $this->assertFileDoesNotExist($this->paths->rollbackTemp());
        $this->assertTrue($this->installer->rollback());
        $this->assertSame('dbip', $this->installer->state()['active']);
    }

    public function testVerificationFailuresPreserveLiveDatabase(): void
    {
        $live = $this->installDbip();
        $this->assertTrue($this->installer->choose('sapics'));
        $this->assertSame('dbip', $this->installer->state()['active']);
        foreach ([
            [$this->database(), false],
            [$this->database(type: 'Test-City'), true],
            [$this->database(epoch: 1764547199), true],
            [$this->database(''), true],
            [$this->database(other: ''), true],
            [$this->database(epoch: $this->now + 100000), true],
        ] as [$candidate, $validChecksum]) {
            $this->serveSapics($candidate, $validChecksum);
            $this->installer->start();
            $state = $this->finish();
            $this->assertSame('failed', $state['status']);
            $this->assertSame('verify', $state['step']);
            $this->assertSame('dbip', $state['active']);
            $this->assertSame($live, file_get_contents($this->paths->live()));
            $this->assertFileDoesNotExist($this->paths->part());
            $this->assertFileDoesNotExist($this->paths->candidate());
        }
    }

    public function testVerificationBoundsDecodedValuesAndCanSkipUnrelatedFields(): void
    {
        $this->installDbip();
        $this->assertTrue($this->installer->choose('sapics'));
        $path = $this->fixture.'/wide.mmdb';
        $country = [];
        for ($index = 0; $index < 64; ++$index) {
            $country['field'.$index] = false;
        }
        $country['iso_code'] = 'US';
        MmdbBuilder::write($path, ['8.8.8.0/24' => ['country' => $country], '1.1.1.0/24' => 'AU']);
        $this->serveSapics(file_get_contents($path));
        $this->installer->start();
        $this->assertSame('failed', $this->finish()['status']);

        $skipped = array_fill(0, 80, false);
        MmdbBuilder::write($path, [
            '8.8.8.0/24' => ['irrelevant' => $skipped, 'country' => ['iso_code' => 'US']],
            '1.1.1.0/24' => 'AU',
        ]);
        $this->serveSapics(file_get_contents($path));
        $this->installer->start();
        $this->assertSame('installed', $this->finish()['status']);
    }

    public function testGzipOutputCapAndInvalidGzip(): void
    {
        $fixture = $this->fixture.'/oversize.gz';
        $gzip = gzopen($fixture, 'wb');
        $chunk = str_repeat("\0", 1024 * 1024);
        for ($i = 0; $i <= intdiv(Limits::GEO_OUTPUT_MAX, strlen($chunk)); ++$i) {
            gzwrite($gzip, $chunk);
        }
        gzclose($gzip);
        foreach ([file_get_contents($fixture), 'Not a gzip file', substr(gzencode($this->database()), 0, -5)] as $body) {
            $this->begin($body);
            $this->assertSame('decompress', $this->tick()['step']);
            $state = $this->tick();
            $this->assertSame('failed', $state['status']);
            $this->assertSame('decompress', $state['step']);
            $this->assertFileDoesNotExist($this->paths->part());
            $this->assertFileDoesNotExist($this->paths->candidate());
        }
    }

    public function testLockContentionLeavesStateAndFilesAlone(): void
    {
        $this->begin(gzencode($this->database()));
        $this->fetcher->calls = [];
        $expected = $this->installer->state();
        $second = new Installer($this->container);
        $lock = fopen($this->paths->lock(), 'c');
        $this->assertTrue(flock($lock, LOCK_EX | LOCK_NB));
        try {
            $this->assertSame($expected, $second->tick($this->now + 8));
            $this->assertFalse($second->choose('header'));
            $second->remove();
            $this->assertSame($expected, $second->state());
            $this->assertSame([], $this->fetcher->calls);
        } finally {
            fclose($lock);
        }
    }

    public function testSourceSelectionRollbackAndRemove(): void
    {
        $first = $this->installDbip();
        $this->assertTrue($this->installer->choose('header'));
        $this->assertSame('header', $this->installer->state()['active']);
        $this->assertTrue($this->installer->choose('sapics'));
        $this->assertSame('header', $this->installer->state()['active']);

        $second = $this->database('CA', 1764547201);
        $this->serveSapics($second);
        $this->installer->start();
        $this->assertSame('sapics', $this->finish()['active']);
        $this->assertSame($first, file_get_contents($this->paths->prev()));
        $this->assertTrue($this->installer->rollback());
        $this->assertSame('dbip', $this->installer->state()['active']);
        $this->assertSame($first, file_get_contents($this->paths->live()));
        $this->assertSame($second, file_get_contents($this->paths->prev()));
        $lookup = $this->container['footfallLookup'];
        $this->assertSame('US', $lookup->country('8.8.8.8'));
        $this->assertTrue($this->installer->rollback());
        $this->assertSame('sapics', $this->installer->state()['active']);
        $this->assertSame('CA', $lookup->country('8.8.8.8'));
        $this->installer->remove();
        $state = $this->installer->state();
        $this->assertSame('off', $state['selected']);
        $this->assertSame('off', $state['active']);
        $this->assertFalse($state['has_live']);
        $this->assertFalse($state['has_prev']);
    }

    public function testUpdateChecksDailyAndUsesActiveSourceAfterFailedInstall(): void
    {
        $this->installDbip();
        $this->fetcher->calls = [];
        $this->now += 86399;
        $this->assertSame('installed', $this->installer->checkForUpdate()['status']);
        $this->assertSame([], $this->fetcher->calls);
        ++$this->now;
        $this->serve(self::CURRENT, gzencode('bad'), '"b"');
        $this->assertSame('preflight', $this->installer->checkForUpdate()['step']);
        $this->assertSame('failed', $this->finish()['status']);
        $this->assertSame(1, $this->privateState()['failures']);
        $this->assertSame($this->now + 3600, $this->privateState()['retry_at']);

        $this->assertTrue($this->installer->choose('sapics'));
        $this->now += 86400;
        $this->fetcher->statuses['head'][self::CURRENT] = 404;
        $this->assertSame('failed', $this->installer->checkForUpdate()['status']);
        $this->assertSame(self::CURRENT, end($this->fetcher->calls)['url']);
        $this->assertSame($this->now, $this->installer->state()['checked_at']);
        $this->assertSame(0, $this->privateState()['failures']);
        $this->fetcher->statuses['head'][self::CURRENT] = 500;
        foreach ([3600, 21600, 86400, 86400] as $index => $delay) {
            $count = count($this->fetcher->calls);
            $this->installer->checkForUpdate();
            $this->assertCount($count, $this->fetcher->calls);
            $this->installer->checkForUpdate(true);
            $this->assertCount($count + 1, $this->fetcher->calls);
            $this->assertSame($index + 1, $this->privateState()['failures']);
            $this->assertSame($this->now + $delay, $this->privateState()['retry_at']);
        }
    }

    public function testRollbackSkipsTheReplacedValidatorUntilAChangedReleaseOrManualInstall(): void
    {
        foreach (['etag', 'modified'] as $validator) {
            $this->installer->remove();
            $this->assertTrue($this->installer->choose('dbip'));
            $first = $this->database();
            $second = $this->database('CA', 1764547201);
            $third = $this->database('GB', 1764547202);
            foreach ([$first, $second] as $index => $body) {
                $this->serveDbipWithValidator($body, $validator, $index);
                $this->installer->start();
                $this->assertSame('installed', $this->finish()['status']);
            }

            $this->assertTrue($this->installer->rollback());
            $this->assertSame($first, file_get_contents($this->paths->live()));
            if ($validator === 'etag') {
                $this->fetcher->files[self::CURRENT]['modified'] = 'Tue, 15 Dec 2026 00:00:00 GMT';
            }
            foreach ([true, false] as $force) {
                $this->now += $force ? 0 : 86400;
                $count = count($this->fetcher->calls);
                $state = $this->installer->checkForUpdate($force);
                $this->assertSame('installed', $state['status']);
                $this->assertSame($this->now, $state['checked_at']);
                $this->assertCount($count + 1, $this->fetcher->calls);
            }

            $this->assertSame('preflight', $this->installer->start()['step']);
            $this->assertSame('', $this->privateState()['skip_etag']);
            $this->assertSame('', $this->privateState()['skip_modified']);
            $this->assertSame('installed', $this->finish()['status']);
            $this->assertSame($second, file_get_contents($this->paths->live()));
            $this->assertTrue($this->installer->rollback());

            $this->serveDbipWithValidator($third, $validator, 2);
            $this->now += 86400;
            $this->assertSame('preflight', $this->installer->checkForUpdate()['step']);
            $this->assertSame('', $this->privateState()['skip_etag']);
            $this->assertSame('', $this->privateState()['skip_modified']);
            $this->assertSame('installed', $this->finish()['status']);
            $this->assertSame($third, file_get_contents($this->paths->live()));
        }
    }

    public function testUnforcedChecksUseRetryTimeUntilASuccessRestoresTheDailyGate(): void
    {
        $this->installDbip();
        $this->now += 86400;
        $this->fetcher->statuses['head'][self::CURRENT] = 503;
        $this->installer->checkForUpdate();
        foreach ([3600, 21600, 86400] as $index => $delay) {
            $this->assertSame($index + 1, $this->privateState()['failures']);
            $count = count($this->fetcher->calls);
            $this->now += $delay - 1;
            $this->installer->checkForUpdate();
            $this->assertCount($count, $this->fetcher->calls);
            ++$this->now;
            if ($index === 2) {
                unset($this->fetcher->statuses['head'][self::CURRENT]);
            }
            $this->installer->checkForUpdate();
            $this->assertCount($count + 1, $this->fetcher->calls);
        }

        $this->assertSame(0, $this->privateState()['failures']);
        $this->assertSame(0, $this->privateState()['retry_at']);
        $count = count($this->fetcher->calls);
        $this->now += 86399;
        $this->installer->checkForUpdate();
        $this->assertCount($count, $this->fetcher->calls);
        ++$this->now;
        $this->installer->checkForUpdate();
        $this->assertCount($count + 1, $this->fetcher->calls);
    }

    protected function tearDown(): void
    {
        if (isset($this->fetcher)) {
            foreach ($this->fetcher->calls as $call) {
                $this->assertTrue(Sources::allowed($call['url']), $call['url']);
            }
        }
        parent::tearDown();
    }

    private function installDbip(): string
    {
        $body = $this->database();
        $this->begin(gzencode($body));
        $this->assertSame('installed', $this->finish()['status']);
        return $body;
    }

    private function database(string $country = 'US', int $epoch = 1764547200, string $type = 'Test-Country', string $other = 'AU'): string
    {
        $path = $this->fixture.'/fixture.mmdb';
        MmdbBuilder::write($path, ['8.8.8.0/24' => $country, '1.1.1.0/24' => $other], buildEpoch: $epoch, type: $type);
        return file_get_contents($path);
    }

    private function serve(string $url, string $body, string $etag = '"a"'): void
    {
        $this->fetcher->files[$url] = ['body' => $body, 'etag' => $etag, 'modified' => ''];
    }

    private function serveDbipWithValidator(string $body, string $validator, int $index): void
    {
        $this->serve(self::CURRENT, gzencode($body), '');
        $this->fetcher->files[self::CURRENT][$validator] = $validator === 'etag'
            ? '"'.$index.'"'
            : gmdate(DATE_RFC7231, $this->now + $index);
    }

    private function serveSapics(string $body, bool $validChecksum = true): void
    {
        $this->serve(self::SAPICS, $body);
        $this->serve(self::CHECKSUM, hash('sha256', $validChecksum ? $body : 'wrong').'  user-country.mmdb');
    }

    private function begin(string $body): void
    {
        $this->serve(self::CURRENT, $body);
        $this->assertSame('preflight', $this->installer->start()['step']);
        $this->assertSame('download', $this->tick()['step']);
    }

    private function tick(): array
    {
        return $this->installer->tick($this->now + Limits::GEO_TICK_SECONDS);
    }

    private function finish(): array
    {
        $state = $this->installer->state();
        for ($step = 0; $step < 10 && $state['status'] === 'running'; ++$step) {
            $state = $this->tick();
        }
        return $state;
    }

    private function privateState(): array
    {
        return json_decode($this->store->get('geo_state'), true, flags: JSON_THROW_ON_ERROR);
    }
}
