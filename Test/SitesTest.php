<?php

namespace Kanboard\Plugin\Footfall\Test;

final class SitesTest extends FootfallTestCase
{
    private const NOW = 1797116400;

    public function testCreateAndListSites(): void
    {
        $project = $this->project();
        $siteId = $this->sites->create($project, '  Zulu  ', 'https://WWW.Example.com:8443/x', self::NOW);
        $this->assertGreaterThan(0, $siteId);
        $site = $this->sites->find($project, $siteId);
        $this->assertMatchesRegularExpression('/\A[a-z0-9]{16}\z/', $site['public_id']);
        $this->assertSame($site, $this->sites->byPublicId($site['public_id']));
        $this->assertSame('Zulu', $site['name']);
        $this->assertSame('example.com', $site['domain']);
        $this->assertSame(1, (int) $site['enabled']);
        $this->assertSame(self::NOW, (int) $site['created_at']);

        $alphaId = $this->sites->create($project, 'Alpha', 'localhost', self::NOW);
        $this->assertGreaterThan(0, $alphaId);
        $this->assertNotSame($site['public_id'], $this->sites->find($project, $alphaId)['public_id']);
        $this->assertSame(['Alpha', 'Zulu'], array_column($this->sites->forProject($project), 'name'));
    }

    public function testNormalizeDomain(): void
    {
        foreach ([
            ['https://WWW.Example.com:8443/x', 'example.com'],
            ['exa mple.com', ''],
            ['localhost', 'localhost'],
            [str_repeat('aaa.', 49).'test', ''],
            ['WWW.Example.com:8443/x', 'example.com'],
            ['exa'."\0".'mple.com', ''],
        ] as [$input, $expected]) {
            $this->assertSame($expected, $this->sites->normalizeDomain($input));
        }
    }

    public function testRejectsInvalidSites(): void
    {
        $project = $this->project();
        $this->assertSame(0, $this->sites->create(0, 'Site', 'example.com', self::NOW));
        $this->assertSame(0, $this->sites->create($project, ' ', 'example.com', self::NOW));
        $this->assertSame(0, $this->sites->create($project, str_repeat('é', 81), 'example.com', self::NOW));
        $this->assertSame(0, $this->sites->create($project, 'Site', 'invalid', self::NOW));
        $siteId = $this->sites->create($project, str_repeat('é', 80), 'example.com', self::NOW);
        $this->assertGreaterThan(0, $siteId);
        $this->assertFalse($this->sites->update($project, $siteId, 'Renamed', 'invalid'));
        $this->assertSame(str_repeat('é', 80), $this->sites->find($project, $siteId)['name']);
    }

    public function testSiteChangesAreScopedToTheProject(): void
    {
        $project = $this->project();
        $other = $this->project('Other');
        $siteId = $this->sites->create($project, 'Site', 'example.com', self::NOW);
        $original = $this->sites->find($project, $siteId);

        $this->assertSame([], $this->sites->forProject($other));
        $this->assertNull($this->sites->find($other, $siteId));
        $this->assertFalse($this->sites->update($other, $siteId, 'Renamed', 'other.example'));
        $this->assertFalse($this->sites->setEnabled($other, $siteId, false));
        $this->assertFalse($this->sites->remove($other, $siteId));
        $this->assertSame($original, $this->sites->find($project, $siteId));

        $this->assertTrue($this->sites->update($project, $siteId, ' Renamed ', 'www.other.example'));
        $this->assertTrue($this->sites->setEnabled($project, $siteId, false));
        $site = $this->sites->byPublicId($original['public_id']);
        $this->assertSame('Renamed', $site['name']);
        $this->assertSame('other.example', $site['domain']);
        $this->assertSame(0, (int) $site['enabled']);
        $this->assertTrue($this->sites->setEnabled($project, $siteId, true));
    }

