<?php

// importing machines from other hypervisors: OVA/OVF (VMware, VirtualBox),
// VMDK, VHD, VHDX, VDI, qcow2 or raw disk images. The "import" job gets the file
// (URL download, browser upload or a volume already in a storage pool), uploads
// each disk to the pool and lets libvirt convert it to qcow2 (volume copy with
// another format runs qemu-img on the hypervisor, so remote hosts work too).
// VHDX is not detected by libvirt: it is converted with the local qemu-img first.

const IMPORT_FIRMWARES = ['bios', 'efi'];

// file type by content: ova (tar archive), vhdx, iso, or disk (left to libvirt)
function import_file_type($path) {
    $fh = @fopen($path, 'rb');
    if (!$fh) {
        throw new RuntimeException('cannot read '.basename($path));
    }
    $head = (string)fread($fh, 512);
    fseek($fh, 32769);
    $iso = (string)fread($fh, 5);
    fclose($fh);
    if (substr($head, 257, 5) === 'ustar') {
        return 'ova';
    }
    if (str_starts_with($head, 'vhdxfile')) {
        return 'vhdx';
    }
    if ($iso === 'CD001') {
        return 'iso';
    }
    return 'disk';
}

// OVF descriptor: memory (MB), vcpus, disk file names in the order of the
// virtual hardware, guest OS (windows or not), firmware (bios/efi)
function import_ovf_parse($xml) {
    $doc = new DOMDocument();
    if (!@$doc->loadXML((string)$xml, LIBXML_NONET)) {
        throw new RuntimeException('the OVF descriptor is not valid XML');
    }
    $xpath = new DOMXPath($doc);
    $attr = fn(DOMElement $el, $name) => (string)($el->getAttributeNS('http://schemas.dmtf.org/ovf/envelope/1', $name) ?: $el->getAttribute('ovf:'.$name) ?: $el->getAttribute($name));
    $files = [];
    foreach ($xpath->query("//*[local-name()='References']/*[local-name()='File']") ?: [] as $file) {
        if ($file instanceof DOMElement) {
            $files[$attr($file, 'id')] = $attr($file, 'href');
        }
    }
    $disks = [];
    foreach ($xpath->query("//*[local-name()='DiskSection']/*[local-name()='Disk']") ?: [] as $disk) {
        if ($disk instanceof DOMElement) {
            $disks[$attr($disk, 'diskId')] = $files[$attr($disk, 'fileRef')] ?? null;
        }
    }
    $result = ['memory_mb' => 0, 'vcpus' => 0, 'disks' => [], 'windows' => false, 'firmware' => 'bios', 'name' => ''];
    $text = fn(DOMNode $item, $name) => trim((string)($xpath->query("*[local-name()='".$name."']", $item)->item(0)->textContent ?? ''));
    foreach ($xpath->query("//*[local-name()='VirtualHardwareSection']/*[local-name()='Item' or local-name()='StorageItem']") ?: [] as $item) {
        $type = (int)$text($item, 'ResourceType');
        $quantity = (int)$text($item, 'VirtualQuantity');
        if ($type === 3) {
            $result['vcpus'] = $quantity;
        }
        elseif ($type === 4) {
            // AllocationUnits like "byte * 2^20" (MB) or "MegaBytes"/"GigaBytes"
            $units = strtolower($text($item, 'AllocationUnits'));
            $factor = str_contains($units, '2^30') || str_contains($units, 'giga') ? 1024
                : (str_contains($units, '2^10') || str_contains($units, 'kilo') ? 1 / 1024 : 1);
            $result['memory_mb'] = (int)round($quantity * $factor);
        }
        elseif ($type === 17 && preg_match('#/disk/(.+)$#', $text($item, 'HostResource'), $m) && !empty($disks[$m[1]])) {
            $result['disks'][] = $disks[$m[1]];
        }
    }
    // disks not referenced by a hardware item keep the order of the disk section
    foreach ($disks as $file) {
        if ($file !== null && !in_array($file, $result['disks'], true)) {
            $result['disks'][] = $file;
        }
    }
    foreach ($xpath->query("//*[local-name()='OperatingSystemSection']") ?: [] as $os) {
        if ($os instanceof DOMElement) {
            $os_type = strtolower($os->getAttribute('vmw:osType').' '.$text($os, 'Description'));
            $result['windows'] = str_contains($os_type, 'windows');
        }
    }
    foreach ($xpath->query("//*[local-name()='Config' and contains(@*[local-name()='key'], 'firmware')]") ?: [] as $config) {
        if ($config instanceof DOMElement && str_contains(strtolower($config->getAttribute('vmw:value')), 'efi')) {
            $result['firmware'] = 'efi';
        }
    }
    $name = $xpath->query("//*[local-name()='VirtualSystem']")->item(0);
    if ($name instanceof DOMElement) {
        $result['name'] = $attr($name, 'id');
    }
    return $result;
}

