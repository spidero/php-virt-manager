<?php

// cloud images and cloud-init (NoCloud seed ISO) for machines created from templates

const CLOUD_USER_PATTERN = '/^[a-z_][a-z0-9_-]{0,31}$/';
const CLOUD_VOLUME_PREFIX = 'cloud-';

function cloud_volume_name($key) {
    return CLOUD_VOLUME_PREFIX.$key.'.qcow2';
}

// downloaded base images in active pools: key => [pool, path, size]
function cloud_downloaded($con) {
    $found = [];
    foreach (array_keys(storage_active_pools($con)) as $pool_name) {
        $pool = libvirt_storagepool_lookup_by_name($con, $pool_name);
        foreach (array_keys(cloud_catalog(true)) as $key) {
            if (isset($found[$key]) || !in_array(cloud_volume_name($key), libvirt_storagepool_list_volumes($pool) ?: [], true)) {
                continue;
            }
            $vol = libvirt_storagevolume_lookup_by_name($pool, cloud_volume_name($key));
            $info = libvirt_storagevolume_get_info($vol);
            $found[$key] = [
                'pool' => $pool_name,
                'path' => (string)libvirt_storagevolume_get_path($vol),
                'size' => format_bytes($info['capacity']),
            ];
        }
    }
    return $found;
}

