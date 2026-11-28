<?php

// SQLite database in the data directory, schema upgraded by numbered migrations

const DB_MIGRATIONS = [
    1 => [
        'CREATE TABLE users (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            username TEXT NOT NULL UNIQUE COLLATE NOCASE,
            password_hash TEXT NOT NULL,
            role TEXT NOT NULL CHECK (role IN (\'admin\', \'operator\', \'viewer\')),
            lang TEXT,
            created_at INTEGER NOT NULL,
            last_login INTEGER
        )',
    ],
    2 => [
        'CREATE TABLE jobs (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            type TEXT NOT NULL,
            params TEXT NOT NULL,
            conn TEXT NOT NULL,
            username TEXT NOT NULL,
            status TEXT NOT NULL DEFAULT \'queued\' CHECK (status IN (\'queued\', \'running\', \'done\', \'failed\')),
            message TEXT,
            created_at INTEGER NOT NULL,
            started_at INTEGER,
            finished_at INTEGER
        )',
        'CREATE INDEX jobs_status ON jobs (status, id)',
    ],
    3 => [
        'CREATE TABLE schedules (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            conn TEXT NOT NULL,
            domain TEXT NOT NULL,
            frequency TEXT NOT NULL CHECK (frequency IN (\'hourly\', \'daily\', \'weekly\')),
            hour INTEGER NOT NULL DEFAULT 0,
            weekday INTEGER NOT NULL DEFAULT 0,
            keep INTEGER NOT NULL DEFAULT 7,
            enabled INTEGER NOT NULL DEFAULT 1,
            created_by TEXT NOT NULL,
            created_at INTEGER NOT NULL,
            last_run INTEGER,
            last_status TEXT
        )',
    ],
    4 => [
        'CREATE TABLE api_tokens (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL REFERENCES users (id) ON DELETE CASCADE,
            name TEXT NOT NULL,
            token_hash TEXT NOT NULL UNIQUE,
            prefix TEXT NOT NULL,
            created_at INTEGER NOT NULL,
            last_used INTEGER
        )',
    ],
    5 => [
        // percent of the current phase, NULL when unknown (indeterminate progress bar)
        'ALTER TABLE jobs ADD COLUMN progress INTEGER',
    ],
    6 => [
        'CREATE TABLE ssh_keys (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL REFERENCES users (id) ON DELETE CASCADE,
            name TEXT NOT NULL,
            public_key TEXT NOT NULL,
            fingerprint TEXT NOT NULL,
            created_at INTEGER NOT NULL,
            UNIQUE (user_id, fingerprint)
        )',
    ],
    7 => [
        // source: list (cloud-images.json / synchronized URL) or local (added in the panel);
        // modified: a list entry edited in the panel, no longer updated by synchronization
        'CREATE TABLE cloud_images (
            key TEXT PRIMARY KEY,
            label TEXT NOT NULL,
            url TEXT NOT NULL,
            source TEXT NOT NULL,
            modified INTEGER NOT NULL DEFAULT 0,
            enabled INTEGER NOT NULL DEFAULT 1,
            updated_at INTEGER NOT NULL
        )',
        'CREATE TABLE settings (
            name TEXT PRIMARY KEY,
            value TEXT
        )',
    ],
    8 => [
        // machines starred by a user, listed in the menu; per connection key
        'CREATE TABLE favorites (
            user_id INTEGER NOT NULL REFERENCES users (id) ON DELETE CASCADE,
            conn TEXT NOT NULL,
            name TEXT NOT NULL,
            PRIMARY KEY (user_id, conn, name)
        )',
    ],
    9 => [
        // hypervisor connections added in the panel (those of config.php are not stored)
        'CREATE TABLE connections (
            key TEXT PRIMARY KEY,
            uri TEXT NOT NULL,
            label TEXT NOT NULL,
            readonly INTEGER NOT NULL DEFAULT 0,
            created_at INTEGER NOT NULL
        )',
    ],
    10 => [
        // owners of machines (roles user/localadmin see only their own machines)
        'CREATE TABLE machine_owners (
            conn TEXT NOT NULL,
            name TEXT NOT NULL,
            user_id INTEGER NOT NULL REFERENCES users (id) ON DELETE CASCADE,
            PRIMARY KEY (conn, name)
        )',
        // new roles: the CHECK constraint of users cannot be altered, the table is
        // rebuilt (foreign keys are off during migrations, see db_migrate());
        // quota_*: limits of own-machine roles per hypervisor, NULL = no limit
        'CREATE TABLE users_new (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            username TEXT NOT NULL UNIQUE COLLATE NOCASE,
            password_hash TEXT NOT NULL,
            role TEXT NOT NULL CHECK (role IN (\'user\', \'localadmin\', \'viewer\', \'auditor\', \'operator\', \'admin\')),
            lang TEXT,
            created_at INTEGER NOT NULL,
            last_login INTEGER,
            quota_machines INTEGER,
            quota_vcpus INTEGER,
            quota_memory_mb INTEGER,
            quota_disk_gb INTEGER
        )',
        'INSERT INTO users_new (id, username, password_hash, role, lang, created_at, last_login)
            SELECT id, username, password_hash, role, lang, created_at, last_login FROM users',
        'DROP TABLE users',
        'ALTER TABLE users_new RENAME TO users',
    ],
    11 => [
        // usage history (lib/history.php): last raw counters of each running machine,
        // minute rates and hourly averages/maxima; domain '' is the host
        'CREATE TABLE stats_last (
            conn TEXT NOT NULL,
            domain TEXT NOT NULL,
            ts REAL NOT NULL,
            counters TEXT NOT NULL,
            PRIMARY KEY (conn, domain)
        )',
        'CREATE TABLE stats_minute (
            conn TEXT NOT NULL,
            domain TEXT NOT NULL,
            ts INTEGER NOT NULL,
            cpu REAL,
            mem_mb REAL,
            disk_rd REAL,
            disk_wr REAL,
            net_rx REAL,
            net_tx REAL,
            PRIMARY KEY (conn, domain, ts)
        ) WITHOUT ROWID',
        'CREATE INDEX stats_minute_ts ON stats_minute (ts)',
        'CREATE TABLE stats_hour (
            conn TEXT NOT NULL,
            domain TEXT NOT NULL,
            ts INTEGER NOT NULL,
            cpu REAL, cpu_max REAL,
            mem_mb REAL, mem_mb_max REAL,
            disk_rd REAL, disk_rd_max REAL,
            disk_wr REAL, disk_wr_max REAL,
            net_rx REAL, net_rx_max REAL,
            net_tx REAL, net_tx_max REAL,
            PRIMARY KEY (conn, domain, ts)
        ) WITHOUT ROWID',
    ],
    12 => [
        // where the password is checked: 'local' (password_hash) or 'ldap' (lib/ldapauth.php)
        'ALTER TABLE users ADD COLUMN auth_source TEXT NOT NULL DEFAULT \'local\' CHECK (auth_source IN (\'local\', \'ldap\'))',
    ],
    13 => [
        // look of the panel chosen in the profile (UI_THEMES), NULL = $ui_theme
        'ALTER TABLE users ADD COLUMN theme TEXT',
    ],
    14 => [
        // schedules make snapshots or backups (lib/backup.php)
        'ALTER TABLE schedules ADD COLUMN kind TEXT NOT NULL DEFAULT \'snapshot\' CHECK (kind IN (\'snapshot\', \'backup\'))',
    ],
    15 => [
        // tags of machines (lib/tags.php)
        'CREATE TABLE machine_tags (
            conn TEXT NOT NULL,
            name TEXT NOT NULL,
            tag TEXT NOT NULL,
            PRIMARY KEY (conn, name, tag)
        ) WITHOUT ROWID',
        'CREATE INDEX machine_tags_tag ON machine_tags (conn, tag)',
    ],
    16 => [
        // notification channels (lib/notify.php): events = comma-separated NOTIFY_EVENTS keys
        'CREATE TABLE notify_channels (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            type TEXT NOT NULL,
            target TEXT NOT NULL,
            events TEXT NOT NULL,
            enabled INTEGER NOT NULL DEFAULT 1,
            created_at INTEGER NOT NULL,
            last_sent INTEGER,
            last_status TEXT
        )',
    ],
];

