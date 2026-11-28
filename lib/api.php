<?php

// REST API (api.php/v1/...): Bearer token authentication, JSON in and out,
// permissions of the token owner's role

class ApiError extends RuntimeException {}

// method, path pattern, handler, access: catalog (lists used to create machines), machine
// (machines the user may see; the handlers check the machine itself), create, jobs (see api_access())
const API_ROUTES = [
    ['GET',    '#^/v1/connections$#',                              'api_connections',     'catalog'],
    ['GET',    '#^/v1/domains$#',                                  'api_domains',         'machine'],
    ['GET',    '#^/v1/domains/([^/]+)$#',                          'api_domain',          'machine'],
    ['GET',    '#^/v1/domains/([^/]+)/stats$#',                    'api_domain_stats',    'machine'],
    ['GET',    '#^/v1/domains/([^/]+)/history$#',                  'api_domain_history',  'machine'],
    ['POST',   '#^/v1/domains/([^/]+)/actions/([a-z]+)$#',         'api_domain_action',   'machine'],
    ['GET',    '#^/v1/domains/([^/]+)/snapshots$#',                'api_snapshots',       'machine'],
    ['POST',   '#^/v1/domains/([^/]+)/snapshots$#',                'api_snapshot_create', 'machine'],
    ['POST',   '#^/v1/domains/([^/]+)/snapshots/([^/]+)/revert$#', 'api_snapshot_revert', 'machine'],
    ['DELETE', '#^/v1/domains/([^/]+)/snapshots/([^/]+)$#',        'api_snapshot_delete', 'machine'],
    ['POST',   '#^/v1/domains/([^/]+)/clone$#',                    'api_domain_clone',    'create'],
    ['PUT',    '#^/v1/domains/([^/]+)/tags$#',                     'api_domain_tags',     'machine'],
    ['GET',    '#^/v1/domains/([^/]+)/backups$#',                  'api_domain_backups',  'machine'],
    ['POST',   '#^/v1/domains/([^/]+)/backups$#',                  'api_backup_create',   'machine'],
    ['GET',    '#^/v1/backups$#',                                  'api_backups',         'view'],
    ['POST',   '#^/v1/backups/([^/]+)/([^/]+)/restore$#',          'api_backup_restore',  'restore'],
    ['POST',   '#^/v1/cloud$#',                                    'api_cloud_create',    'create'],
    ['POST',   '#^/v1/import$#',                                   'api_import',          'restore'],
    ['GET',    '#^/v1/cloud/images$#',                             'api_cloud_images',    'catalog'],
    ['GET',    '#^/v1/ssh-keys$#',                                 'api_ssh_keys',        'catalog'],
    ['GET',    '#^/v1/jobs$#',                                     'api_jobs',            'jobs'],
    ['GET',    '#^/v1/jobs/([0-9]+)$#',                            'api_job',             'jobs'],
    ['GET',    '#^/v1/networks$#',                                 'api_networks',        'catalog'],
    ['GET',    '#^/v1/pools$#',                                    'api_pools',           'catalog'],
];

// [handler, permission, arguments]; throws ApiError 404/405
function api_route($method, $path) {
    $allowed = [];
    foreach (API_ROUTES as [$route_method, $pattern, $handler, $permission]) {
        if (preg_match($pattern, $path, $m)) {
            if ($route_method === $method) {
                return [$handler, $permission, array_map('rawurldecode', array_slice($m, 1))];
            }
            $allowed[] = $route_method;
        }
    }
    throw new ApiError($allowed ? 'method not allowed, use '.implode(', ', $allowed) : 'not found', $allowed ? 405 : 404);
}

