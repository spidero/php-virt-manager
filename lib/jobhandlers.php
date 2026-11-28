<?php

// background job implementations, executed by bin/cron.php (see lib/jobs.php)

const JOB_HANDLERS = [
    'clone'          => 'job_clone',
    'image_download' => 'job_image_download',
    'cloud_create'   => 'job_cloud_create',
    'volume_clone'   => 'job_volume_clone',
    'iso_download'   => 'job_iso_download',
    'migrate'        => 'job_migrate',
    'volume_move'    => 'job_volume_move',
    'backup'         => 'job_backup',
    'backup_restore' => 'job_backup_restore',
    'import'         => 'job_import',
];

// params: name, dest (connection key), copy_storage; a running machine moves live,
// a shut off one as its definition only; it stays on the destination for good
function job_migrate(array $params, $con, $job_id, $uri) {
    $name = (string)$params['name'];
    $dest = connections_list()[(string)$params['dest']] ?? null;
    if (!$dest) {
        throw new RuntimeException('unknown destination connection '.$params['dest']);
    }
    $res = libvirt_domain_lookup_by_name($con, $name);
    if (!$res) {
        throw new RuntimeException('machine not found');
    }
    $live = (bool)libvirt_domain_is_active($res);
    $args = ['migrate', '--persistent', '--undefinesource', '--verbose'];
    $args[] = $live ? '--live' : '--offline';
    if ($live && !empty($params['copy_storage'])) {
        $args[] = '--copy-storage-all';
    }
    array_push($args, $name, $dest['uri']);
    job_progress($job_id, ($live ? 'live migration' : 'moving the definition').' to '.$dest['label']);
    [$status, $output] = domain_virsh($uri, $args, function ($output) use ($job_id) {
        // virsh --verbose prints "Migration: [ 45 %]"
        if (preg_match_all('/Migration: \[\s*(\d+)\s*%\]/', (string)$output, $m)) {
            job_progress($job_id, 'migrating', (int)end($m[1]));
        }
    });
    if ($status !== 0) {
        throw new RuntimeException('migration failed: '.trim(preg_replace('/Migration: \[[^\]]*\]\s*/', '', $output)));
    }
    domain_move_references((string)$params['conn'], (string)$params['dest'], $name);
    return ($live ? 'migrated live' : 'moved (shut off)').' to '.$dest['label'];
}

// params: url, pool, name (volume name ending with .iso)
function job_iso_download(array $params, $con, $job_id, $uri) {
    $pool = libvirt_storagepool_lookup_by_name($con, (string)$params['pool']);
    if (!$pool || !libvirt_storagepool_is_active($pool)) {
        throw new RuntimeException('storage pool not active');
    }
    if (in_array((string)$params['name'], libvirt_storagepool_list_volumes($pool) ?: [], true)) {
        throw new RuntimeException('volume '.$params['name'].' already exists');
    }
    $file = data_path('tmp/iso-'.$job_id.'.iso');
    try {
        cloud_download((string)$params['url'], $file, job_progress_reporter($job_id, 'download'));
        $size = (int)filesize($file);
        cloud_upload_file($con, $uri, $pool, (string)$params['name'], $file, job_progress_reporter($job_id, 'copying to the storage pool'));
    }
    finally {
        @unlink($file);
    }
    return $params['name'].' saved to '.$params['pool'].' ('.format_bytes($size).')';
}

