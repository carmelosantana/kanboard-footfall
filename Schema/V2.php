<?php

namespace Kanboard\Plugin\Footfall\Schema;

use PDO;

/**
 * Version 2 for every driver. $t names the driver's spelling of a few types:
 * id (auto primary key), big, double, text (long text), bin (case-sensitive collation suffix),
 * engine (table suffix), widen (statement that widens footfall_daily.dim, or '').
 */
function migrate_v2(PDO $pdo, array $t): void
{
    $bin = $t['bin'];
    $engine = $t['engine'];
    // Every step checks before it acts: two first requests can both start from the old version.
    $add = static function (string $table, string $column) use ($pdo, $t): void {
        if (!has_column($pdo, $t['driver'], $table, strtok($column, ' '))) {
            $pdo->exec("ALTER TABLE $table ADD COLUMN $column");
        }
    };
    $index = static function (string $definition, bool $unique = false) use ($pdo, $t): void {
        $name = strtok($definition, ' ');
        if (!has_index($pdo, $t['driver'], $name)) {
            $pdo->exec('CREATE '.($unique ? 'UNIQUE ' : '').'INDEX '.$definition);
        }
    };

    foreach ([
        "uuid CHAR(36) NOT NULL DEFAULT ''",
        "kind VARCHAR(8) NOT NULL DEFAULT 'web'",
        "app_key VARCHAR(40) NOT NULL DEFAULT ''",
        'heatmaps INTEGER NOT NULL DEFAULT 0',
        'replay INTEGER NOT NULL DEFAULT 0',
        'replay_sample INTEGER NOT NULL DEFAULT 100',
        'titles INTEGER NOT NULL DEFAULT 0',
        "exclude VARCHAR(1000) NOT NULL DEFAULT ''",
        "share_hash CHAR(64) NOT NULL DEFAULT ''",
        'report_weekly INTEGER NOT NULL DEFAULT 0',
    ] as $column) {
        $add('footfall_sites', $column);
    }
    $update = $pdo->prepare('UPDATE footfall_sites SET uuid = ? WHERE id = ?');
    foreach ($pdo->query("SELECT id FROM footfall_sites WHERE uuid = ''")->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $update->execute([uuid4(), (int) $id]);
    }
    $index('footfall_sites_uuid ON footfall_sites (uuid)', true);
    $index('footfall_sites_app_key ON footfall_sites (app_key)');

    foreach ([
        "visit CHAR(16) NOT NULL DEFAULT ''",
        "os VARCHAR(16) NOT NULL DEFAULT ''",
        "screen VARCHAR(12) NOT NULL DEFAULT ''",
        "lang VARCHAR(8) NOT NULL DEFAULT ''",
        "utm_source VARCHAR(64)$bin NOT NULL DEFAULT ''",
        "utm_medium VARCHAR(64)$bin NOT NULL DEFAULT ''",
        "utm_campaign VARCHAR(64)$bin NOT NULL DEFAULT ''",
        "utm_content VARCHAR(64)$bin NOT NULL DEFAULT ''",
        "utm_term VARCHAR(64)$bin NOT NULL DEFAULT ''",
        "channel VARCHAR(16) NOT NULL DEFAULT ''",
        "hostname VARCHAR(190) NOT NULL DEFAULT ''",
        "tag VARCHAR(50)$bin NOT NULL DEFAULT ''",
        "title VARCHAR(190)$bin NOT NULL DEFAULT ''",
        "app_version VARCHAR(50)$bin NOT NULL DEFAULT ''",
        "model VARCHAR(40)$bin NOT NULL DEFAULT ''",
        'debug INTEGER NOT NULL DEFAULT 0',
    ] as $column) {
        $add('footfall_events', $column);
    }
    // 1.0 stored a campaign as "utm:<value>" in source, and a visit was one (day, visitor) pair.
    $pdo->exec("UPDATE footfall_events SET utm_source = SUBSTR(source, 5), source = '' WHERE source LIKE 'utm:%'");
    $pdo->exec("UPDATE footfall_events SET visit = SUBSTR(visitor, 1, 16) WHERE visit = ''");
    $pairs = $pdo->query("SELECT DISTINCT source, utm_source FROM footfall_events WHERE channel = ''")->fetchAll(PDO::FETCH_NUM);
    $channel = $pdo->prepare("UPDATE footfall_events SET channel = ? WHERE source = ? AND utm_source = ? AND channel = ''");
    foreach ($pairs as [$source, $utm]) {
        $channel->execute([\Kanboard\Plugin\Footfall\Model\Normalize::channel($source, $utm, '', false), $source, $utm]);
    }
    $index('footfall_events_visit ON footfall_events (site_id, day, visit)');

    if ($t['widen'] !== '') {
        $pdo->exec($t['widen']);
    }
    $add('footfall_daily', 'visits INTEGER NOT NULL DEFAULT 0');
    $add('footfall_daily', "value {$t['big']} NOT NULL DEFAULT 0");
    $pdo->exec('UPDATE footfall_daily SET visits = visitors WHERE visits = 0');
    $pdo->exec("UPDATE footfall_daily SET dim = 'utm_source', label = SUBSTR(label, 5) WHERE dim = 'source' AND label LIKE 'utm:%'");

    $fk = static fn (string $column, string $table): string => "FOREIGN KEY ($column) REFERENCES $table(id) ON DELETE CASCADE";
    $tables = [
        "footfall_hourly (
            site_id INTEGER NOT NULL,
            hour {$t['big']} NOT NULL,
            views INTEGER NOT NULL,
            visitors INTEGER NOT NULL,
            visits INTEGER NOT NULL,
            PRIMARY KEY (site_id, hour),
            {$fk('site_id', 'footfall_sites')}
        )",
        "footfall_props (
            event_id INTEGER NOT NULL,
            site_id INTEGER NOT NULL,
            day INTEGER NOT NULL,
            pkey VARCHAR(64)$bin NOT NULL,
            ptype INTEGER NOT NULL,
            pvalue VARCHAR(500)$bin NOT NULL,
            pnum {$t['double']},
            {$fk('event_id', 'footfall_events')}
        )",
        "footfall_vitals (
            site_id INTEGER NOT NULL,
            ts {$t['big']} NOT NULL,
            day INTEGER NOT NULL,
            path VARCHAR(255)$bin NOT NULL,
            metric VARCHAR(4) NOT NULL,
            value {$t['double']} NOT NULL,
            {$fk('site_id', 'footfall_sites')}
        )",
        "footfall_heat_el (
            site_id INTEGER NOT NULL,
            day INTEGER NOT NULL,
            hkey CHAR(16) NOT NULL,
            path VARCHAR(255)$bin NOT NULL,
            device VARCHAR(8) NOT NULL,
            selector VARCHAR(160)$bin NOT NULL,
            label VARCHAR(40)$bin NOT NULL,
            clicks INTEGER NOT NULL,
            rage INTEGER NOT NULL,
            people INTEGER NOT NULL,
            PRIMARY KEY (site_id, day, hkey),
            {$fk('site_id', 'footfall_sites')}
        )",
        "footfall_heat_grid (
            site_id INTEGER NOT NULL,
            day INTEGER NOT NULL,
            hkey CHAR(16) NOT NULL,
            path VARCHAR(255)$bin NOT NULL,
            device VARCHAR(8) NOT NULL,
            col INTEGER NOT NULL,
            line INTEGER NOT NULL,
            clicks INTEGER NOT NULL,
            people INTEGER NOT NULL,
            PRIMARY KEY (site_id, day, hkey),
            {$fk('site_id', 'footfall_sites')}
        )",
        "footfall_heat_scroll (
            site_id INTEGER NOT NULL,
            day INTEGER NOT NULL,
            hkey CHAR(16) NOT NULL,
            path VARCHAR(255)$bin NOT NULL,
            device VARCHAR(8) NOT NULL,
            band INTEGER NOT NULL,
            views INTEGER NOT NULL,
            people INTEGER NOT NULL,
            PRIMARY KEY (site_id, day, hkey),
            {$fk('site_id', 'footfall_sites')}
        )",
        "footfall_heat_seen (
            site_id INTEGER NOT NULL,
            day INTEGER NOT NULL,
            who CHAR(16) NOT NULL,
            PRIMARY KEY (site_id, day, who),
            {$fk('site_id', 'footfall_sites')}
        )",
        "footfall_rate (
            site_id INTEGER NOT NULL,
            minute INTEGER NOT NULL,
            rkey CHAR(16) NOT NULL,
            hits INTEGER NOT NULL,
            PRIMARY KEY (site_id, minute, rkey),
            {$fk('site_id', 'footfall_sites')}
        )",
        "footfall_recordings (
            id {$t['id']},
            site_id INTEGER NOT NULL,
            token CHAR(32) NOT NULL UNIQUE,
            day INTEGER NOT NULL,
            started_at {$t['big']} NOT NULL,
            last_at {$t['big']} NOT NULL,
            entry VARCHAR(255)$bin NOT NULL,
            pages INTEGER NOT NULL,
            device VARCHAR(8) NOT NULL,
            browser VARCHAR(16) NOT NULL,
            country VARCHAR(2) NOT NULL DEFAULT '',
            bytes {$t['big']} NOT NULL,
            chunks INTEGER NOT NULL,
            clicks INTEGER NOT NULL,
            rage INTEGER NOT NULL,
            {$fk('site_id', 'footfall_sites')}
        )",
        "footfall_chunks (
            recording_id INTEGER NOT NULL,
            seq INTEGER NOT NULL,
            ts {$t['big']} NOT NULL,
            data {$t['text']} NOT NULL,
            PRIMARY KEY (recording_id, seq),
            {$fk('recording_id', 'footfall_recordings')}
        )",
        "footfall_replay_views (
            site_id INTEGER NOT NULL,
            recording_id INTEGER NOT NULL,
            user_id INTEGER NOT NULL,
            ts {$t['big']} NOT NULL
        )",
        "footfall_keys (
            id {$t['id']},
            user_id INTEGER NOT NULL,
            name VARCHAR(80) NOT NULL,
            hash CHAR(64) NOT NULL UNIQUE,
            hint VARCHAR(16) NOT NULL,
            created_at {$t['big']} NOT NULL,
            used_at {$t['big']} NOT NULL DEFAULT 0,
            {$fk('user_id', 'users')}
        )",
        "footfall_goals (
            id {$t['id']},
            site_id INTEGER NOT NULL,
            name VARCHAR(80) NOT NULL,
            kind VARCHAR(8) NOT NULL,
            pattern VARCHAR(255)$bin NOT NULL,
            {$fk('site_id', 'footfall_sites')}
        )",
        "footfall_funnels (
            id {$t['id']},
            site_id INTEGER NOT NULL,
            name VARCHAR(80) NOT NULL,
            steps VARCHAR(1500)$bin NOT NULL,
            {$fk('site_id', 'footfall_sites')}
        )",
        "footfall_notes (
            id {$t['id']},
            site_id INTEGER NOT NULL,
            day INTEGER NOT NULL,
            text VARCHAR(190) NOT NULL,
            user_id INTEGER NOT NULL,
            {$fk('site_id', 'footfall_sites')}
        )",
    ];
    foreach ($tables as $table) {
        $pdo->exec('CREATE TABLE IF NOT EXISTS '.$table.$engine);
    }
    foreach ([
        'footfall_props_day ON footfall_props (site_id, day)',
        'footfall_props_event ON footfall_props (event_id)',
        'footfall_vitals_day ON footfall_vitals (site_id, day)',
        'footfall_heat_el_path ON footfall_heat_el (site_id, path, day)',
        'footfall_heat_grid_path ON footfall_heat_grid (site_id, path, day)',
        'footfall_heat_scroll_path ON footfall_heat_scroll (site_id, path, day)',
        'footfall_recordings_site ON footfall_recordings (site_id, started_at)',
        'footfall_replay_views_site ON footfall_replay_views (site_id, ts)',
        'footfall_keys_user ON footfall_keys (user_id)',
        'footfall_goals_site ON footfall_goals (site_id)',
        'footfall_funnels_site ON footfall_funnels (site_id)',
        'footfall_notes_site ON footfall_notes (site_id, day)',
    ] as $definition) {
        $index($definition);
    }
}