// archive member names that are safe to extract: plain relative names, no "..",
// no absolute paths
function import_safe_member($name) {
    return $name !== '' && $name[0] !== '/' && !preg_match('#(^|/)\.\.(/|$)#', $name) && !str_contains($name, "\0");
}

// extracts the OVF and its disks from an OVA into $dir: [ovf info, [disk paths]]
function import_ova_extract($ova, $dir) {
    [$status, $output] = cloud_run(['tar', '-tf', $ova]);
    if ($status !== 0) {
        throw new RuntimeException('cannot read the OVA archive: '.trim($output));
    }
    $members = array_values(array_filter(array_map('trim', explode("\n", $output))));
    $ovf = array_values(array_filter($members, fn($m) => str_ends_with(strtolower($m), '.ovf')))[0] ?? null;
    if ($ovf === null || !import_safe_member($ovf)) {
        throw new RuntimeException('the OVA contains no OVF descriptor');
    }
    if (!is_dir($dir) && !mkdir($dir, 0770, true)) {
        throw new RuntimeException('cannot create '.$dir);
    }
    [$status, $output] = cloud_run(['tar', '-xf', $ova, '-C', $dir, '--no-same-owner', '--', $ovf]);
    if ($status !== 0) {
        throw new RuntimeException('cannot extract '.$ovf.': '.trim($output));
    }
    $info = import_ovf_parse(file_get_contents($dir.'/'.$ovf));
    if (!$info['disks']) {
        throw new RuntimeException('the OVF descriptor lists no disks');
    }
    $paths = [];
    foreach ($info['disks'] as $file) {
        $member = (dirname($ovf) === '.' ? '' : dirname($ovf).'/').$file;
        if (!import_safe_member($member) || !in_array($member, $members, true)) {
            throw new RuntimeException('disk '.$file.' is missing in the OVA');
        }
        [$status, $output] = cloud_run(['tar', '-xf', $ova, '-C', $dir, '--no-same-owner', '--', $member]);
        if ($status !== 0) {
            throw new RuntimeException('cannot extract '.$member.': '.trim($output));
        }
        $paths[] = $dir.'/'.$member;
    }
    return [$info, $paths];
}

// converts a VHDX (or any qemu-img format) to qcow2 locally; returns the new path
function import_convert_local($src, $dst, ?callable $tick = null) {
    if (!is_executable('/usr/bin/qemu-img')) {
        throw new RuntimeException('VHDX images need qemu-img on the panel host (package qemu-utils)');
    }
    [$status, $output] = cloud_run(['/usr/bin/qemu-img', 'convert', '-p', '-O', 'qcow2', $src, $dst], $tick);
    if ($status !== 0) {
        throw new RuntimeException('conversion failed: '.trim(preg_replace('/\(\d+\.\d+\/100%\)\s*/', '', $output)));
    }
    return $dst;
}