// token from "Authorization: Bearer <token>"
function api_bearer_token(array $server) {
    $header = (string)($server['HTTP_AUTHORIZATION'] ?? $server['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
    return preg_match('/^Bearer\s+(\S+)$/i', $header, $m) ? $m[1] : '';
}

function api_json_body() {
    $raw = (string)file_get_contents('php://input');
    if ($raw === '') {
        return [];
    }
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        throw new ApiError('request body must be a JSON object', 400);
    }
    return $data;
}

// route access of a role; machine routes are open to own-machine roles, the
// handlers then check the machine (api_lookup)
function api_access($role, $access) {
    return match ($access) {
        'machine' => role_allows($role, 'view') || role_allows($role, 'own'),
        'jobs'    => role_allows($role, 'operate') || role_allows($role, 'create'),
        // lists needed to create machines (images, keys, pools, networks, connections)
        'catalog' => role_allows($role, 'view') || role_allows($role, 'create'),
        // restoring sees backups of all machines and creates one
        'restore' => role_allows($role, 'view') && role_allows($role, 'create'),
        default   => role_allows($role, $access),
    };
}

// a machine the token owner may see ($access view) or operate; machines of other
// users look like missing ones
function api_lookup($con, $name, $access = 'view') {
    if (!in_array($name, libvirt_list_domains($con) ?: [], true) || !machine_allowed('view', $name)) {
        throw new ApiError('machine not found', 404);
    }
    if ($access !== 'view' && !machine_allowed($access, $name)) {
        throw new ApiError('your role ('.current_user()['role'].') does not allow this', 403);
    }
    return libvirt_domain_lookup_by_name($con, $name);
}

function api_require_writable() {
    if (connection_current()['readonly']) {
        throw new ApiError('connection is read-only', 403);
    }
}

// libvirt call result: logs the action and throws on failure
function api_libvirt_result($ok, $action, $target, $details = '') {
    $error = $ok ? '' : (string)libvirt_get_last_error();
    action_log($action, $target, (bool)$ok, trim($details.' '.$error.' (api)'));
    if (!$ok) {
        throw new ApiError($error ?: 'libvirt error', 409);
    }
}

function api_connections($con) {
    $list = [];
    foreach (connections_list() as $key => $c) {
        $list[] = ['key' => $key, 'label' => $c['label'], 'uri' => $c['uri'], 'readonly' => (bool)$c['readonly'], 'current' => $key === connection_current_key()];
    }
    return $list;
}

// ?tag= lists only the machines with the tag
function api_domains($con) {
    $visible = machine_filter_visible(array_column(domain_list($con), 'name'));
    $tags = tags_by_machine(connection_current_key());
    $tag = (string)($_GET['tag'] ?? '');
    $list = array_filter(domain_list($con), fn($d) => in_array($d['name'], $visible, true)
        && ($tag === '' || in_array($tag, $tags[$d['name']] ?? [], true)));
    return array_values(array_map(fn($d) => ['name' => $d['name'], 'state' => $d['label'], 'state_id' => $d['id'],
        'tags' => $tags[$d['name']] ?? []], $list));
}

// replaces the tags of the machine: {"tags": ["web", "production"]}
function api_domain_tags($con, $name) {
    api_lookup($con, $name, 'operate');
    try {
        $tags = tags_parse((array)(api_json_body()['tags'] ?? []));
    }
    catch (InvalidArgumentException $e) {
        throw new ApiError($e->getMessage(), 400);
    }
    machine_tags_set(connection_current_key(), $name, $tags);
    action_log('tags', $name, true, implode(', ', $tags).' (api)');
    return ['ok' => true, 'tags' => $tags];
}

function api_domain($con, $name) {
    $res = api_lookup($con, $name);
    $info = libvirt_domain_get_info($res);
    $active = (bool)libvirt_domain_is_active($res);
    $xml = domain_xml($res);
    return [
        'name'       => $name,
        'uuid'       => libvirt_domain_get_uuid_string($res),
        'title'      => $xml ? trim((string)$xml->title) : '',
        'description' => $xml ? (string)$xml->description : '',
        'state'      => domain_state($info['state'])['label'],
        'memory_mb'  => (int)round($info['memory'] / 1024),
        'vcpus'      => (int)$info['nrVirtCpu'],
        'autostart'  => (bool)libvirt_domain_get_autostart($res),
        'disks'      => $xml ? domain_disks($res, $xml) : [],
        'interfaces' => $xml ? domain_interfaces($res, $xml, $active) : [],
        'graphics'   => $xml ? domain_graphics($xml) : null,
        'tags'       => machine_tags(connection_current_key(), $name),
    ];
}

function api_domain_stats($con, $name) {
    api_lookup($con, $name);
    $stats = @libvirt_connect_get_all_domain_stats($con, 0, 0) ?: [];
    return ['time' => microtime(true), 'counters' => isset($stats[$name]) ? stats_counters($stats[$name]) : null];
}

// usage history for ?range= (see HISTORY_RANGES), default 24h
function api_domain_history($con, $name) {
    api_lookup($con, $name);
    $range = (string)($_GET['range'] ?? '24h');
    if (!isset(HISTORY_RANGES[$range])) {
        throw new ApiError('unknown range, use: '.implode(', ', array_keys(HISTORY_RANGES)), 400);
    }
    return history_series(connection_current_key(), $name, $range, time());
}

function api_domain_action($con, $name, $action) {
    api_require_writable();
    $res = api_lookup($con, $name, 'operate');
    if (!isset(DOMAIN_POWER_ACTIONS[$action])) {
        throw new ApiError('unknown action, use: '.implode(', ', array_keys(DOMAIN_POWER_ACTIONS)), 400);
    }
    api_libvirt_result(DOMAIN_POWER_ACTIONS[$action][0]($res), $action, $name);
    return ['ok' => true, 'message' => DOMAIN_POWER_ACTIONS[$action][1]];
}

function api_snapshots($con, $name) {
    // keep the domain in a variable until the snapshots are released
    $res = api_lookup($con, $name);
    return domain_snapshots($res);
}

function api_snapshot_create($con, $name) {
    api_require_writable();
    $res = api_lookup($con, $name, 'operate');
    $body = api_json_body();
    $snapshot = (string)($body['name'] ?? date('Y-m-d_H-i-s'));
    if (!preg_match(DOMAIN_NAME_PATTERN, $snapshot)) {
        throw new ApiError('invalid snapshot name', 400);
    }
    api_libvirt_result(libvirt_domain_snapshot_create_xml($res, domain_snapshot_xml($snapshot, (string)($body['description'] ?? ''))),
        'snapshot_create', $name, $snapshot);
    return ['ok' => true, 'name' => $snapshot];
}

// runs $operation on the snapshot; the snapshot resource is released before
// the domain (see the note at domain_snapshots())
function api_snapshot_call($con, $name, $snapshot, $operation) {
    $res = api_lookup($con, $name, 'operate');
    if (!in_array($snapshot, libvirt_list_domain_snapshots($res) ?: [], true)) {
        throw new ApiError('snapshot not found', 404);
    }
    $snap = libvirt_domain_snapshot_lookup_by_name($res, $snapshot);
    $ok = $operation($snap);
    unset($snap);
    return $ok;
}

function api_snapshot_revert($con, $name, $snapshot) {
    api_require_writable();
    api_libvirt_result(api_snapshot_call($con, $name, $snapshot, 'libvirt_domain_snapshot_revert'), 'snapshot_revert', $name, $snapshot);
    return ['ok' => true];
}

function api_snapshot_delete($con, $name, $snapshot) {
    api_require_writable();
    api_libvirt_result(api_snapshot_call($con, $name, $snapshot, 'libvirt_domain_snapshot_delete'), 'snapshot_delete', $name, $snapshot);
    return ['ok' => true];
}

function api_domain_clone($con, $name) {
    api_require_writable();
    $res = api_lookup($con, $name, 'operate');
    $target = (string)(api_json_body()['name'] ?? '');
    if (libvirt_domain_is_active($res)) {
        throw new ApiError('shut the machine down first', 409);
    }
    if (!preg_match(DOMAIN_NAME_PATTERN, $target)) {
        throw new ApiError('invalid name', 400);
    }
    if (in_array($target, libvirt_list_domains($con) ?: [], true) || job_pending('clone', 'name', $target)) {
        throw new ApiError('machine already exists', 409);
    }
    $xml = (string)libvirt_domain_get_xml_desc($res, null, VIR_DOMAIN_XML_INACTIVE);
    $modes = vm_clone_disk_modes($xml, (array)(api_json_body()['disks'] ?? []));
    if (($quota = quota_check($con, quota_clone_add($con, $res, $xml, $modes))) !== '') {
        throw new ApiError($quota, 403);
    }
    $id = job_create('clone', ['source' => $name, 'name' => $target, 'disks' => $modes] + owner_job_params());
    action_log('clone_queued', $name, true, $target.' (job #'.$id.', api)');
    return ['ok' => true, 'job' => $id];
}

// backup as returned by the API (no local paths)
function api_backup_row(array $b) {
    return ['machine' => $b['machine'], 'id' => $b['id'], 'created' => (int)$b['created_at'], 'size' => (int)$b['size'],
        'consistency' => $b['consistency'], 'schedule' => $b['schedule'], 'disks' => array_column($b['disks'], 'target')];
}

function api_domain_backups($con, $name) {
    api_lookup($con, $name);
    return array_map('api_backup_row', backup_list(connection_current_key(), $name));
}

function api_backup_create($con, $name) {
    api_require_writable();
    api_lookup($con, $name, 'operate');
    $id = backup_queue(connection_current_key(), $name, current_user()['username']);
    if (!$id) {
        throw new ApiError('a backup of the machine is already queued or running', 409);
    }
    action_log('backup_queued', $name, true, 'job #'.$id.', api');
    return ['ok' => true, 'job' => $id];
}

// backups of all machines of the connection, also of deleted ones
function api_backups($con) {
    $list = [];
    foreach (backup_list_all(connection_current_key()) as $backups) {
        array_push($list, ...array_map('api_backup_row', $backups));
    }
    return $list;
}

function api_backup_restore($con, $machine, $backup_id) {
    api_require_writable();
    $backup = backup_find(connection_current_key(), $machine, $backup_id);
    if (!$backup) {
        throw new ApiError('backup not found', 404);
    }
    $body = api_json_body();
    $name = (string)($body['name'] ?? '');
    $pool = (string)($body['pool'] ?? '');
    if ($problem = backup_restore_problem($con, $backup, $name, $pool)) {
        throw new ApiError($problem, str_contains($problem, 'exists') ? 409 : 400);
    }
    if (job_pending('backup_restore', 'name', $name)) {
        throw new ApiError('machine already exists', 409);
    }
    $id = job_create('backup_restore', ['conn' => connection_current_key(), 'machine' => $machine, 'backup' => $backup['id'],
        'name' => $name, 'pool' => $pool, 'start' => !empty($body['start'])] + owner_job_params());
    action_log('backup_restore_queued', $name, true, $machine.' '.$backup['id'].' (job #'.$id.', api)');
    return ['ok' => true, 'job' => $id];
}

// imports a machine from a URL or a file in a storage pool (uploads only in the panel)
function api_import($con) {
    api_require_writable();
    $body = api_json_body();
    if (($body['source'] ?? '') === 'upload') {
        throw new ApiError('uploads are possible in the panel only; use source url or volume', 400);
    }
    ['errors' => $errors, 'params' => $params] = import_request($con, $body);
    if ($errors) {
        throw new ApiError(implode(' ', $errors), 400);
    }
    $id = job_create('import', $params + owner_job_params());
    action_log('import_queued', $params['name'], true, ($params['url'] ?: $params['volume']).' (job #'.$id.', api)');
    return ['ok' => true, 'job' => $id];
}

function api_cloud_images($con) {
    $downloaded = cloud_downloaded($con);
    $list = [];
    foreach (cloud_catalog() as $key => $image) {
        $list[] = ['key' => $key, 'label' => $image['label'], 'downloaded' => isset($downloaded[$key]), 'pool' => $downloaded[$key]['pool'] ?? null];
    }
    return $list;
}

// saved SSH keys of the token owner (ids for ssh_key_ids in POST /cloud)
function api_ssh_keys($con) {
    return array_map(fn($k) => [
        'id' => (int)$k['id'], 'name' => $k['name'], 'fingerprint' => $k['fingerprint'],
        'public_key' => $k['public_key'], 'created_at' => (int)$k['created_at'],
    ], ssh_key_list(current_user()['id']));
}

function api_cloud_create($con) {
    api_require_writable();
    ['errors' => $errors, 'params' => $params] = cloud_create_request($con, api_json_body());
    if ($errors) {
        throw new ApiError(implode(' ', $errors), 400);
    }
    $id = job_create('cloud_create', $params + owner_job_params());
    action_log('cloud_create_queued', $params['name'], true, 'job #'.$id.' (api)');
    return ['ok' => true, 'job' => $id];
}

function api_jobs($con) {
    return array_values(array_map('api_job_view', array_filter(job_list(100), 'job_visible')));
}

function api_job($con, $id) {
    foreach (job_list(1000) as $job) {
        if ((int)$job['id'] === (int)$id && job_visible($job)) {
            return api_job_view($job);
        }
    }
    throw new ApiError('job not found', 404);
}

function api_job_view(array $job) {
    return [
        'id' => (int)$job['id'], 'type' => $job['type'], 'target' => $job['params']['name'] ?? null,
        'status' => $job['status'], 'progress' => $job['progress'] === null ? null : (int)$job['progress'],
        'message' => $job['message'], 'user' => $job['username'],
        'created_at' => (int)$job['created_at'], 'finished_at' => $job['finished_at'] ? (int)$job['finished_at'] : null,
    ];
}

function api_networks($con) {
    $list = [];
    foreach (libvirt_list_networks($con) ?: [] as $name) {
        $net = libvirt_network_get($con, $name);
        $info = $net ? (libvirt_network_get_information($net) ?: []) : [];
        $list[] = ['name' => $name, 'active' => $net && libvirt_network_get_active($net), 'ip_range' => $info['ip_range'] ?? null];
    }
    return $list;
}

function api_pools($con) {
    $list = [];
    foreach (libvirt_list_storagepools($con) ?: [] as $name) {
        $pool = libvirt_storagepool_lookup_by_name($con, $name);
        $info = libvirt_storagepool_get_info($pool);
        $list[] = ['name' => $name, 'active' => (bool)libvirt_storagepool_is_active($pool),
            'capacity' => (int)$info['capacity'], 'allocation' => (int)$info['allocation'], 'available' => (int)$info['available']];
    }
    return $list;
}
