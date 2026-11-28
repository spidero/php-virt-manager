<?php

// usage history: bin/cron.php samples every running machine and the host once a
// minute (rates between two runs, like the live charts), keeps the minute values
// for $stats_history_minute_hours and hourly averages and maxima for
// $stats_history_days; the charts read them through history.php and the API

// ranges offered by the charts, in seconds
const HISTORY_RANGES = ['1h' => 3600, '6h' => 21600, '24h' => 86400, '7d' => 604800, '30d' => 2592000];
// rate columns of stats_minute / stats_hour, see stats_rates()
const HISTORY_FIELDS = ['cpu', 'mem_mb', 'disk_rd', 'disk_wr', 'net_rx', 'net_tx'];
// two samples further apart are not turned into a rate (missed runs, cron stopped)
const HISTORY_MAX_GAP = 300;
// a connection that failed is skipped for this long (an unreachable remote host
// would otherwise delay every cron run by the connect timeout)
const HISTORY_RETRY_SECONDS = 600;

// stores the minute rates of one running machine from its counters at $time;
// the first sample after a start (or a gap) only becomes the base for the next one
function history_record($conn, $domain, array $counters, $time) {
    $last = db_query('SELECT ts, counters FROM stats_last WHERE conn = ? AND domain = ?', [$conn, $domain])->fetch();
    db_query('INSERT OR REPLACE INTO stats_last (conn, domain, ts, counters) VALUES (?, ?, ?, ?)',
        [$conn, $domain, $time, json_encode($counters)]);
    if (!$last) {
        return false;
    }
    $prev = json_decode($last['counters'], true);
    $seconds = $time - (float)$last['ts'];
    // counters start again from zero when the machine is restarted
    if (!is_array($prev) || $seconds <= 0 || $seconds > HISTORY_MAX_GAP || $counters['cpu_ns'] < $prev['cpu_ns']) {
        return false;
    }
    $rates = stats_rates($prev, $counters, $seconds);
    history_insert($conn, $domain, $time, $rates);
    return true;
}

// host CPU % (null when unknown) and used memory in bytes; domain '' is the host
function history_record_host($conn, $cpu, $mem_used, $time) {
    history_insert($conn, '', $time, ['cpu' => $cpu, 'mem_mb' => round($mem_used / 1048576)]);
}

function history_insert($conn, $domain, $time, array $values) {
    $row = [$conn, $domain, (int)(floor($time / 60) * 60)];
    foreach (HISTORY_FIELDS as $field) {
        $row[] = $values[$field] ?? null;
    }
    db_query('INSERT OR REPLACE INTO stats_minute (conn, domain, ts, '.implode(', ', HISTORY_FIELDS).') VALUES (?, ?, ?'
        .str_repeat(', ?', count(HISTORY_FIELDS)).')', $row);
}

// forgets the base sample of machines that are no longer running
function history_forget($conn, array $running) {
    $known = db_query('SELECT domain FROM stats_last WHERE conn = ?', [$conn])->fetchAll(PDO::FETCH_COLUMN);
    foreach (array_diff($known, $running) as $domain) {
        db_query('DELETE FROM stats_last WHERE conn = ? AND domain = ?', [$conn, $domain]);
    }
}

// hourly averages and maxima of the last two hours (the current one is partial and
// recomputed by the next runs), then old rows removed
function history_aggregate($now) {
    global $stats_history_minute_hours, $stats_history_days;
    $from = (int)(floor($now / 3600) * 3600) - 3600;
    $columns = implode(', ', array_map(fn($f) => "AVG($f), MAX($f)", HISTORY_FIELDS));
    $targets = implode(', ', array_map(fn($f) => "$f, {$f}_max", HISTORY_FIELDS));
    db_query("INSERT OR REPLACE INTO stats_hour (conn, domain, ts, $targets)
        SELECT conn, domain, ts / 3600 * 3600, $columns FROM stats_minute
        WHERE ts >= ? GROUP BY conn, domain, ts / 3600", [$from]);
    $removed = db_query('DELETE FROM stats_minute WHERE ts < ?', [$now - $stats_history_minute_hours * 3600])->rowCount();
    $removed += db_query('DELETE FROM stats_hour WHERE ts < ?', [$now - $stats_history_days * 86400])->rowCount();
    return $removed;
}

// cron task: samples all connections; returns a short report
function history_collect($now) {
    $report = [];
    foreach (connections_list() as $key => $conn) {
        $failed = (int)setting_get('history_failed_'.$key);
        if ($failed > $now - HISTORY_RETRY_SECONDS) {
            continue;
        }
        $con = @libvirt_connect($conn['uri'], true);
        if (!$con) {
            setting_set('history_failed_'.$key, (string)$now);
            $report[] = $key.': connection failed';
            continue;
        }
        if ($failed) {
            setting_set('history_failed_'.$key, null);
        }
        $running = [];
        foreach (@libvirt_connect_get_all_domain_stats($con, 0, 0) ?: [] as $name => $raw) {
            $counters = stats_counters($raw);
            // running, blocked, paused (see stats.php and the machine table)
            if (in_array($counters['state'], [1, 2, 3], true)) {
                $running[] = (string)$name;
                history_record($key, (string)$name, $counters, microtime(true));
            }
        }
        history_forget($key, $running);
        $memory = node_memory(@libvirt_node_get_mem_stats($con) ?: []);
        history_record_host($key, node_cpu_percent(@libvirt_node_get_cpu_stats($con)), $memory['used'], $now);
        unset($con);
    }
    $removed = history_aggregate($now);
    if ($removed) {
        $report[] = $removed.' old rows removed';
    }
    return implode(', ', $report);
}

// chart data of one machine (or the host: $domain '') for a range of HISTORY_RANGES:
// minute values while they are kept, hourly averages and maxima for longer ranges
function history_series($conn, $domain, $range, $now) {
    global $stats_history_minute_hours;
    $seconds = HISTORY_RANGES[$range] ?? null;
    if ($seconds === null) {
        return null;
    }
    $hourly = $seconds > $stats_history_minute_hours * 3600;
    $step = $hourly ? 3600 : 60;
    $columns = implode(', ', $hourly ? array_merge(HISTORY_FIELDS, array_map(fn($f) => $f.'_max', HISTORY_FIELDS)) : HISTORY_FIELDS);
    $rows = db_query('SELECT ts, '.$columns.' FROM '.($hourly ? 'stats_hour' : 'stats_minute')
        .' WHERE conn = ? AND domain = ? AND ts > ? ORDER BY ts', [$conn, $domain, $now - $seconds - $step])->fetchAll();
    $points = [];
    foreach ($rows as $row) {
        $point = ['t' => (int)$row['ts']];
        foreach ($row as $column => $value) {
            if ($column !== 'ts') {
                $point[$column] = $value === null ? null : round((float)$value, 3);
            }
        }
        $points[] = $point;
    }
    return ['range' => $range, 'step' => $step, 'from' => $now - $seconds, 'to' => $now, 'points' => $points];
}