// params: pool, source (volume name), name (new volume name)
function job_volume_clone(array $params, $con, $job_id, $uri) {
    $pool = libvirt_storagepool_lookup_by_name($con, (string)$params['pool']);
    $source = $pool ? @libvirt_storagevolume_lookup_by_name($pool, (string)$params['source']) : false;
    if (!$source) {
        throw new RuntimeException('source volume not found');
    }
    if (in_array((string)$params['name'], libvirt_storagepool_list_volumes($pool) ?: [], true)) {
        throw new RuntimeException('volume '.$params['name'].' already exists');
    }
    $info = libvirt_storagevolume_get_info($source);
    $format = (string)(simplexml_load_string((string)libvirt_storagevolume_get_xml_desc($source, null))->target->format['type'] ?? 'raw');
    job_progress($job_id, 'copying '.format_bytes($info['capacity']));
    $xml = '<volume><name>'.xml_escape((string)$params['name']).'</name>'
        ."<capacity unit='bytes'>".(int)$info['capacity'].'</capacity>'
        ."<target><format type='".xml_escape($format)."'/></target></volume>";
    if (!libvirt_storagevolume_create_xml_from($pool, $xml, $source)) {
        throw new RuntimeException('copy failed: '.libvirt_get_last_error());
    }
    return 'copied from '.$params['source'].' in '.$params['pool'];
}

// params: pool, volume, target (pool), path, image; copies the volume to the target
// pool under the same name, then deletes the original
function job_volume_move(array $params, $con, $job_id, $uri) {
    $pool_name = (string)$params['pool'];
    $name = (string)$params['volume'];
    $target_name = (string)$params['target'];
    // checked again: the pools or machines may have changed since the job was queued
    // (this job itself is "running", so the pending-move check is skipped)
    $pool = in_array($pool_name, libvirt_list_storagepools($con) ?: [], true) ? libvirt_storagepool_lookup_by_name($con, $pool_name) : false;
    $source = $pool ? @libvirt_storagevolume_lookup_by_name($pool, $name) : false;
    $target = isset(storage_active_pools($con)[$target_name]) ? libvirt_storagepool_lookup_by_name($con, $target_name) : false;
    if (!$source || !$target || $target_name === $pool_name) {
        throw new RuntimeException('source volume or target pool not found');
    }
    if (in_array($name, libvirt_storagepool_list_volumes($target) ?: [], true)) {
        throw new RuntimeException('volume '.$name.' already exists in '.$target_name);
    }
    if (in_array((string)libvirt_storagevolume_get_path($source), storage_sources_in_use($con), true)) {
        throw new RuntimeException('volume '.$name.' is used by a machine');
    }
    $info = libvirt_storagevolume_get_info($source);
    $format = (string)(simplexml_load_string((string)libvirt_storagevolume_get_xml_desc($source, null))->target->format['type'] ?? 'raw');
    job_progress($job_id, 'copying '.format_bytes($info['allocation']).' to '.$target_name);
    $xml = '<volume><name>'.xml_escape($name).'</name>'
        ."<capacity unit='bytes'>".(int)$info['capacity'].'</capacity>'
        ."<target><format type='".xml_escape($format)."'/></target></volume>";
    $copy = libvirt_storagevolume_create_xml_from($target, $xml, $source);
    if (!$copy) {
        $error = (string)libvirt_get_last_error();
        // a partly written copy must not stay behind
        if (in_array($name, libvirt_storagepool_list_volumes($target) ?: [], true)) {
            @libvirt_storagevolume_delete(libvirt_storagevolume_lookup_by_name($target, $name), 0);
        }
        throw new RuntimeException('copy failed: '.$error);
    }
    if ((int)libvirt_storagevolume_get_info($copy)['capacity'] !== (int)$info['capacity']) {
        libvirt_storagevolume_delete($copy, 0);
        throw new RuntimeException('the copy has a different size, the original was kept');
    }
    if (!libvirt_storagevolume_delete($source, 0)) {
        throw new RuntimeException('copied to '.$target_name.', but the original could not be deleted: '.libvirt_get_last_error());
    }
    return 'moved from '.$pool_name.' to '.$target_name.' ('.format_bytes($info['allocation']).')';
}

// returns a callback updating the job message at most every 2 seconds
function job_progress_reporter($job_id, $label) {
    $last = 0;
    return function ($done, $total) use ($job_id, $label, &$last) {
        if (time() - $last >= 2 && $total > 0) {
            $last = time();
            job_progress($job_id, sprintf('%s: %s / %s', $label, format_bytes($done), format_bytes($total)), $done * 100 / $total);
        }
    };
}