// validates a "new machine from a cloud image" request (form or API);
// returns errors, the normalized form values and the job parameters
function cloud_create_request($con, array $input) {
    $node_info = libvirt_node_get_info($con);
    $max_memory_mb = (int)floor($node_info['memory'] / 1024);
    $max_vcpus = (int)$node_info['cpus'];
    $downloaded = cloud_downloaded($con);
    $pools = storage_active_pools($con);
    $networks = nic_targets_for($con, $GLOBALS['connection'] ?? 'qemu:///system');

    $form = [
        'image'    => (string)($input['image'] ?? ''),
        'name'     => trim((string)($input['name'] ?? '')),
        'memory'   => (int)($input['memory'] ?? 2048),
        'vcpus'    => (int)($input['vcpus'] ?? 1),
        'disk'     => (int)($input['disk'] ?? 20),
        'pool'     => (string)($input['pool'] ?? (array_key_first($pools) ?? '')),
        'network'  => nic_target_normalize((string)($input['network'] ?? 'default')),
        'user'     => trim((string)($input['user'] ?? 'admin')),
        'ssh_keys' => is_array($input['ssh_keys'] ?? null) ? implode("\n", $input['ssh_keys']) : (string)($input['ssh_keys'] ?? ''),
        // saved keys of the current user (profile), selected by id
        'ssh_key_ids' => array_values(array_unique(array_map('intval', (array)($input['ssh_key_ids'] ?? [])))),
        'start'    => empty($input['start']) ? 0 : 1,
        // sudo of the user: nopasswd (default), password or none
        'sudo'     => (string)($input['sudo'] ?? 'nopasswd'),
        // static address instead of DHCP: address with prefix, gateway, DNS servers
        'ip'       => trim((string)($input['ip'] ?? '')),
        'gateway'  => trim((string)($input['gateway'] ?? '')),
        'dns'      => is_array($input['dns'] ?? null) ? implode(', ', $input['dns']) : trim((string)($input['dns'] ?? '')),
        // extra #cloud-config or #! script, added to the panel's configuration
        'user_data'=> str_replace("\r\n", "\n", (string)($input['user_data'] ?? '')),
    ];
    $password = (string)($input['password'] ?? '');
    $typed_keys = cloud_ssh_keys($form['ssh_keys']);
    $user = current_user();
    $saved_keys = $user ? ssh_keys_by_ids($user['id'], $form['ssh_key_ids']) : [];
    $keys = array_values(array_unique(array_merge($saved_keys, $typed_keys)));

    $errors = [];
    if (!isset($downloaded[$form['image']])) {
        $errors[] = t('Select a downloaded image.');
    }
    if (!preg_match(DOMAIN_NAME_PATTERN, $form['name'])) {
        $errors[] = t('Name: 1-64 characters, letters, digits, . _ - (must start with a letter or digit).');
    }
    elseif (in_array($form['name'], libvirt_list_domains($con) ?: [], true) || job_pending('cloud_create', 'name', $form['name'])) {
        $errors[] = t('A machine with this name already exists.');
    }
    if ($form['memory'] < 256 || $form['memory'] > $max_memory_mb) {
        $errors[] = t('Memory must be between %d and %d MB.', 256, $max_memory_mb);
    }
    if ($form['vcpus'] < 1 || $form['vcpus'] > $max_vcpus) {
        $errors[] = t('vCPUs must be between %d and %d.', 1, $max_vcpus);
    }
    if ($form['disk'] < 3 || $form['disk'] > 4096) {
        $errors[] = t('Disk size must be between %d and %d GB.', 3, 4096);
    }
    if (!isset($pools[$form['pool']])) {
        $errors[] = t('Select an active storage pool.');
    }
    if (!nic_target_valid($form['network'], $networks)) {
        $errors[] = t('Select a network.');
    }
    if (!preg_match(CLOUD_USER_PATTERN, $form['user'])) {
        $errors[] = t('Invalid user name (lowercase letters, digits, _ -).');
    }
    if (count($saved_keys) !== count($form['ssh_key_ids'])) {
        $errors[] = t('Some selected SSH keys do not exist.');
    }
    if (trim($form['ssh_keys']) !== '' && count($typed_keys) !== count(array_filter(array_map('trim', preg_split('/\R/', $form['ssh_keys']))))) {
        $errors[] = t('Some SSH keys are not valid public keys.');
    }
    if (!$keys && $password === '') {
        $errors[] = t('Enter an SSH key or a password, otherwise you cannot log in.');
    }
    if ($password !== '' && ($error = user_validate_password($password))) {
        $errors[] = $error;
    }
    if (!in_array($form['sudo'], CLOUD_SUDO_MODES, true)) {
        $errors[] = t('Unknown sudo setting.');
    }
    elseif ($form['sudo'] === 'password' && $password === '') {
        $errors[] = t('sudo with a password needs a password for the user.');
    }
    $network_config = '';
    try {
        $network_config = cloud_network_config($form['ip'], $form['gateway'], $form['dns']);
    }
    catch (InvalidArgumentException $e) {
        $errors[] = $e->getMessage();
    }
    if (($error = cloud_user_data_extra_error($form['user_data'])) !== null) {
        $errors[] = $error;
    }
    // quota of own-machine roles (user, localadmin)
    if (!$errors && ($quota = quota_check($con, ['machines' => 1, 'vcpus' => $form['vcpus'], 'memory_mb' => $form['memory'], 'disk_gb' => $form['disk']])) !== '') {
        $errors[] = $quota;
    }

    $params = $errors ? [] : [
        'name' => $form['name'], 'image' => $downloaded[$form['image']]['path'], 'pool' => $form['pool'],
        'memory' => $form['memory'], 'vcpus' => $form['vcpus'], 'disk' => $form['disk'], 'network' => $form['network'],
        'user' => $form['user'], 'ssh_keys' => $keys,
        'password_hash' => $password !== '' ? cloud_password_hash($password) : '', 'start' => $form['start'],
        'sudo' => $form['sudo'], 'network_config' => $network_config, 'user_data_extra' => $form['user_data'],
    ];
    return ['errors' => $errors, 'form' => $form, 'params' => $params];
}

// valid SSH public keys from the text (one per line)
function cloud_ssh_keys($text) {
    $keys = [];
    foreach (preg_split('/\R/', (string)$text) as $line) {
        $line = trim($line);
        if (preg_match('#^(ssh-(rsa|ed25519|dss)|ecdsa-sha2-nistp(256|384|521)|sk-(ssh-ed25519|ecdsa-sha2-nistp256)@openssh\.com) [A-Za-z0-9+/=]+( [^\r\n]*)?$#', $line)) {
            $keys[] = $line;
        }
    }
    return $keys;
}

