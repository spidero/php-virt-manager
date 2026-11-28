<?php

// full machine backups: definition (domain.xml), disks and manifest.json in
// $backup_dir/<connection>/<machine>/<id>/, made by the "backup" job.
// Disks are read through libvirt (virsh vol-download), so remote hypervisors
// and the Docker image work the same way. A running machine gets a temporary
// external disk-only snapshot (quiesced when the guest agent answers), its
// frozen disks are copied, then the overlay is merged back (blockcommit --pivot).
// Restore defines a new machine from a backup, disks uploaded to a storage pool.

const BACKUP_SCHEDULE_PREFIX = 'auto-';
const BACKUP_ID_PATTERN = '/^(auto-\d+-)?\d{8}-\d{6}$/';

function backup_root() {
    return rtrim((string)($GLOBALS['backup_dir'] ?? ''), '/') ?: data_path('backups');
}

// directory of a machine's backups; names may contain spaces and other
// characters, so both parts are URL-encoded (reversible, safe as file names)
function backup_machine_dir($conn, $name) {
    return backup_root().'/'.backup_dirname($conn).'/'.backup_dirname($name);
}

// leading dots are encoded too, so "." and ".." never point elsewhere
function backup_dirname($value) {
    return preg_replace('/^\./', '%2E', rawurlencode((string)$value));
}

function backup_new_id($now, $schedule_id = null) {
    return ($schedule_id ? BACKUP_SCHEDULE_PREFIX.(int)$schedule_id.'-' : '').date('Ymd-His', $now);
}

// finished backups of a machine (newest first): manifest + id and size on disk
function backup_list($conn, $name) {
    $list = [];
    foreach (glob(backup_machine_dir($conn, $name).'/*/manifest.json') ?: [] as $file) {
        $backup = backup_read(dirname($file));
        if ($backup) {
            $list[] = $backup;
        }
    }
    usort($list, fn($a, $b) => $b['created_at'] <=> $a['created_at'] ?: strcmp($b['id'], $a['id']));
    return $list;
}

// all backups of a connection grouped by machine name, also of deleted machines
function backup_list_all($conn) {
    $all = [];
    foreach (glob(backup_root().'/'.backup_dirname($conn).'/*', GLOB_ONLYDIR) ?: [] as $dir) {
        $name = rawurldecode(basename($dir));
        $list = backup_list($conn, $name);
        if ($list) {
            $all[$name] = $list;
        }
    }
    uksort($all, 'strnatcasecmp');
    return $all;
}

function backup_read($dir) {
    $manifest = json_decode((string)@file_get_contents($dir.'/manifest.json'), true);
    if (!is_array($manifest) || !preg_match(BACKUP_ID_PATTERN, basename($dir))) {
        return null;
    }
    $manifest['id'] = basename($dir);
    $manifest['dir'] = $dir;
    $manifest['size'] = 0;
    foreach ($manifest['disks'] ?? [] as $disk) {
        $manifest['size'] += (int)@filesize($dir.'/'.$disk['file']);
    }
    return $manifest;
}

// one backup by id (validated: ids are directory names)
function backup_find($conn, $name, $id) {
    if (!preg_match(BACKUP_ID_PATTERN, (string)$id)) {
        return null;
    }
    return backup_read(backup_machine_dir($conn, $name).'/'.$id);
}

function backup_delete(array $backup) {
    foreach (glob($backup['dir'].'/*') ?: [] as $file) {
        @unlink($file);
    }
    @rmdir($backup['dir']);
    // the machine directory goes away with its last backup
    @rmdir(dirname($backup['dir']));
    return !is_dir($backup['dir']);
}

// ids to delete so that only the newest $keep backups of the schedule remain
function backup_expired(array $ids, $schedule_id, $keep) {
    $prefix = BACKUP_SCHEDULE_PREFIX.(int)$schedule_id.'-';
    $own = array_values(array_filter($ids, fn($id) => str_starts_with($id, $prefix)));
    sort($own);
    return array_slice($own, 0, max(0, count($own) - (int)$keep));
}