function has_column(PDO $pdo, string $driver, string $table, string $column): bool
{
    if ($driver === 'sqlite') {
        foreach ($pdo->query('PRAGMA table_info('.$table.')')->fetchAll(PDO::FETCH_ASSOC) as $info) {
            if ($info['name'] === $column) {
                return true;
            }
        }
        return false;
    }
    $schema = $driver === 'mysql' ? 'DATABASE()' : 'current_schema()';
    $query = $pdo->prepare("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = $schema AND table_name = ? AND column_name = ?");
    $query->execute([$table, $column]);
    return (int) $query->fetchColumn() > 0;
}

function has_index(PDO $pdo, string $driver, string $name): bool
{
    $query = $pdo->prepare(match ($driver) {
        'sqlite' => "SELECT COUNT(*) FROM sqlite_master WHERE type = 'index' AND name = ?",
        'mysql' => 'SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND index_name = ?',
        default => 'SELECT COUNT(*) FROM pg_indexes WHERE schemaname = current_schema() AND indexname = ?',
    });
    $query->execute([$name]);
    return (int) $query->fetchColumn() > 0;
}

function uuid4(): string
{
    $bytes = random_bytes(16);
    $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
    $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
    $hex = bin2hex($bytes);
    return substr($hex, 0, 8).'-'.substr($hex, 8, 4).'-'.substr($hex, 12, 4).'-'.substr($hex, 16, 4).'-'.substr($hex, 20);
}