// validates an import request (form or API): errors and job parameters
function import_request($con, array $input) {
    $form = [
        'source'   => (string)($input['source'] ?? 'url'),
        'url'      => trim((string)($input['url'] ?? '')),
        'volume'   => (string)($input['volume'] ?? ''),
        'name'     => trim((string)($input['name'] ?? '')),
        'memory'   => (int)($input['memory'] ?? 0),
        'vcpus'    => (int)($input['vcpus'] ?? 0),
        'firmware' => (string)($input['firmware'] ?? ''),
        'os'       => (string)($input['os'] ?? ''),
        'pool'     => (string)($input['pool'] ?? ''),
        'network'  => nic_target_normalize((string)($input['network'] ?? 'default')),
        'start'    => empty($input['start']) ? 0 : 1,
    ];
    $errors = [];
    if (!in_array($form['source'], ['url', 'upload', 'volume'], true)) {
        $errors[] = t('Choose where the file comes from.');
    }
    elseif ($form['source'] === 'url' && !preg_match('#^https?://\S+$#i', $form['url'])) {
        $errors[] = t('Enter an http(s) URL of the file.');
    }
    elseif ($form['source'] === 'volume' && !isset(import_volumes($con)[$form['volume']])) {
        $errors[] = t('Select a file from a storage pool.');
    }
    if (!preg_match(DOMAIN_NAME_PATTERN, $form['name'])) {
        $errors[] = t('Name: 1-64 characters, letters, digits, . _ - (must start with a letter or digit).');
    }
    elseif (in_array($form['name'], libvirt_list_domains($con) ?: [], true) || job_pending('import', 'name', $form['name'])) {
        $errors[] = t('A machine with this name already exists.');
    }
    // 0 = from the OVF descriptor, otherwise defaults
    $max_memory_mb = (int)floor(libvirt_node_get_info($con)['memory'] / 1024);
    if ($form['memory'] !== 0 && ($form['memory'] < 256 || $form['memory'] > $max_memory_mb)) {
        $errors[] = t('Memory must be between %d and %d MB.', 256, $max_memory_mb);
    }
    if ($form['vcpus'] !== 0 && ($form['vcpus'] < 1 || $form['vcpus'] > (int)libvirt_node_get_info($con)['cpus'])) {
        $errors[] = t('vCPUs must be between %d and %d.', 1, (int)libvirt_node_get_info($con)['cpus']);
    }
    if ($form['firmware'] !== '' && !in_array($form['firmware'], IMPORT_FIRMWARES, true)) {
        $errors[] = t('Unknown firmware.');
    }
    if ($form['os'] !== '' && !in_array($form['os'], ['linux', 'windows'], true)) {
        $errors[] = t('Unknown operating system type.');
    }
    if (!isset(storage_active_pools($con)[$form['pool']])) {
        $errors[] = t('Select an active storage pool.');
    }
    if (!nic_target_valid($form['network'], nic_targets_for($con, $GLOBALS['connection'] ?? 'qemu:///system'))) {
        $errors[] = t('Select a network.');
    }
    $params = $errors ? [] : $form;
    return ['errors' => $errors, 'form' => $form, 'params' => $params];
}

// files in active storage pools that can be imported (not ISO images, not used
// by a machine): "pool/volume" => label
function import_volumes($con) {
    $used = storage_sources_in_use($con);
    $list = [];
    foreach (array_keys(storage_active_pools($con)) as $pool_name) {
        $pool = libvirt_storagepool_lookup_by_name($con, $pool_name);
        foreach (libvirt_storagepool_list_volumes($pool) ?: [] as $vol_name) {
            if (preg_match('/\.(iso|xml|json)$/i', $vol_name) || str_starts_with($vol_name, 'cloud-')) {
                continue;
            }
            $vol = @libvirt_storagevolume_lookup_by_name($pool, $vol_name);
            if (!$vol || in_array((string)libvirt_storagevolume_get_path($vol), $used, true)) {
                continue;
            }
            $list[$pool_name.'/'.$vol_name] = $pool_name.' / '.$vol_name.' ('.format_bytes(libvirt_storagevolume_get_info($vol)['allocation']).')';
        }
    }
    return $list;
}