// SHA-512 crypt hash accepted by cloud-init/useradd
function cloud_password_hash($password) {
    $chars = './0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';
    $salt = '';
    for ($i = 0; $i < 16; $i++) {
        $salt .= $chars[random_int(0, 63)];
    }
    return crypt($password, '$6$'.$salt.'$');
}

const CLOUD_SUDO_MODES = ['nopasswd', 'password', 'none'];
const CLOUD_USER_DATA_MAX = 65536;

// #cloud-config user-data; values are JSON-encoded, which is valid YAML
function cloud_user_data($hostname, $user, array $ssh_keys, $password_hash, $sudo = 'nopasswd') {
    $account = [
        'name'   => $user,
        // no 'groups': a group missing in the distribution (wheel on Debian) makes useradd fail
        'shell'  => '/bin/bash',
    ];
    if ($sudo !== 'none') {
        $account['sudo'] = $sudo === 'password' ? 'ALL=(ALL) ALL' : 'ALL=(ALL) NOPASSWD:ALL';
    }
    if ($ssh_keys) {
        $account['ssh_authorized_keys'] = array_values($ssh_keys);
    }
    if ($password_hash !== '') {
        $account['lock_passwd'] = false;
        $account['passwd'] = $password_hash;
    }
    $config = [
        'hostname'         => $hostname,
        'preserve_hostname'=> false,
        'users'            => [$account],
        'ssh_pwauth'       => $password_hash !== '',
        'packages'         => ['qemu-guest-agent'],
        'runcmd'           => [['systemctl', 'enable', '--now', 'qemu-guest-agent']],
    ];
    $yaml = "#cloud-config\n";
    foreach ($config as $key => $value) {
        $yaml .= $key.': '.json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n";
    }
    return $yaml;
}

// problem with the extra user-data (message) or null; it must be a #cloud-config
// document or a #! script, YAML forbids tabs in indentation
function cloud_user_data_extra_error($text) {
    $text = trim((string)$text);
    if ($text === '') {
        return null;
    }
    if (strlen($text) > CLOUD_USER_DATA_MAX) {
        return t('Additional cloud-init configuration is too long (at most %d KB).', CLOUD_USER_DATA_MAX / 1024);
    }
    if (!str_starts_with($text, '#cloud-config') && !str_starts_with($text, '#!')) {
        return t('Additional cloud-init configuration must start with #cloud-config or #! (a script).');
    }
    if (str_starts_with($text, '#cloud-config') && preg_match('/^ *\t/m', $text)) {
        return t('Additional cloud-init configuration: YAML does not allow tabs for indentation.');
    }
    return null;
}

// user-data with the extra part: a MIME multipart message, the extra cloud-config
// is merged into the panel's (lists appended, keys set by the panel kept)
function cloud_user_data_combined($base, $extra) {
    $extra = trim((string)$extra);
    if ($extra === '') {
        return $base;
    }
    $boundary = '==pvm-'.bin2hex(random_bytes(8)).'==';
    $extra_type = str_starts_with($extra, '#!') ? 'text/x-shellscript' : 'text/cloud-config';
    $part = fn($type, $body, $headers = '') => '--'.$boundary."\n"
        .'Content-Type: '.$type.'; charset="utf-8"'."\n".'MIME-Version: 1.0'."\n".$headers
        .'Content-Transfer-Encoding: 7bit'."\n\n".rtrim($body)."\n";
    return 'Content-Type: multipart/mixed; boundary="'.$boundary.'"'."\n".'MIME-Version: 1.0'."\n\n"
        .$part('text/cloud-config', $base)
        .$part($extra_type, $extra, $extra_type === 'text/cloud-config' ? 'Merge-Type: list(append)+dict(no_replace,recurse_list)+str()'."\n" : '')
        .'--'.$boundary."--\n";
}