// disks to back up: [target => path] of file and block disks; network disks
// (rbd, iscsi URLs) cannot be read through a storage volume and stop the backup
function backup_disks($xml) {
    $doc = vm_dom($xml);
    $xpath = new DOMXPath($doc);
    $disks = [];
    foreach ($xpath->query("/domain/devices/disk[@device='disk']") ?: [] as $disk) {
        $target = $xpath->query('target/@dev', $disk)->item(0);
        $source = $xpath->query('source/@file|source/@dev', $disk)->item(0);
        if (!$target) {
            continue;
        }
        if (!$source) {
            throw new RuntimeException('disk '.$target->nodeValue.' has no file or block device source (network disks are not supported)');
        }
        $disks[$target->nodeValue] = $source->nodeValue;
    }
    if (!$disks) {
        throw new RuntimeException('the machine has no disks');
    }
    return $disks;
}

// file name of a disk in the backup: target + format extension
function backup_disk_file($target, $format) {
    return preg_replace('/[^A-Za-z0-9]/', '', (string)$target).'.'.($format === 'qcow2' ? 'qcow2' : 'img');
}

// arguments of "virsh snapshot-create-as" for the temporary overlays: external
// snapshot of the backed-up disks, none of the others (CD-ROMs, ...)
function backup_snapshot_args($name, $snap_name, array $overlays, array $all_targets, $quiesce) {
    $args = ['snapshot-create-as', $name, '--name', $snap_name, '--disk-only', '--atomic', '--no-metadata'];
    if ($quiesce) {
        $args[] = '--quiesce';
    }
    foreach ($all_targets as $target) {
        // commas separate diskspec fields, virsh escapes them by doubling
        $args[] = '--diskspec';
        $args[] = isset($overlays[$target])
            ? $target.',snapshot=external,file='.str_replace(',', ',,', $overlays[$target])
            : $target.',snapshot=no';
    }
    return $args;
}