// params: name, source (url|upload|volume), url, file (uploaded file), volume
// (pool/name), memory, vcpus, firmware, os, pool, network, start
function job_import(array $params, $con, $job_id, $uri) {
    $name = (string)$params['name'];
    if (in_array($name, libvirt_list_domains($con) ?: [], true)) {
        throw new RuntimeException('machine '.$name.' already exists');
    }
    $pool = libvirt_storagepool_lookup_by_name($con, (string)$params['pool']);
    if (!$pool || !libvirt_storagepool_is_active($pool)) {
        throw new RuntimeException('storage pool not active');
    }
    $work = dirname(data_path('tmp/import-'.$job_id.'/x'));
    $created = [];
    try {
        // 1. the file: a local copy, or a volume that is already in a pool
        $local = null;
        $source_vol = null;
        if ($params['source'] === 'url') {
            $local = $work.'/source';
            cloud_download((string)$params['url'], $local, job_progress_reporter($job_id, 'download'));
        }
        elseif ($params['source'] === 'upload') {
            $local = (string)$params['file'];
            if (!is_file($local)) {
                throw new RuntimeException('the uploaded file is gone');
            }
        }
        else {
            [$vol_pool, $vol_name] = explode('/', (string)$params['volume'], 2);
            $vp = libvirt_storagepool_lookup_by_name($con, $vol_pool);
            $source_vol = $vp ? @libvirt_storagevolume_lookup_by_name($vp, $vol_name) : false;
            if (!$source_vol) {
                throw new RuntimeException('volume '.$params['volume'].' not found');
            }
        }

        // 2. the disks: an OVA is unpacked, its OVF gives the hardware
        $ovf = ['memory_mb' => 0, 'vcpus' => 0, 'windows' => false, 'firmware' => 'bios'];
        $disk_files = [];
        if ($local !== null) {
            $type = import_file_type($local);
            if ($type === 'iso') {
                throw new RuntimeException('this is an installation ISO image - create the machine with "From ISO"');
            }
            if ($type === 'ova') {
                job_progress($job_id, 'unpacking the OVA');
                [$ovf, $disk_files] = import_ova_extract($local, $work.'/ova');
            }
            else {
                $disk_files = [$local];
            }
        }

        // 3. each disk into the pool as qcow2
        $paths = [];
        $index = 0;
        if ($source_vol) {
            $paths[] = import_to_qcow2($con, $pool, $source_vol, $name, $index, $job_id);
            $created[] = end($paths)[1];
        }
        foreach ($disk_files as $file) {
            if (import_file_type($file) === 'vhdx') {
                job_progress($job_id, 'converting '.basename($file).' (VHDX)');
                $file = import_convert_local($file, $work.'/disk'.$index.'.qcow2');
            }
            $upload = cloud_upload_file($con, $uri, $pool, $name.'-import'.$index.'.tmp', $file,
                job_progress_reporter($job_id, 'copying '.basename($file).' to the storage pool'));
            try {
                $paths[] = import_to_qcow2($con, $pool, $upload, $name, $index, $job_id);
                $created[] = end($paths)[1];
            }
            finally {
                @libvirt_storagevolume_delete($upload, 0);
            }
            $index++;
        }

        // 4. the machine: values from the form, else from the OVF, else defaults
        $windows = $params['os'] !== '' ? $params['os'] === 'windows' : (bool)$ovf['windows'];
        $memory = (int)$params['memory'] ?: ((int)$ovf['memory_mb'] ?: 2048);
        $vcpus = (int)$params['vcpus'] ?: ((int)$ovf['vcpus'] ?: 2);
        $firmware = $params['firmware'] !== '' ? (string)$params['firmware'] : (string)$ovf['firmware'];
        // Windows without virtio drivers boots only from SATA and has an e1000e driver
        $opts = $windows ? ['windows' => true, 'disk_bus' => 'sata', 'nic_model' => 'e1000e'] : [];
        $xml = domain_new_xml($name, $memory, $vcpus, $paths[0][0], '', (string)$params['network'], ['hd'], 'sata',
            console_serial_free_port($con), $firmware, false, 'qcow2', $opts);
        $bus = $windows ? 'sata' : 'virtio';
        foreach (array_slice($paths, 1) as $i => [$path]) {
            $target = $bus === 'sata' ? 'sd'.chr(ord('d') + $i) : 'vd'.chr(ord('b') + $i);
            $xml = vm_xml_add_device($xml, vm_disk_device_xml($path, $target, $bus, 'qcow2'));
        }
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
        exec('rm -rf '.escapeshellarg($work));
        if ($params['source'] === 'upload') {
            @unlink((string)$params['file']);
        }
    }
    $summary = count($paths).' disk(s), '.$memory.' MB, '.$vcpus.' vCPU, '.$firmware.($windows ? ', Windows (SATA, e1000e)' : '');
    if (!empty($params['start']) && !libvirt_domain_create($res)) {
        return 'imported ('.$summary.'), but start failed: '.libvirt_get_last_error();
    }
    return 'imported ('.$summary.')'.(!empty($params['start']) ? ' and started' : '');
}

// copies a volume into the pool as <name>-<target>.qcow2, converting its format
// (libvirt runs qemu-img convert); [path, volume]
function import_to_qcow2($con, $pool, $source, $name, $index, $job_id) {
    $source_xml = simplexml_load_string((string)libvirt_storagevolume_get_xml_desc($source, null));
    $format = (string)($source_xml->target->format['type'] ?? 'raw');
    if ($format === 'iso') {
        throw new RuntimeException('this is an installation ISO image - create the machine with "From ISO"');
    }
    $info = libvirt_storagevolume_get_info($source);
    $vol_name = $name.'-disk'.$index.'.qcow2';
    job_progress($job_id, 'converting disk '.($index + 1).' ('.$format.', '.format_bytes($info['capacity']).') to qcow2');
    $xml = '<volume><name>'.xml_escape($vol_name).'</name>'
        ."<capacity unit='bytes'>".(int)$info['capacity'].'</capacity>'
        ."<target><format type='qcow2'/></target></volume>";
    $vol = libvirt_storagevolume_create_xml_from($pool, $xml, $source);
    if (!$vol) {
        throw new RuntimeException('conversion of disk '.($index + 1).' ('.$format.') failed: '.libvirt_get_last_error());
    }
    return [(string)libvirt_storagevolume_get_path($vol), $vol];
}
