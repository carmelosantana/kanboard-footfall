<?php

namespace Kanboard\Plugin\Footfall\Test;

use PDO;
use PHPUnit\Framework\TestCase;

use function Kanboard\Plugin\Footfall\Schema\version_1;
use function Kanboard\Plugin\Footfall\Schema\version_2;

final class SchemaV2Test extends TestCase
{
    public function testVersionTwoMigratesVersionOneDataInPlace(): void
    {
        // The SQLite migrations share function names with the MySQL and Postgres ones Kanboard loads there.
        if (DB_DRIVER !== 'sqlite') {
            $this->markTestSkipped('SQLite migration test');
        }
        require_once __DIR__.'/../Schema/Sqlite.php';
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE projects (id INTEGER PRIMARY KEY)');
        $pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY)');
        $pdo->exec('INSERT INTO projects (id) VALUES (1)');
        version_1($pdo);
        $pdo->exec("INSERT INTO footfall_sites (id, project_id, public_id, name, domain, enabled, created_at)
            VALUES (1, 1, 'aaaaaaaaaaaaaaaa', 'A', 'a.test', 1, 0), (2, 1, 'bbbbbbbbbbbbbbbb', 'B', 'b.test', 1, 0)");
        $pdo->exec("INSERT INTO footfall_events (site_id, ts, day, visitor, kind, path, source, device, browser, country, name)
            VALUES (1, 100, 19700101, 'abcdefabcdefabcdefabcdefabcdefab', 0, '/', 'utm:newsletter', 'desktop', 'Firefox', '', ''),
                   (1, 200, 19700101, 'abcdefabcdefabcdefabcdefabcdefab', 0, '/x', 'google.com', 'desktop', 'Firefox', '', '')");
        $pdo->exec("INSERT INTO footfall_daily (site_id, day, dim, label, views, visitors, bounces, seconds)
            VALUES (1, 19700101, 'total', '', 2, 1, 0, 100), (1, 19700101, 'source', 'utm:newsletter', 1, 1, 0, 0)");

        version_2($pdo);

        $sites = $pdo->query('SELECT id, uuid, kind, heatmaps, replay, titles FROM footfall_sites ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        foreach ($sites as $site) {
            $this->assertMatchesRegularExpression('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $site['uuid']);
            $this->assertSame('web', $site['kind']);
            // Sites that already exist start nothing new without someone acting.
            $this->assertSame([0, 0, 0], [(int) $site['heatmaps'], (int) $site['replay'], (int) $site['titles']]);
        }
        $this->assertNotSame($sites[0]['uuid'], $sites[1]['uuid']);

        $events = $pdo->query('SELECT source, utm_source, visit, channel FROM footfall_events ORDER BY ts')->fetchAll(PDO::FETCH_ASSOC);
        $this->assertSame(['source' => '', 'utm_source' => 'newsletter', 'visit' => 'abcdefabcdefabcd', 'channel' => 'Campaign'], $events[0]);
        $this->assertSame(['source' => 'google.com', 'utm_source' => '', 'visit' => 'abcdefabcdefabcd', 'channel' => 'Organic search'], $events[1]);

        $daily = $pdo->query('SELECT dim, label, visits FROM footfall_daily ORDER BY dim')->fetchAll(PDO::FETCH_ASSOC);
        $this->assertSame([
            ['dim' => 'total', 'label' => '', 'visits' => 1],
            ['dim' => 'utm_source', 'label' => 'newsletter', 'visits' => 1],
        ], array_map(static fn (array $r): array => ['dim' => $r['dim'], 'label' => $r['label'], 'visits' => (int) $r['visits']], $daily));

        foreach (['footfall_hourly', 'footfall_props', 'footfall_vitals', 'footfall_heat_el', 'footfall_heat_grid',
            'footfall_heat_scroll', 'footfall_heat_seen', 'footfall_rate', 'footfall_recordings', 'footfall_chunks', 'footfall_replay_views', 'footfall_keys',
            'footfall_goals', 'footfall_funnels', 'footfall_notes'] as $table) {
            $this->assertSame(0, (int) $pdo->query("SELECT COUNT(*) FROM $table")->fetchColumn(), $table);
        }
    }

    public function testEveryDriverDeclaresVersionTwo(): void
    {
        foreach (['Sqlite', 'Mysql', 'Postgres'] as $driver) {
            $schema = (string) file_get_contents(__DIR__.'/../Schema/'.$driver.'.php');
            $this->assertMatchesRegularExpression('/const VERSION = 2;/', $schema, $driver);
            $this->assertStringContainsString('function version_2(PDO $pdo)', $schema, $driver);
        }
    }
}
