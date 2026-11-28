<?php

// Prometheus metrics (metrics.php): hosts, machines, storage pools, backups and
// background jobs of all connections, in the text exposition format.
// Authentication: an API token (Authorization: Bearer) of a role that sees the hosts.

// metric name => [type, help]
const METRICS_HELP = [
    'pvm_up'                              => ['gauge', 'Connection to the hypervisor works (1) or not (0)'],
    'pvm_host_cpus'                       => ['gauge', 'Logical CPUs of the host'],
    'pvm_host_memory_bytes'               => ['gauge', 'Host memory by type (total, used, available)'],
    'pvm_host_cpu_usage_percent'          => ['gauge', 'Host CPU use of the last minute (from the usage history)'],
    'pvm_domain_info'                     => ['gauge', 'Machine with its tags (always 1)'],
    'pvm_domain_state'                    => ['gauge', 'libvirt state of the machine (1 running, 3 paused, 5 shut off, 6 crashed)'],
    'pvm_domain_running'                  => ['gauge', 'Machine is running (1) or not (0)'],
    'pvm_domain_vcpus'                    => ['gauge', 'vCPUs of the machine'],
    'pvm_domain_memory_bytes'             => ['gauge', 'Memory assigned to the machine'],
    'pvm_domain_memory_used_bytes'        => ['gauge', 'Memory used: by the guest when it reports balloon statistics, else resident memory of QEMU'],
    'pvm_domain_cpu_seconds_total'        => ['counter', 'CPU time used by the machine'],
    'pvm_domain_disk_read_bytes_total'    => ['counter', 'Bytes read from all disks of the machine'],
    'pvm_domain_disk_written_bytes_total' => ['counter', 'Bytes written to all disks of the machine'],
    'pvm_domain_network_receive_bytes_total'  => ['counter', 'Bytes received by all interfaces of the machine'],
    'pvm_domain_network_transmit_bytes_total' => ['counter', 'Bytes sent by all interfaces of the machine'],
    'pvm_pool_capacity_bytes'             => ['gauge', 'Capacity of the storage pool'],
    'pvm_pool_allocation_bytes'           => ['gauge', 'Allocated space of the storage pool'],
    'pvm_pool_available_bytes'            => ['gauge', 'Free space of the storage pool'],
    'pvm_backups'                         => ['gauge', 'Number of backups of the machine'],
    'pvm_backup_last_timestamp_seconds'   => ['gauge', 'Unix time of the newest backup of the machine'],
    'pvm_backup_size_bytes'               => ['gauge', 'Size of all backups of the machine'],
    'pvm_jobs'                            => ['gauge', 'Background jobs by status (kept 7 days)'],
];

function metrics_escape($value) {
    return str_replace(['\\', '"', "\n"], ['\\\\', '\\"', '\\n'], (string)$value);
}

// samples [name, labels, value] -> exposition text with HELP and TYPE once per metric
function metrics_render(array $samples) {
    $by_name = [];
    foreach ($samples as [$name, $labels, $value]) {
        $by_name[$name][] = [$labels, $value];
    }
    $out = '';
    foreach ($by_name as $name => $rows) {
        [$type, $help] = METRICS_HELP[$name] ?? ['gauge', ''];
        $out .= '# HELP '.$name.' '.$help."\n".'# TYPE '.$name.' '.$type."\n";
        foreach ($rows as [$labels, $value]) {
            $pairs = [];
            foreach ($labels as $key => $label) {
                $pairs[] = $key.'="'.metrics_escape($label).'"';
            }
            $out .= $name.($pairs ? '{'.implode(',', $pairs).'}' : '').' '.metrics_number($value)."\n";
        }
    }
    return $out;
}

function metrics_number($value) {
    if (is_int($value)) {
        return (string)$value;
    }
    $value = (float)$value;
    return is_finite($value) ? rtrim(rtrim(sprintf('%.6F', $value), '0'), '.') : 'NaN';
}