function db() {
    static $pdo = null;
    if ($pdo === null) {
        $pdo = db_open(data_path('panel.sqlite'));
    }
    return $pdo;
}

function db_open($path) {
    $pdo = new PDO('sqlite:'.$path, null, null, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec('PRAGMA journal_mode = WAL');
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec('PRAGMA busy_timeout = 5000');
    db_migrate($pdo);
    return $pdo;
}

function db_migrate(PDO $pdo) {
    $version = (int)$pdo->query('PRAGMA user_version')->fetchColumn();
    $migrations = DB_MIGRATIONS;
    // by number, whatever the order in the array
    ksort($migrations);
    if (max(array_keys($migrations)) <= $version) {
        return;
    }
    // foreign keys off while tables are rebuilt (a DROP TABLE would otherwise delete
    // the rows referencing it); the pragma has no effect inside a transaction
    $pdo->exec('PRAGMA foreign_keys = OFF');
    foreach ($migrations as $target => $statements) {
        if ($target <= $version) {
            continue;
        }
        $pdo->beginTransaction();
        foreach ($statements as $sql) {
            $pdo->exec($sql);
        }
        $pdo->exec('PRAGMA user_version = '.(int)$target);
        $pdo->commit();
    }
    $broken = $pdo->query('PRAGMA foreign_key_check')->fetchAll();
    $pdo->exec('PRAGMA foreign_keys = ON');
    if ($broken) {
        throw new RuntimeException('database migration left broken references');
    }
}

// runs a query with parameters and returns the statement
function db_query($sql, array $params = []) {
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    return $stmt;
}

// small persistent values (catalog synchronization state etc.)
function setting_get($name) {
    $value = db_query('SELECT value FROM settings WHERE name = ?', [$name])->fetchColumn();
    return $value === false ? null : $value;
}

function setting_set($name, $value) {
    db_query('INSERT INTO settings (name, value) VALUES (?, ?) ON CONFLICT (name) DO UPDATE SET value = excluded.value', [$name, $value]);
}