    public function testSiteLimitIsPerProject(): void
    {
        $project = $this->project();
        for ($index = 1; $index <= 20; ++$index) {
            $this->assertGreaterThan(0, $this->sites->create($project, 'Site '.$index, 'example.com', self::NOW));
        }
        $this->assertSame(0, $this->sites->create($project, 'Site 21', 'example.com', self::NOW));
        $this->assertCount(20, $this->sites->forProject($project));
        $this->assertGreaterThan(0, $this->sites->create($this->project('Other'), 'Site', 'example.com', self::NOW));
    }

    public function testDeletingProjectCascadesToSites(): void
    {
        $project = $this->project();
        $siteId = $this->sites->create($project, 'Site', 'example.com', self::NOW);
        $publicId = $this->sites->find($project, $siteId)['public_id'];

        $this->assertTrue($this->container['projectModel']->remove($project));
        $this->assertSame([], $this->sites->forProject($project));
        $this->assertNull($this->sites->byPublicId($publicId));
    }

    public function testRemovingSiteDeletesOnlyItsDrops(): void
    {
        $project = $this->project();
        $siteId = $this->sites->create($project, 'Site', 'example.com', self::NOW);
        $db = $this->container['db'];
        foreach ([0, $siteId] as $dropSiteId) {
            $this->assertTrue($db->table('footfall_drops')->insert([
                'site_id' => $dropSiteId, 'day' => 20261212, 'reason' => 'site', 'hits' => 1,
            ]));
        }
        $this->assertFalse($this->sites->remove($this->project('Other'), $siteId));
        $this->assertTrue($db->table('footfall_drops')->eq('site_id', $siteId)->exists());
        $this->assertTrue($this->sites->remove($project, $siteId));
        $this->assertNull($this->sites->find($project, $siteId));
        $this->assertFalse($this->sites->remove($project, $siteId));
        $this->assertFalse($db->table('footfall_drops')->eq('site_id', $siteId)->exists());
        $this->assertTrue($db->table('footfall_drops')->eq('site_id', 0)->exists());
    }

    public function testCompareAndSetChecksTrailingSpacesUnderSpacePaddedCollation(): void
    {
        $pdo = $this->container['db']->getConnection();
        if ($pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            // Model MySQL's space-padding comparison on the local test database.
            $pdo->exec('CREATE TEMP TABLE footfall_state (name TEXT COLLATE RTRIM PRIMARY KEY, value TEXT COLLATE RTRIM)');
        }
        $state = $this->container['footfallState'];
        $this->assertTrue($state->set('stamp', 'one '));
        $this->assertFalse($state->compareAndSet('stamp', 'one', 'changed'));
        $this->assertFalse($state->compareAndSet('stamp ', 'one ', 'changed'));
        $this->assertTrue($state->compareAndSet('stamp', 'one ', 'one'));
        $this->assertSame('one', $state->get('stamp'));
    }

    public function testCompareAndSetRequiresAnExactExpectedValue(): void
    {
        $state = $this->container['footfallState'];
        $this->assertSame('fallback', $state->get('stamp', 'fallback'));
        $this->assertFalse($state->compareAndSet('stamp', 'missing', 'one'));
        $this->assertTrue($state->compareAndSet('stamp', '', 'one'));
        $this->assertFalse($state->compareAndSet('stamp', '', 'two'));
        $this->assertFalse($state->compareAndSet('stamp', 'ONE', 'two'));
        $this->assertFalse($state->compareAndSet('stamp', 'one ', 'two'));
        $this->assertSame('one', $state->get('stamp'));
        $this->assertTrue($state->compareAndSet('stamp', 'one', 'one'));
        $this->assertTrue($state->compareAndSet('stamp', 'one', 'two'));
        $this->assertFalse($state->compareAndSet('stamp', 'one', 'three'));
        $this->assertSame('two', $state->get('stamp'));
        $state->set('stamp', '');
        $this->assertSame('', $state->get('stamp', 'fallback'));
        $this->assertTrue($state->compareAndSet('stamp', '', 'three'));
        $state->set('new', 'value');
        $this->assertSame('value', $state->get('new'));
    }
}