// params: image (catalog key), pool
function job_image_download(array $params, $con, $job_id, $uri) {
    $key = (string)$params['image'];
    $image = cloud_catalog(true)[$key] ?? null;
    $pool = libvirt_storagepool_lookup_by_name($con, (string)$params['pool']);
    if (!$image) {
        throw new RuntimeException('unknown image '.$key);
    }
    if (!$pool || !libvirt_storagepool_is_active($pool)) {
        throw new RuntimeException('storage pool not active');
    }
    if (in_array(cloud_volume_name($key), libvirt_storagepool_list_volumes($pool) ?: [], true)) {
        throw new RuntimeException('image already downloaded');
    }
    $file = data_path('tmp/image-'.$job_id.'.img');
    try {
        cloud_download($image['url'], $file, job_progress_reporter($job_id, 'download'));
        $size = (int)filesize($file);
        $vol = cloud_upload_file($con, $uri, $pool, cloud_volume_name($key), $file, job_progress_reporter($job_id, 'copying to the storage pool'));
        $format = (string)(simplexml_load_string((string)libvirt_storagevolume_get_xml_desc($vol, null))->target->format['type'] ?? '');
        if ($format !== 'qcow2') {
            libvirt_storagevolume_delete($vol, 0);
            throw new RuntimeException('the image is not in qcow2 format ('.$format.')');
        }
    }
    finally {
        @unlink($file);
    }
    return $image['label'].' saved to '.$params['pool'].' ('.format_bytes($size).')';
}

