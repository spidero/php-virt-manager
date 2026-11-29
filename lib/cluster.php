<?php

// several hypervisors seen together: the cluster page (machines and hosts of all
// connections), checks before a migration and evacuating a host for maintenance

/**
 * what a migration destination offers, read once per destination:
 * up, domains, networks, bridges (null = unknown for a remote host), pool_paths,
 * memory_available (bytes) and cpu [vendor, model]
 */
function cluster_host_facts($con, $uri) {
    if (!$con) {
        return ['up' => false];
    }
    $pool_paths = [];
    foreach (@libvirt_list_storagepools($con) ?: [] as $name) {
        $pool = @libvirt_storagepool_lookup_by_name($con, $name);
        if (!$pool || !@libvirt_storagepool_is_active($pool)) {
            continue;
        }
        $xml = @simplexml_load_string((string)@libvirt_storagepool_get_xml_desc($pool, null));
        if ($xml && isset($xml->target->path)) {
            $pool_paths[] = rtrim((string)$xml->target->path, '/');
        }
    }
    $local = connection_is_local($uri);
    return [
        'up'               => true,
        'domains'          => @libvirt_list_domains($con) ?: [],
        'networks'         => @libvirt_list_networks($con) ?: [],
        'bridges'          => $local ? nic_host_interfaces($uri)['bridge'] : null,
        'pool_paths'       => $pool_paths,
        'memory_available' => node_memory(@libvirt_node_get_mem_stats($con) ?: [])['available'],
        'cpu'              => cluster_host_cpu((string)@libvirt_connect_get_capabilities($con)),
    ];
}

// [vendor, model] of the host CPU from the capabilities XML
function cluster_host_cpu($capabilities_xml) {
    $caps = $capabilities_xml !== '' ? @simplexml_load_string($capabilities_xml) : false;
    if (!$caps || !isset($caps->host->cpu)) {
        return ['vendor' => '', 'model' => ''];
    }
    return ['vendor' => trim((string)$caps->host->cpu->vendor), 'model' => trim((string)$caps->host->cpu->model)];
}

/**
 * problems of moving a machine (its domain XML) to a destination described by
 * cluster_host_facts(); each is [level => error|warning, text]; errors stop the
 * migration, warnings are shown with it
 * @param array{vendor: string, model: string} $source_cpu
 * @return list<array{level: string, text: string}>
 */
function cluster_migration_problems($domain_xml, $active, $copy_storage, array $dest, array $source_cpu) {
    $problems = [];
    $error = function ($text) use (&$problems) { $problems[] = ['level' => 'error', 'text' => $text]; };
    $warning = function ($text) use (&$problems) { $problems[] = ['level' => 'warning', 'text' => $text]; };

    if (empty($dest['up'])) {
        $error(t('The destination hypervisor does not answer.'));
        return $problems;
    }
    $xml = @simplexml_load_string((string)$domain_xml);
    if (!$xml) {
        $error(t('The machine definition cannot be read.'));
        return $problems;
    }
    $name = (string)$xml->name;
    if (in_array($name, $dest['domains'], true)) {
        $error(t('A machine named %s already exists on the destination.', $name));
    }

    // memory: only a running machine needs it at once
    $memory = cluster_domain_memory($xml);
    if ($active && $memory > (int)$dest['memory_available']) {
        $error(t('Not enough memory on the destination: the machine uses %s, %s is available.', format_bytes($memory), format_bytes((int)$dest['memory_available'])));
    }

    // networks and bridges of the interfaces
    foreach ($xml->devices->interface ?? [] as $iface) {
        $type = (string)$iface['type'];
        if ($type === 'network') {
            $network = (string)$iface->source['network'];
            if (!in_array($network, $dest['networks'], true)) {
                $error(t('Network %s does not exist on the destination.', $network));
            }
        }
        elseif ($type === 'bridge' && is_array($dest['bridges'])) {
            $bridge = (string)$iface->source['bridge'];
            if (!in_array($bridge, $dest['bridges'], true)) {
                $error(t('Host bridge %s does not exist on the destination.', $bridge));
            }
        }
    }

    // disk files: their directory has to be a storage pool on the destination
    foreach ($xml->devices->disk ?? [] as $disk) {
        if ((string)$disk['type'] !== 'file' || !isset($disk->source['file'])) {
            continue;
        }
        $file = (string)$disk->source['file'];
        $dir = rtrim(dirname($file), '/');
        if (in_array($dir, $dest['pool_paths'], true)) {
            continue;
        }
        if ($active && $copy_storage && (string)$disk['device'] === 'disk') {
            $error(t('No storage pool at %s on the destination for the copied disk %s.', $dir, basename($file)));
        }
        else {
            $warning(t('%s is not in a storage pool on the destination: it has to be on shared storage at the same path.', $file));
        }
    }
    if (!$active && $copy_storage) {
        $warning(t('A shut off machine moves as its definition only, its disks are not copied.'));
    }

    // processor: host-passthrough exposes the source CPU to the guest
    $mode = isset($xml->cpu) ? (string)($xml->cpu['mode'] ?? 'custom') : '';
    $dest_cpu = $dest['cpu'] ?? ['vendor' => '', 'model' => ''];
    if ($mode !== '' && $source_cpu['vendor'] !== '' && $dest_cpu['vendor'] !== '') {
        if ($source_cpu['vendor'] !== $dest_cpu['vendor']) {
            $text = t('Processors from different vendors (%s, %s).', $source_cpu['vendor'], $dest_cpu['vendor']);
            if ($mode === 'host-passthrough' && $active) {
                $error($text.' '.t('A running machine with the host CPU passed through cannot move live.'));
            }
            else {
                $warning($text);
            }
        }
        elseif ($mode === 'host-passthrough' && $active && $source_cpu['model'] !== $dest_cpu['model']) {
            $warning(t('Different processor models (%s, %s): with the host CPU passed through the guest may crash after a live migration.', $source_cpu['model'], $dest_cpu['model']));
        }
    }
    return $problems;
}

