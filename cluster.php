<?php

// all hypervisors together: host summary, machines of every connection and
// evacuating a host (its machines migrated to the others) for maintenance
require_once 'function.php';
require_permission('view');

// writable connections other than $source with their facts, for migrations from it
function cluster_targets($source) {
    $targets = [];
    $list = connections_list();
    foreach ($list as $key => $conn) {
        if ($key === $source || $conn['readonly'] || $conn['uri'] === $list[$source]['uri']) {
            continue;
        }
        $facts = cluster_host_facts(@libvirt_connect($conn['uri'], true), $conn['uri']);
        if ($facts['up']) {
            $targets[$key] = $facts;
        }
    }
    return $targets;
}

// evacuation plan of a connection: [name => [dest, problems, active]]
function cluster_plan($source, $include_stopped, $copy_storage) {
    $conn = connections_list()[$source];
    $con = @libvirt_connect($conn['uri'], true);
    if (!$con) {
        return null;
    }
    $machines = [];
    foreach (domain_list($con) as $d) {
        $active = in_array((int)$d['id'], [1, 2, 3], true);
        if (!$active && !$include_stopped) {
            continue;
        }
        $res = libvirt_domain_lookup_by_name($con, $d['name']);
        $xml = $res ? (string)libvirt_domain_get_xml_desc($res, null) : '';
        $machines[$d['name']] = [$xml, $active];
    }
    $source_cpu = cluster_host_cpu((string)@libvirt_connect_get_capabilities($con));
    $plan = cluster_evacuation_plan($machines, cluster_targets($source), $copy_storage, $source_cpu);
    foreach ($plan as $name => &$row) {
        $row['active'] = $machines[$name][1];
        $row['pending'] = job_pending('migrate', 'name', $name);
    }
    unset($row);
    return $plan;
}

$list = connections_list();
$plan_key = (string)($_GET['plan'] ?? $_POST['conn'] ?? '');
$include_stopped = !empty($_GET['stopped'] ?? $_POST['stopped'] ?? '');
$copy_storage = !empty($_GET['copy'] ?? $_POST['copy'] ?? '');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_require();
    require_permission('admin', 'cluster.php');
    if (($_POST['action'] ?? '') !== 'evacuate' || !isset($list[$plan_key]) || $list[$plan_key]['readonly']) {
        flash_set('danger', t('Select a writable hypervisor to evacuate.'));
        redirect('cluster.php');
    }
    $plan = cluster_plan($plan_key, $include_stopped, $copy_storage);
    if ($plan === null) {
        flash_set('danger', t('The hypervisor %s does not answer.', $list[$plan_key]['label']));
        redirect('cluster.php');
    }
    $queued = $skipped = [];
    foreach ($plan as $name => $row) {
        if ($row['pending'] || $row['dest'] === null) {
            $skipped[] = $name;
            continue;
        }
        $id = job_create('migrate', ['name' => $name, 'conn' => $plan_key, 'dest' => $row['dest'], 'copy_storage' => $copy_storage], $plan_key);
        action_log('migrate_queued', $name, true, $list[$row['dest']]['uri'].' (job #'.$id.', evacuation)');
        $queued[] = $name;
    }
    action_log('evacuate', $list[$plan_key]['uri'], (bool)$queued, 'queued: '.implode(', ', $queued).($skipped ? '; skipped: '.implode(', ', $skipped) : ''));
    if (!$queued) {
        flash_set('warning', t('No machine can be moved from %s.', $list[$plan_key]['label']));
        redirect('cluster.php?plan='.urlencode($plan_key).($include_stopped ? '&stopped=1' : '').($copy_storage ? '&copy=1' : ''));
    }
    flash_set($skipped ? 'warning' : 'success', t('Migration of %d machines from %s started in the background.', count($queued), $list[$plan_key]['label'])
        .($skipped ? ' '.t('Left on the host: %s.', implode(', ', $skipped)) : ''));
    redirect('jobs.php');
}

$hosts = cluster_overview();
$pct = fn($part, $whole) => $whole > 0 ? (int)min(100, round($part / $whole * 100)) : 0;
$totals = ['hosts' => count($hosts), 'up' => 0, 'vms' => 0, 'running' => 0, 'mem_total' => 0, 'mem_used' => 0];
foreach ($hosts as &$host) {
    if (!$host['up']) {
        continue;
    }
    $totals['up']++;
    $totals['vms'] += count($host['vms']);
    $totals['running'] += $host['running'];
    $totals['mem_total'] += $host['memory']['total'];
    $totals['mem_used'] += $host['memory']['used'];
    $host['pool_pct'] = $pct($host['pool_capacity'] - $host['pool_available'], $host['pool_capacity']);
    // memory given to running machines against the host memory (overcommit above 100 %)
    $host['vm_mem_pct'] = $pct($host['vm_memory'], $host['memory']['total']);
    $host['vms_text'] = t('%d running of %d', $host['running'], count($host['vms']));
    $host['cpu_text'] = ($host['cpu_percent'] !== null ? $host['cpu_percent'].' % - ' : '').t('%d vCPU on %d CPUs', $host['vcpus'], $host['cpus']);
    $host['mem_text'] = t('%s of %s', format_bytes($host['memory']['used']), format_bytes($host['memory']['total']));
    $host['vm_mem_text'] = t('assigned to running machines: %s (%d %%)', format_bytes($host['vm_memory']), $host['vm_mem_pct']);
    $host['pool_text'] = t('%s free of %s', format_bytes($host['pool_available']), format_bytes($host['pool_capacity']));
    foreach ($host['vms'] as &$vm) {
        $vm['mem_text'] = $vm['active'] && $vm['mem_source'] !== ''
            ? t('%s of %s', format_bytes($vm['mem_used']), format_bytes($vm['mem_total']))
            : format_bytes($vm['mem_total']);
    }
    unset($vm);
}
unset($host);
$totals['mem_pct'] = $pct($totals['mem_used'], $totals['mem_total']);

// machines of all hosts in one table, ?tag= limits it
$tag_filter = (string)($_GET['tag'] ?? '');
$vms = [];
foreach ($hosts as $host) {
    foreach ($host['vms'] as $vm) {
        if ($tag_filter === '' || in_array($tag_filter, $vm['tags'], true)) {
            $vms[] = $vm + ['conn' => $host['key'], 'conn_label' => $host['label']];
        }
    }
}
usort($vms, fn($a, $b) => strnatcasecmp($a['name'], $b['name']) ?: strcmp($a['conn_label'], $b['conn_label']));

$plan = null;
if (isset($list[$plan_key]) && can('admin')) {
    $plan = cluster_plan($plan_key, $include_stopped, $copy_storage);
    if ($plan === null) {
        flash_set('danger', t('The hypervisor %s does not answer.', $list[$plan_key]['label']));
        redirect('cluster.php');
    }
}

$smarty->assign('hosts', $hosts);
$smarty->assign('totals', $totals);
$smarty->assign('cluster_vms', $vms);
$smarty->assign('tag_filter', $tag_filter);
$smarty->assign('plan', $plan ?? []);
$smarty->assign('show_plan', $plan !== null);
$smarty->assign('plan_key', isset($list[$plan_key]) ? $plan_key : '');
$smarty->assign('plan_label', $list[$plan_key]['label'] ?? '');
$smarty->assign('plan_writable', isset($list[$plan_key]) && !$list[$plan_key]['readonly']);
$smarty->assign('include_stopped', $include_stopped);
$smarty->assign('copy_storage', $copy_storage);
$smarty->assign('conn_labels', array_map(fn($c) => $c['label'], $list));
$smarty->display('cluster.tpl');