// network-config (version 2) with a static address for the first Ethernet
// interface; '' (DHCP) without an address. Throws InvalidArgumentException.
function cloud_network_config($ip, $gateway, $dns) {
    if ($ip === '' && $gateway === '' && trim((string)$dns) === '') {
        return '';
    }
    if (!preg_match('#^([0-9a-fA-F:.]+)/(\d{1,3})$#', $ip, $m) || !filter_var($m[1], FILTER_VALIDATE_IP)) {
        throw new InvalidArgumentException(t('Static address: enter it with the prefix length, e.g. 192.168.122.50/24.'));
    }
    $v6 = (bool)filter_var($m[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6);
    if ((int)$m[2] < 1 || (int)$m[2] > ($v6 ? 128 : 32)) {
        throw new InvalidArgumentException(t('Static address: invalid prefix length.'));
    }
    if ($gateway !== '' && (!filter_var($gateway, FILTER_VALIDATE_IP) || (bool)filter_var($gateway, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== $v6)) {
        throw new InvalidArgumentException(t('Gateway: enter an address of the same IP version.'));
    }
    $servers = array_values(array_filter(array_map('trim', preg_split('/[\s,]+/', (string)$dns))));
    foreach ($servers as $server) {
        if (!filter_var($server, FILTER_VALIDATE_IP)) {
            throw new InvalidArgumentException(t('DNS: %s is not an IP address.', $server));
        }
    }
    $iface = ['match' => ['name' => 'e*'], 'addresses' => [$ip], 'dhcp4' => false, 'dhcp6' => false];
    if ($gateway !== '') {
        $iface['routes'] = [['to' => 'default', 'via' => $gateway]];
    }
    if ($servers) {
        $iface['nameservers'] = ['addresses' => $servers];
    }
    // JSON is valid YAML
    return "version: 2\nethernets:\n  primary: ".json_encode($iface, JSON_UNESCAPED_SLASHES)."\n";
}

function cloud_meta_data($hostname) {
    return 'instance-id: '.$hostname.'-'.bin2hex(random_bytes(4))."\n"
        .'local-hostname: '.$hostname."\n";
}

// builds the NoCloud seed ISO (volume label "cidata") and returns its path
function cloud_build_seed_iso($dir, $user_data, $meta_data, $network_config = '') {
    if (!is_dir($dir) && !mkdir($dir, 0770, true)) {
        throw new RuntimeException('cannot create '.$dir);
    }
    file_put_contents($dir.'/user-data', $user_data);
    file_put_contents($dir.'/meta-data', $meta_data);
    $files = [$dir.'/user-data', $dir.'/meta-data'];
    if ($network_config !== '') {
        file_put_contents($dir.'/network-config', $network_config);
        $files[] = $dir.'/network-config';
    }
    $iso = $dir.'/seed.iso';
    if (is_executable('/usr/bin/xorriso')) {
        $cmd = array_merge(['/usr/bin/xorriso', '-as', 'mkisofs', '-quiet', '-output', $iso, '-volid', 'cidata', '-joliet', '-rock'], $files);
    }
    elseif (is_executable('/usr/bin/genisoimage')) {
        $cmd = array_merge(['/usr/bin/genisoimage', '-quiet', '-output', $iso, '-volid', 'cidata', '-joliet', '-rock'], $files);
    }
    else {
        throw new RuntimeException('xorriso or genisoimage is required to build the cloud-init ISO');
    }
    [$status, $output] = cloud_run($cmd);
    if ($status !== 0 || !is_file($iso)) {
        throw new RuntimeException('ISO build failed: '.trim($output));
    }
    return $iso;
}

// uploads a local file into a new volume with "virsh vol-upload" (the pool
// directory is not writable for the web server, and libvirt_stream_send() of
// libvirt-php 0.5.x sends wrong data because it does not dereference $data)
function cloud_upload_file($con, $uri, $pool, $vol_name, $file, ?callable $progress = null) {
    $size = filesize($file);
    // allocation 0: the file stays sparse, so its allocation shows the upload progress
    $xml = '<volume><name>'.xml_escape($vol_name).'</name>'
        ."<capacity unit='bytes'>".$size."</capacity><allocation unit='bytes'>0</allocation>"
        ."<target><format type='raw'/></target></volume>";
    $vol = libvirt_storagevolume_create_xml($pool, $xml);
    if (!$vol) {
        throw new RuntimeException('cannot create volume '.$vol_name.': '.libvirt_get_last_error());
    }
    $cmd = ['virsh', '-q', '-c', $uri, 'vol-upload', '--vol', (string)libvirt_storagevolume_get_path($vol), '--file', $file];
    $tick = $progress ? function () use ($vol, $size, $progress) {
        $info = @libvirt_storagevolume_get_info($vol);
        if (is_array($info)) {
            $progress(min($size, (int)$info['allocation']), $size);
        }
    } : null;
    [$status, $output] = cloud_run($cmd, $tick);
    if ($status !== 0) {
        @libvirt_storagevolume_delete($vol, 0);
        throw new RuntimeException('upload of '.$vol_name.' failed: '.trim($output));
    }
    // let libvirt detect the real format (qcow2) of the uploaded image
    libvirt_storagepool_refresh($pool, 0);
    return libvirt_storagevolume_lookup_by_name($pool, $vol_name) ?: $vol;
}

// runs a command without a shell, returns [exit status, stdout+stderr]
function cloud_run(array $cmd, ?callable $tick = null) {
    $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($proc)) {
        throw new RuntimeException('cannot run '.$cmd[0]);
    }
    // read output while the command runs, calling $tick about once a second
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    $output = '';
    $open = [$pipes[1], $pipes[2]];
    $last_tick = 0.0;
    do {
        if ($open) {
            $read = $open;
            $write = $except = null;
            if (@stream_select($read, $write, $except, 1) > 0) {
                foreach ($read as $pipe) {
                    $output .= (string)fread($pipe, 65536);
                }
            }
            // closed pipes would make stream_select() return at once
            $open = array_values(array_filter($open, fn($pipe) => !feof($pipe)));
        }
        else {
            usleep(500000);
        }
        if ($tick && microtime(true) - $last_tick >= 1) {
            $last_tick = microtime(true);
            $tick($output);
        }
        $proc_status = proc_get_status($proc);
    } while ($proc_status['running']);
    $output .= stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    // the exit code is reported only once, by the proc_get_status() call that saw the exit
    proc_close($proc);
    return [$proc_status['exitcode'], $output];
}

// downloads a URL to a file with curl, calling $progress($bytes, $total)
function cloud_download($url, $file, ?callable $progress = null) {
    $fh = fopen($file, 'wb');
    if (!$fh) {
        throw new RuntimeException('cannot write '.$file);
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_FILE           => $fh,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_FAILONERROR    => true,
        CURLOPT_CONNECTTIMEOUT => 30,
        CURLOPT_LOW_SPEED_LIMIT => 1024,
        CURLOPT_LOW_SPEED_TIME => 120,
        CURLOPT_NOPROGRESS     => $progress === null,
        CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS | CURLPROTO_HTTP,
    ]);
    if ($progress) {
        curl_setopt($ch, CURLOPT_XFERINFOFUNCTION, function ($ch, $total, $now) use ($progress) {
            $progress($now, $total);
            return 0;
        });
    }
    $ok = curl_exec($ch);
    $error = curl_error($ch);
    fclose($fh);
    if (!$ok) {
        @unlink($file);
        throw new RuntimeException('download failed: '.$error);
    }
}