// params: name, image (base volume path), pool, memory, vcpus, disk, network,
// user, ssh_keys, password_hash, start
function job_cloud_create(array $params, $con, $job_id, $uri) {
    $name = (string)$params['name'];
    if (in_array($name, libvirt_list_domains($con) ?: [], true)) {
        throw new RuntimeException('machine '.$name.' already exists');
    }
    $base = libvirt_storagevolume_lookup_by_path($con, (string)$params['image']);
    $pool = libvirt_storagepool_lookup_by_name($con, (string)$params['pool']);
    if (!$base || !$pool) {
        throw new RuntimeException('base image or storage pool not found');
    }
    $created = [];
    $seed_dir = dirname(data_path('tmp/seed-'.$job_id.'/x'));
    try {
        job_progress($job_id, 'copying the base image');
        $disk_bytes = (int)$params['disk'] * 1024 ** 3;
        $base_bytes = (int)libvirt_storagevolume_get_info($base)['capacity'];
        $vol_xml = '<volume><name>'.xml_escape($name.'.qcow2').'</name>'
            ."<capacity unit='bytes'>".max($disk_bytes, $base_bytes).'</capacity>'
            ."<target><format type='qcow2'/></target></volume>";
        $disk = libvirt_storagevolume_create_xml_from($pool, $vol_xml, $base);
        if (!$disk) {
            throw new RuntimeException('copy of the base image failed: '.libvirt_get_last_error());
        }
        $created[] = $disk;
        // grow the disk when the copy kept the (smaller) size of the base image
        if ((int)libvirt_storagevolume_get_info($disk)['capacity'] < $disk_bytes
            && libvirt_storagevolume_resize($disk, $disk_bytes, 0) < 0) {
            throw new RuntimeException('resize failed: '.libvirt_get_last_error());
        }

        job_progress($job_id, 'building the cloud-init ISO');
        $user_data = cloud_user_data_combined(
            cloud_user_data($name, (string)$params['user'], (array)$params['ssh_keys'], (string)$params['password_hash'], (string)($params['sudo'] ?? 'nopasswd')),
            (string)($params['user_data_extra'] ?? ''));
        $iso = cloud_build_seed_iso($seed_dir, $user_data, cloud_meta_data($name), (string)($params['network_config'] ?? ''));
        $seed = cloud_upload_file($con, $uri, $pool, $name.'-seed.iso', $iso);
        $created[] = $seed;

        $xml = domain_new_xml($name, (int)$params['memory'], (int)$params['vcpus'],
            (string)libvirt_storagevolume_get_path($disk), (string)libvirt_storagevolume_get_path($seed),
            (string)$params['network'], ['hd'], 'scsi', console_serial_free_port($con));
        $res = libvirt_domain_define_xml($con, $xml);
        if (!$res) {
            throw new RuntimeException('define failed: '.libvirt_get_last_error());
        }
        owner_assign_new($params, $name);
    }
    catch (Throwable $e) {
        foreach ($created as $vol) {
            @libvirt_storagevolume_delete($vol, 0);
        }
        throw $e;
    }
    finally {
        foreach (glob($seed_dir.'/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($seed_dir);
    }
    if (!empty($params['start']) && !libvirt_domain_create($res)) {
        return 'created, but start failed: '.libvirt_get_last_error();
    }
    return 'created from '.basename((string)$params['image']).(!empty($params['start']) ? ' and started' : '');
}

// params: source (machine name), name (clone name)
function job_clone(array $params, $con, $job_id, $uri) {
    $source = (string)$params['source'];
    $name = (string)$params['name'];
    $res = libvirt_domain_lookup_by_name($con, $source);
    if (!$res) {
        throw new RuntimeException('source machine not found');
    }
    if (libvirt_domain_is_active($res)) {
        throw new RuntimeException('source machine must be shut off');
    }
    if (in_array($name, libvirt_list_domains($con) ?: [], true)) {
        throw new RuntimeException('machine '.$name.' already exists');
    }
    $xml = domain_definition_xml($res);

    $path_map = [];
    $created = [];
    // per disk: copy (default), share (same file) or skip (left out)
    $modes = (array)($params['disks'] ?? []);
    $skip = array_keys(array_filter($modes, fn($m) => $m === 'skip'));
    try {
        foreach (vm_disk_paths($xml) as $target => $path) {
            if (($modes[$target] ?? 'copy') !== 'copy') {
                continue;
            }
            $vol = libvirt_storagevolume_lookup_by_path($con, $path);
            if (!$vol) {
                throw new RuntimeException('disk '.$path.' is not a libvirt volume');
            }
            $pool = libvirt_storagepool_lookup_by_volume($vol);
            $info = libvirt_storagevolume_get_info($vol);
            $format = (string)(simplexml_load_string((string)libvirt_storagevolume_get_xml_desc($vol, null))->target->format['type'] ?? 'raw');
            $vol_xml = '<volume><name>'.xml_escape(vm_clone_volume_name($name, $target, $path)).'</name>'
                ."<capacity unit='bytes'>".(int)$info['capacity'].'</capacity>'
                ."<target><format type='".xml_escape($format)."'/></target></volume>";
            $new = libvirt_storagevolume_create_xml_from($pool, $vol_xml, $vol);
            if (!$new) {
                throw new RuntimeException('copy of '.$path.' failed: '.libvirt_get_last_error());
            }
            $created[] = $new;
            $path_map[$path] = (string)libvirt_storagevolume_get_path($new);
        }
        if (!libvirt_domain_define_xml($con, vm_xml_clone($xml, $name, $path_map, $skip))) {
            throw new RuntimeException('define failed: '.libvirt_get_last_error());
        }
        owner_assign_new($params, $name);
    }
    catch (Throwable $e) {
        // do not leave copied disks behind
        foreach ($created as $vol) {
            @libvirt_storagevolume_delete($vol, 0);
        }
        throw $e;
    }
    $shared = count(array_filter($modes, fn($m) => $m === 'share'));
    return 'cloned from '.$source.', '.count($path_map).' disk(s) copied'
        .($shared ? ', '.$shared.' shared' : '').($skip ? ', '.count($skip).' left out' : '');
}