// memory of a machine in bytes: <currentMemory>, else <memory>
function cluster_domain_memory(SimpleXMLElement $xml) {
    $element = isset($xml->currentMemory) ? $xml->currentMemory : $xml->memory;
    return (int)$element * cluster_memory_unit((string)($element['unit'] ?? 'KiB'));
}

function cluster_memory_unit($unit) {
    return match (strtolower($unit)) {
        'b', 'bytes' => 1,
        'k', 'kib'   => 1024,
        'kb'         => 1000,
        'm', 'mib'   => 1024 ** 2,
        'mb'         => 1000 ** 2,
        'g', 'gib'   => 1024 ** 3,
        'gb'         => 1000 ** 3,
        't', 'tib'   => 1024 ** 4,
        'tb'         => 1000 ** 4,
        default      => 1024,
    };
}

function cluster_has_errors(array $problems) {
    return in_array('error', array_column($problems, 'level'), true);
}

/**
 * destination for each machine of an evacuated host: the one with the most free
 * memory among those without errors, memory taken by earlier picks counted;
 * $machines: [name => [xml, active]], $targets: key => facts
 * @return array<string, array{dest: ?string, problems: list<array{level: string, text: string}>}>
 */
function cluster_evacuation_plan(array $machines, array $targets, $copy_storage, array $source_cpu) {
    $plan = [];
    foreach ($machines as $name => [$xml, $active]) {
        $best = null;
        $best_problems = [];
        $first_problems = null;
        foreach ($targets as $key => $facts) {
            $problems = cluster_migration_problems($xml, $active, $copy_storage, $facts, $source_cpu);
            if (cluster_has_errors($problems)) {
                $first_problems ??= $problems;
                continue;
            }
            if ($best === null || $facts['memory_available'] > $targets[$best]['memory_available']) {
                $best = $key;
                $best_problems = $problems;
            }
        }
        if ($best !== null) {
            $parsed = @simplexml_load_string((string)$xml);
            if ($active && $parsed) {
                $targets[$best]['memory_available'] -= cluster_domain_memory($parsed);
            }
            // two machines of the same name cannot go to one host
            $targets[$best]['domains'][] = $name;
        }
        $plan[$name] = ['dest' => $best, 'problems' => $best !== null ? $best_problems : ($first_problems ?? [])];
    }
    return $plan;
}

/**
 * every connection with its host summary and machines, for the cluster page
 * @return list<array<string, mixed>>
 */
function cluster_overview() {
    $hosts = [];
    foreach (connections_list() as $key => $conn) {
        $host = ['key' => $key, 'label' => $conn['label'], 'uri' => $conn['uri'], 'readonly' => (bool)$conn['readonly'], 'up' => false, 'vms' => []];
        $con = @libvirt_connect($conn['uri'], true);
        if (!$con) {
            $hosts[] = $host;
            continue;
        }
        $node = @libvirt_node_get_info($con) ?: [];
        $memory = node_memory(@libvirt_node_get_mem_stats($con) ?: []);
        $cpu = db_query("SELECT cpu FROM stats_minute WHERE conn = ? AND domain = '' AND ts >= ? ORDER BY ts DESC LIMIT 1",
            [$key, time() - 180])->fetchColumn();
        $pool_capacity = $pool_available = 0;
        foreach (@libvirt_list_storagepools($con) ?: [] as $pool_name) {
            $pool = @libvirt_storagepool_lookup_by_name($con, $pool_name);
            if ($pool && @libvirt_storagepool_is_active($pool)) {
                $info = libvirt_storagepool_get_info($pool);
                $pool_capacity += (int)$info['capacity'];
                $pool_available += (int)$info['available'];
            }
        }
        $tags = tags_by_machine($key);
        $vcpus = $vm_memory = $running = 0;
        $visible = machine_filter_visible(array_column(domain_list($con), 'name'), $key);
        foreach (domain_overview($con, $visible) as $vm) {
            $vm['tags'] = $tags[$vm['name']] ?? [];
            $host['vms'][] = $vm;
            if ($vm['active']) {
                $running++;
                $vcpus += $vm['vcpus'];
                $vm_memory += $vm['mem_total'];
            }
        }
        $host = array_merge($host, [
            'up'             => true,
            'cpus'           => (int)($node['cpus'] ?? 0),
            'cpu_percent'    => $cpu !== false && $cpu !== null ? (float)$cpu : null,
            'memory'         => $memory,
            'pool_capacity'  => $pool_capacity,
            'pool_available' => $pool_available,
            'running'        => $running,
            'vcpus'          => $vcpus,
            'vm_memory'      => $vm_memory,
        ]);
        $hosts[] = $host;
    }
    return $hosts;
}