// params: name, schedule (id, optional), keep (retention of the schedule)
function job_backup(array $params, $con, $job_id, $uri) {
    $name = (string)$params['name'];
    $conn = (string)$params['conn'];
    $res = libvirt_domain_lookup_by_name($con, $name);
    if (!$res) {
        throw new RuntimeException('machine not found');
    }
    $xml = domain_definition_xml($res);
    $live_xml = (string)libvirt_domain_get_xml_desc($res, 0);
    $disks = backup_disks($live_xml);

    // every disk must be a storage volume without a backing file
    $volumes = [];
    $needed = 0;
    foreach ($disks as $target => $path) {
        $vol = @libvirt_storagevolume_lookup_by_path($con, $path);
        if (!$vol) {
            throw new RuntimeException('disk '.$target.' ('.$path.') is not in a storage pool, refresh the pool or add its directory as a pool');
        }
        $vol_xml = simplexml_load_string((string)libvirt_storagevolume_get_xml_desc($vol, null));
        if (trim((string)($vol_xml->backingStore->path ?? '')) !== '') {
            throw new RuntimeException('disk '.$target.' has a backing file ('.$vol_xml->backingStore->path.'), which is not supported');
        }
        $info = libvirt_storagevolume_get_info($vol);
        $format = (string)($vol_xml->target->format['type'] ?? 'raw');
        $volumes[$target] = ['path' => $path, 'format' => $format, 'capacity' => (int)$info['capacity'],
            'allocation' => (int)$info['allocation'], 'file' => backup_disk_file($target, $format)];
        $needed += (int)$info['allocation'];
    }

    $now = time();
    $id = backup_new_id($now, $params['schedule'] ?? null);
    $final = backup_machine_dir($conn, $name).'/'.$id;
    $partial = $final.'.partial';
    if (!is_dir($partial) && !@mkdir($partial, 0750, true)) {
        throw new RuntimeException('cannot create '.$partial);
    }
    $free = @disk_free_space($partial);
    if ($free !== false && $free < $needed + 512 * 1024 ** 2) {
        @rmdir($partial);
        throw new RuntimeException('not enough space in the backup directory ('.format_bytes($needed).' needed, '.format_bytes($free).' free)');
    }

    $active = (bool)libvirt_domain_is_active($res);
    $consistency = 'shutoff';
    $overlays = [];
    $merge_error = '';
    try {
        if ($active) {
            // temporary overlays next to the disks; the originals stay unchanged while copied
            foreach ($volumes as $target => $v) {
                $overlays[$target] = $v['path'].'.pvm-backup-'.$job_id;
            }
            $targets = array_keys(vm_disk_devices($live_xml));
            $snap = 'pvm-backup-'.$job_id;
            job_progress($job_id, 'freezing the disks');
            [$status, $output] = domain_virsh($uri, backup_snapshot_args($name, $snap, $overlays, $targets, true));
            $consistency = 'quiesced';
            if ($status !== 0) {
                // no guest agent: crash-consistent, like a power cut
                [$status, $output] = domain_virsh($uri, backup_snapshot_args($name, $snap, $overlays, $targets, false));
                $consistency = 'crash';
            }
            if ($status !== 0) {
                $overlays = [];
                throw new RuntimeException('temporary snapshot failed: '.trim($output));
            }
        }

        $done = 0;
        foreach ($volumes as $target => $v) {
            $file = $partial.'/'.$v['file'];
            $label = 'copying '.$target.' ('.format_bytes($v['allocation']).')';
            job_progress($job_id, $label, $needed ? $done * 100 / $needed : null);
            $tick = function () use ($job_id, $label, $file, $done, $needed, $v) {
                clearstatcache(true, $file);
                // sparse output: the allocated blocks show the progress
                $stat = @stat($file);
                $written = $stat ? min($v['allocation'], (int)$stat['blocks'] * 512) : 0;
                job_progress($job_id, $label, $needed ? ($done + $written) * 100 / $needed : null);
            };
            [$status, $output] = domain_virsh($uri, ['vol-download', '--vol', $v['path'], '--file', $file, '--sparse'], $tick);
            if ($status !== 0) {
                throw new RuntimeException('copy of '.$target.' failed: '.trim($output));
            }
            $done += $v['allocation'];
        }
    }
    catch (Throwable $e) {
        backup_remove_dir($partial);
        throw $e;
    }
    finally {
        if ($overlays) {
            $merge_error = backup_merge_overlays($uri, $name, $overlays, $job_id);
        }
    }
    if ($merge_error !== '') {
        backup_remove_dir($partial);
        throw new RuntimeException($merge_error);
    }

    $manifest = [
        'format' => 1,
        'machine' => $name,
        'conn' => $conn,
        'uri' => $uri,
        'created_at' => $now,
        'consistency' => $consistency,
        'schedule' => isset($params['schedule']) ? (int)$params['schedule'] : null,
        'user' => (string)($params['user'] ?? ''),
        'memory_mb' => vm_memory_mb($xml),
        'disks' => array_map(fn($target, $v) => ['target' => $target, 'file' => $v['file'], 'format' => $v['format'],
            'capacity' => $v['capacity'], 'source' => $v['path']], array_keys($volumes), $volumes),
    ];
    file_put_contents($partial.'/domain.xml', $xml);
    file_put_contents($partial.'/manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
    if (!rename($partial, $final)) {
        backup_remove_dir($partial);
        throw new RuntimeException('cannot finish the backup directory '.$final);
    }

    $removed = 0;
    if (!empty($params['schedule'])) {
        $ids = array_column(backup_list($conn, $name), 'id');
        foreach (backup_expired($ids, (int)$params['schedule'], (int)($params['keep'] ?? 0)) as $old) {
            $backup = backup_find($conn, $name, $old);
            if ($backup && backup_delete($backup)) {
                $removed++;
            }
        }
    }
    $size = backup_read($final)['size'] ?? 0;
    return 'backup '.$id.' ('.format_bytes($size).', '.$consistency.')'.($removed ? ', '.$removed.' old removed' : '');
}

// merges the temporary overlays back into the disks; error message or ''
function backup_merge_overlays($uri, $name, array $overlays, $job_id) {
    job_progress($job_id, 'merging the temporary snapshot');
    $errors = [];
    foreach ($overlays as $target => $overlay) {
        [$status, $output] = domain_virsh($uri, ['blockcommit', $name, $target, '--active', '--pivot', '--wait', '--delete']);
        if ($status !== 0) {
            $errors[] = $target.': '.trim($output);
        }
    }
    return $errors
        ? 'merging the temporary snapshot failed, the machine still writes to '.implode(', ', $overlays)
            .' - run "virsh blockcommit '.$name.' <disk> --active --pivot" ('.implode('; ', $errors).')'
        : '';
}

function backup_remove_dir($dir) {
    foreach (glob($dir.'/*') ?: [] as $file) {
        @unlink($file);
    }
    @rmdir($dir);
    @rmdir(dirname($dir));
}

// problem with a restore request (message) or null; checked when queued and again in the job
function backup_restore_problem($con, array $backup, $name, $pool_name) {
    if (!preg_match(DOMAIN_NAME_PATTERN, $name)) {
        return t('Invalid machine name (letters, digits, . _ - only).');
    }
    if (in_array($name, libvirt_list_domains($con) ?: [], true)) {
        return t('Machine %s already exists.', $name);
    }
    $pools = storage_active_pools($con);
    if (!isset($pools[$pool_name])) {
        return t('Select an active storage pool.');
    }
    $pool = libvirt_storagepool_lookup_by_name($con, $pool_name);
    $existing = libvirt_storagepool_list_volumes($pool) ?: [];
    $needed = 0;
    foreach ($backup['disks'] as $disk) {
        if (in_array(vm_clone_volume_name($name, $disk['target'], $disk['file']), $existing, true)) {
            return t('Volume %s already exists.', vm_clone_volume_name($name, $disk['target'], $disk['file']));
        }
        $needed += (int)@filesize($backup['dir'].'/'.$disk['file']);
    }
    $free = (int)(libvirt_storagepool_get_info($pool)['available'] ?? 0);
    if ($free && $free < $needed) {
        return t('Not enough free space in pool %s (%s needed, %s free).', $pool_name, format_bytes($needed), format_bytes($free));
    }
    return null;
}

// params: machine (backed-up machine), backup (id), name (new machine), pool, start
function job_backup_restore(array $params, $con, $job_id, $uri) {
    $backup = backup_find((string)$params['conn'], (string)$params['machine'], (string)$params['backup']);
    if (!$backup) {
        throw new RuntimeException('backup not found');
    }
    $name = (string)$params['name'];
    if ($problem = backup_restore_problem($con, $backup, $name, (string)$params['pool'])) {
        throw new RuntimeException($problem);
    }
    $pool = libvirt_storagepool_lookup_by_name($con, (string)$params['pool']);
    $xml = (string)file_get_contents($backup['dir'].'/domain.xml');
    $created = [];
    $path_map = [];
    try {
        foreach ($backup['disks'] as $disk) {
            $vol = cloud_upload_file($con, $uri, $pool, vm_clone_volume_name($name, $disk['target'], $disk['file']),
                $backup['dir'].'/'.$disk['file'], job_progress_reporter($job_id, 'restoring '.$disk['target']));
            $created[] = $vol;
            $path_map[$disk['source']] = (string)libvirt_storagevolume_get_path($vol);
        }
        // disks missing from the map (not backed up) would point to the original files
        $skip = array_keys(array_diff_key(vm_disk_paths($xml), array_column($backup['disks'], 'source', 'target')));
        // CD/DVD images that no longer exist (e.g. the cloud-init ISO of a deleted machine)
        // would stop the machine from starting: they are ejected
        $new_xml = backup_eject_missing(vm_xml_clone($xml, $name, $path_map, $skip),
            fn($path) => (bool)@libvirt_storagevolume_lookup_by_path($con, $path));
        $res = libvirt_domain_define_xml($con, $new_xml);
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
    if (!empty($params['start']) && !libvirt_domain_create($res)) {
        return 'restored from '.$backup['id'].', but start failed: '.libvirt_get_last_error();
    }
    return 'restored from '.$params['machine'].' '.$backup['id'].(!empty($params['start']) ? ' and started' : '');
}

// ejects the CD/DVD media for which $exists(path) is false
function backup_eject_missing($xml, callable $exists) {
    $doc = vm_dom($xml);
    $xpath = new DOMXPath($doc);
    foreach (iterator_to_array($xpath->query("/domain/devices/disk[@device='cdrom']/source[@file]") ?: []) as $source) {
        if ($source instanceof DOMElement && !$exists($source->getAttribute('file'))) {
            $source->parentNode->removeChild($source);
        }
    }
    return vm_xml($doc);
}

// queues a backup unless one of the machine is already queued or running; job id or null
function backup_queue($conn, $name, $user, $schedule = null, $keep = 0) {
    foreach (db_query("SELECT params FROM jobs WHERE type = 'backup' AND conn = ? AND status IN ('queued', 'running')", [$conn])->fetchAll() as $job) {
        if ((json_decode($job['params'], true)['name'] ?? null) === $name) {
            return null;
        }
    }
    $params = ['name' => $name, 'conn' => $conn, 'user' => $user];
    if ($schedule) {
        $params += ['schedule' => (int)$schedule, 'keep' => (int)$keep];
    }
    return job_create('backup', $params, $conn, $user);
}
