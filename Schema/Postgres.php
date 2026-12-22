<?php

namespace Kanboard\Plugin\Footfall\Schema;

use PDO;

const VERSION = 2;

require_once __DIR__.'/V2.php';

function version_1(PDO $pdo): void
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS footfall_sites (
        id SERIAL PRIMARY KEY,
        project_id INTEGER NOT NULL REFERENCES projects(id) ON DELETE CASCADE,
        public_id CHAR(16) NOT NULL UNIQUE,
        name VARCHAR(80) NOT NULL,
        domain VARCHAR(190) NOT NULL,
        enabled INTEGER NOT NULL,
        created_at BIGINT NOT NULL
    )');
    $pdo->exec('CREATE INDEX IF NOT EXISTS footfall_sites_project ON footfall_sites (project_id)');

    $pdo->exec("CREATE TABLE IF NOT EXISTS footfall_events (
        id SERIAL PRIMARY KEY,
        site_id INTEGER NOT NULL REFERENCES footfall_sites(id) ON DELETE CASCADE,
        ts BIGINT NOT NULL,
        day INTEGER NOT NULL,
        visitor CHAR(32) NOT NULL,
        kind INTEGER NOT NULL,
        path VARCHAR(255) NOT NULL,
        source VARCHAR(190) NOT NULL,
        device VARCHAR(8) NOT NULL,
        browser VARCHAR(16) NOT NULL,
        country VARCHAR(2) NOT NULL DEFAULT '',
        name VARCHAR(64) NOT NULL
    )");
    $pdo->exec('CREATE INDEX IF NOT EXISTS footfall_events_day ON footfall_events (site_id, day)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS footfall_events_ts ON footfall_events (site_id, ts)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS footfall_events_visitor_ts ON footfall_events (site_id, visitor, ts)');

    $pdo->exec('CREATE TABLE IF NOT EXISTS footfall_daily (
        site_id INTEGER NOT NULL REFERENCES footfall_sites(id) ON DELETE CASCADE,
        day INTEGER NOT NULL,
        dim VARCHAR(8) NOT NULL,
        label VARCHAR(255) NOT NULL,
        views INTEGER NOT NULL,
        visitors INTEGER NOT NULL,
        bounces INTEGER NOT NULL,
        seconds BIGINT NOT NULL,
        PRIMARY KEY (site_id, day, dim, label)
    )');

    $pdo->exec('CREATE TABLE IF NOT EXISTS footfall_salts (
        day INTEGER NOT NULL PRIMARY KEY,
        salt CHAR(64) NOT NULL
    )');

    $pdo->exec('CREATE TABLE IF NOT EXISTS footfall_drops (
        site_id INTEGER NOT NULL,
        day INTEGER NOT NULL,
        reason VARCHAR(12) NOT NULL,
        hits BIGINT NOT NULL,
        PRIMARY KEY (site_id, day, reason)
    )');

    $pdo->exec('CREATE TABLE IF NOT EXISTS footfall_state (
        name VARCHAR(40) NOT NULL PRIMARY KEY,
        value TEXT NOT NULL
    )');
}

function version_2(PDO $pdo): void
{
    migrate_v2($pdo, ['driver' => 'pgsql', 'id' => 'SERIAL PRIMARY KEY', 'big' => 'BIGINT', 'double' => 'DOUBLE PRECISION', 'text' => 'TEXT', 'bin' => '', 'engine' => '', 'widen' => 'ALTER TABLE footfall_daily ALTER COLUMN dim TYPE VARCHAR(16)']);
}