// samples of one domain from its libvirt stats
function metrics_domain(array $labels, array $c, array $tags) {
    $running = in_array($c['state'], [1, 2, 3], true);
    $samples = [
        ['pvm_domain_info', $labels + ['tags' => implode(',', $tags)], 1],
        ['pvm_domain_state', $labels, $c['state']],
        ['pvm_domain_running', $labels, $running ? 1 : 0],
        ['pvm_domain_vcpus', $labels, $c['vcpus']],
        ['pvm_domain_memory_bytes', $labels, $c['mem_total'] * 1024],
    ];
    if ($running) {
        $samples[] = ['pvm_domain_memory_used_bytes', $labels, stats_memory_used($c)[0] * 1024];
        $samples[] = ['pvm_domain_cpu_seconds_total', $labels, $c['cpu_ns'] / 1e9];
        $samples[] = ['pvm_domain_disk_read_bytes_total', $labels, $c['disk_rd']];
        $samples[] = ['pvm_domain_disk_written_bytes_total', $labels, $c['disk_wr']];
        $samples[] = ['pvm_domain_network_receive_bytes_total', $labels, $c['net_rx']];
        $samples[] = ['pvm_domain_network_transmit_bytes_total', $labels, $c['net_tx']];
    }
    return $samples;
}

// all samples of all connections
function metrics_collect() {
    $samples = [];
    foreach (connections_list() as $key => $conn) {
        $base = ['conn' => $key];
        $con = @libvirt_connect($conn['uri'], true);
        $samples[] = ['pvm_up', $base, $con ? 1 : 0];
        if (!$con) {
            continue;
        }
        $node = @libvirt_node_get_info($con) ?: [];
        $samples[] = ['pvm_host_cpus', $base, (int)($node['cpus'] ?? 0)];
        foreach (node_memory(@libvirt_node_get_mem_stats($con) ?: []) as $type => $bytes) {
            if ($type !== 'percent') {
                $samples[] = ['pvm_host_memory_bytes', $base + ['type' => $type], $bytes];
            }
        }
        $cpu = db_query("SELECT cpu FROM stats_minute WHERE conn = ? AND domain = '' AND ts >= ? ORDER BY ts DESC LIMIT 1",
            [$key, time() - 180])->fetchColumn();
        if ($cpu !== false && $cpu !== null) {
            $samples[] = ['pvm_host_cpu_usage_percent', $base, (float)$cpu];
        }
        $tags = tags_by_machine($key);
        foreach (@libvirt_connect_get_all_domain_stats($con, 0, 0) ?: [] as $name => $raw) {
            array_push($samples, ...metrics_domain($base + ['domain' => (string)$name], stats_counters($raw), $tags[$name] ?? []));
        }
        foreach (libvirt_list_storagepools($con) ?: [] as $pool_name) {
            $pool = libvirt_storagepool_lookup_by_name($con, $pool_name);
            if ($pool && libvirt_storagepool_is_active($pool)) {
                $info = libvirt_storagepool_get_info($pool);
                $labels = $base + ['pool' => $pool_name];
                $samples[] = ['pvm_pool_capacity_bytes', $labels, (int)$info['capacity']];
                $samples[] = ['pvm_pool_allocation_bytes', $labels, (int)$info['allocation']];
                $samples[] = ['pvm_pool_available_bytes', $labels, (int)$info['available']];
            }
        }
        foreach (backup_list_all($key) as $name => $backups) {
            $labels = $base + ['domain' => $name];
            $samples[] = ['pvm_backups', $labels, count($backups)];
            $samples[] = ['pvm_backup_last_timestamp_seconds', $labels, (int)$backups[0]['created_at']];
            $samples[] = ['pvm_backup_size_bytes', $labels, array_sum(array_column($backups, 'size'))];
        }
        unset($con);
    }
    foreach (['queued', 'running', 'done', 'failed'] as $status) {
        $samples[] = ['pvm_jobs', ['status' => $status], (int)db_query('SELECT COUNT(*) FROM jobs WHERE status = ?', [$status])->fetchColumn()];
    }
    return $samples;
}
