<?php

namespace Kanboard\Plugin\Footfall\Schema;

use PDO;

const VERSION = 2;

require_once __DIR__.'/V2.php';

function version_1(PDO $pdo): void
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS footfall_sites (
        id INTEGER NOT NULL AUTO_INCREMENT PRIMARY KEY,
        project_id INTEGER NOT NULL,
        public_id CHAR(16) NOT NULL UNIQUE,
        name VARCHAR(80) NOT NULL,
        domain VARCHAR(190) NOT NULL,
        enabled INTEGER NOT NULL,
        created_at BIGINT NOT NULL,
        FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE
    ) ENGINE=InnoDB CHARSET=utf8mb4');

    $pdo->exec("CREATE TABLE IF NOT EXISTS footfall_events (
        id INTEGER NOT NULL AUTO_INCREMENT PRIMARY KEY,
        site_id INTEGER NOT NULL,
        ts BIGINT NOT NULL,
        day INTEGER NOT NULL,
        visitor CHAR(32) NOT NULL,
        kind INTEGER NOT NULL,
        path VARCHAR(255) COLLATE utf8mb4_bin NOT NULL,
        source VARCHAR(190) COLLATE utf8mb4_bin NOT NULL,
        device VARCHAR(8) NOT NULL,
        browser VARCHAR(16) NOT NULL,
        country VARCHAR(2) NOT NULL DEFAULT '',
        name VARCHAR(64) COLLATE utf8mb4_bin NOT NULL,
        FOREIGN KEY (site_id) REFERENCES footfall_sites(id) ON DELETE CASCADE,
        INDEX footfall_events_day (site_id, day),
        INDEX footfall_events_ts (site_id, ts),
        INDEX footfall_events_visitor_ts (site_id, visitor, ts)
    ) ENGINE=InnoDB CHARSET=utf8mb4");

    $pdo->exec('CREATE TABLE IF NOT EXISTS footfall_daily (
        site_id INTEGER NOT NULL,
        day INTEGER NOT NULL,
        dim VARCHAR(8) NOT NULL,
        label VARCHAR(255) COLLATE utf8mb4_bin NOT NULL,
        views INTEGER NOT NULL,
        visitors INTEGER NOT NULL,
        bounces INTEGER NOT NULL,
        seconds BIGINT NOT NULL,
        PRIMARY KEY (site_id, day, dim, label),
        FOREIGN KEY (site_id) REFERENCES footfall_sites(id) ON DELETE CASCADE
    ) ENGINE=InnoDB CHARSET=utf8mb4');

    $pdo->exec('CREATE TABLE IF NOT EXISTS footfall_salts (
        day INTEGER NOT NULL PRIMARY KEY,
        salt CHAR(64) NOT NULL
    ) ENGINE=InnoDB CHARSET=utf8mb4');

    $pdo->exec('CREATE TABLE IF NOT EXISTS footfall_drops (
        site_id INTEGER NOT NULL,
        day INTEGER NOT NULL,
        reason VARCHAR(12) NOT NULL,
        hits BIGINT NOT NULL,
        PRIMARY KEY (site_id, day, reason)
    ) ENGINE=InnoDB CHARSET=utf8mb4');

    $pdo->exec('CREATE TABLE IF NOT EXISTS footfall_state (
        name VARCHAR(40) COLLATE utf8mb4_bin NOT NULL PRIMARY KEY,
        value TEXT COLLATE utf8mb4_bin NOT NULL
    ) ENGINE=InnoDB CHARSET=utf8mb4');
}

function version_2(PDO $pdo): void
{
    migrate_v2($pdo, ['driver' => 'mysql', 'id' => 'INTEGER NOT NULL AUTO_INCREMENT PRIMARY KEY', 'big' => 'BIGINT', 'double' => 'DOUBLE', 'text' => 'MEDIUMTEXT', 'bin' => ' COLLATE utf8mb4_bin', 'engine' => ' ENGINE=InnoDB CHARSET=utf8mb4', 'widen' => 'ALTER TABLE footfall_daily MODIFY dim VARCHAR(16) NOT NULL']);
}
