<?php

// notifications: channels (webhooks of ntfy, Slack/Mattermost, Microsoft Teams,
// Discord, generic JSON, or e-mail over SMTP) receive the events they subscribe to.
// Failed jobs and schedules are reported when they happen; machine crashes, low
// space and new releases are checked by bin/cron.php (notify_check), each
// condition is reported once and again only after it was cleared.

const NOTIFY_TYPES = [
    'ntfy'    => 'ntfy',
    'slack'   => 'Slack / Mattermost',
    'teams'   => 'Microsoft Teams (Workflows)',
    'discord' => 'Discord',
    'json'    => 'JSON webhook',
    'email'   => 'E-mail',
];

// event => label (translated in the panel)
const NOTIFY_EVENTS = [
    'job_failed'      => 'Background task failed (backup, restore, import, clone, migration...)',
    'schedule_failed' => 'Scheduled snapshot or backup failed',
    'vm_crashed'      => 'Machine crashed',
    'space_low'       => 'Low free space in a storage pool or the backup directory',
    'update'          => 'New release of php-virt-manager',
];

function notify_channels($only_enabled = false) {
    $rows = db_query('SELECT * FROM notify_channels'.($only_enabled ? ' WHERE enabled = 1' : '').' ORDER BY id')->fetchAll();
    foreach ($rows as &$row) {
        $row['events'] = array_values(array_filter(explode(',', (string)$row['events'])));
    }
    return $rows;
}

// problem with a new channel (message) or null
function notify_channel_problem($type, $target, array $events) {
    if (!isset(NOTIFY_TYPES[$type])) {
        return t('Unknown channel type.');
    }
    if ($type === 'email') {
        foreach (notify_email_list($target) as $address) {
            if (!filter_var($address, FILTER_VALIDATE_EMAIL)) {
                return t('Invalid e-mail address: %s', $address);
            }
        }
        if (!notify_email_list($target)) {
            return t('Enter at least one e-mail address.');
        }
        if (trim((string)($GLOBALS['smtp_host'] ?? '')) === '') {
            return t('E-mail needs an SMTP server ($smtp_host in config.php).');
        }
    }
    elseif (!preg_match('#^https?://[^\s/]+\S*$#i', $target)) {
        return t('Enter the http(s) URL of the webhook.');
    }
    if (!$events || array_diff($events, array_keys(NOTIFY_EVENTS))) {
        return t('Choose at least one event.');
    }
    return null;
}

function notify_email_list($target) {
    return array_values(array_filter(array_map('trim', preg_split('/[\s,;]+/', (string)$target))));
}

function notify_channel_add($type, $target, array $events) {
    db_query('INSERT INTO notify_channels (type, target, events, created_at) VALUES (?, ?, ?, ?)',
        [$type, $target, implode(',', $events), time()]);
    return (int)db()->lastInsertId();
}

function notify_channel_find($id) {
    $row = db_query('SELECT * FROM notify_channels WHERE id = ?', [$id])->fetch();
    if ($row) {
        $row['events'] = array_values(array_filter(explode(',', (string)$row['events'])));
    }
    return $row ?: null;
}

function notify_channel_delete($id) {
    db_query('DELETE FROM notify_channels WHERE id = ?', [$id]);
}

function notify_channel_set_enabled($id, $enabled) {
    db_query('UPDATE notify_channels SET enabled = ? WHERE id = ?', [$enabled ? 1 : 0, $id]);
}

// sends the event to every enabled channel subscribed to it; failures are
// stored per channel and in the action log, never thrown
function notify_event($event, $title, $message) {
    $sent = 0;
    foreach (notify_channels(true) as $channel) {
        if (in_array($event, $channel['events'], true) && notify_send($channel, $event, $title, $message)) {
            $sent++;
        }
    }
    return $sent;
}

// true when delivered
function notify_send(array $channel, $event, $title, $message) {
    try {
        if ($channel['type'] === 'email') {
            notify_smtp_send(notify_email_list($channel['target']), '[php-virt-manager] '.$title, $message."\n\n-- \nphp-virt-manager on ".gethostname());
        }
        else {
            [$headers, $body] = notify_webhook_payload($channel['type'], $event, $title, $message);
            notify_http_post($channel['target'], $headers, $body);
        }
        $status = 'ok';
    }
    catch (Throwable $e) {
        $status = 'error: '.$e->getMessage();
        action_log('notify', NOTIFY_TYPES[$channel['type']] ?? $channel['type'], false, $title.' - '.$e->getMessage(), 'notifications');
    }
    db_query('UPDATE notify_channels SET last_sent = ?, last_status = ? WHERE id = ?', [time(), mb_substr($status, 0, 500), $channel['id']]);
    return $status === 'ok';
}

// [headers, body] of a webhook request for the channel type
function notify_webhook_payload($type, $event, $title, $message) {
    $host = gethostname() ?: 'php-virt-manager';
    $json = ['Content-Type: application/json'];
    $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
    return match ($type) {
        // ntfy: plain text body, title and priority as headers (header values must be ASCII)
        'ntfy' => [['Content-Type: text/plain; charset=utf-8', 'Title: '.notify_ascii($title),
            'Priority: '.(in_array($event, ['vm_crashed', 'job_failed', 'schedule_failed'], true) ? 'high' : 'default'),
            'Tags: '.($event === 'update' ? 'package' : 'warning')], $message],
        'slack' => [$json, json_encode(['text' => '*'.$title."*\n".$message], $flags)],
        'discord' => [$json, json_encode(['content' => mb_substr('**'.$title."**\n".$message, 0, 1900)], $flags)],
        // Teams "Workflows" webhooks take an Adaptive Card (the old connectors were retired)
        'teams' => [$json, json_encode(['type' => 'message', 'attachments' => [[
            'contentType' => 'application/vnd.microsoft.card.adaptive',
            'content' => ['$schema' => 'http://adaptivecards.io/schemas/adaptive-card.json', 'type' => 'AdaptiveCard', 'version' => '1.4',
                'body' => [['type' => 'TextBlock', 'text' => $title, 'weight' => 'Bolder', 'wrap' => true],
                    ['type' => 'TextBlock', 'text' => $message, 'wrap' => true]]],
        ]]], $flags)],
        default => [$json, json_encode(['event' => $event, 'title' => $title, 'message' => $message, 'host' => $host, 'time' => time()], $flags)],
    };
}

function notify_ascii($text) {
    return trim(preg_replace('/[^\x20-\x7e]/', '?', (string)$text));
}

function notify_http_post($url, array $headers, $body) {
    if (!preg_match('#^https?://#i', $url)) {
        throw new RuntimeException('webhook URL must start with http(s)://');
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $body,
        CURLOPT_HTTPHEADER     => array_merge($headers, ['User-Agent: php-virt-manager']),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_PROTOCOLS      => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        CURLOPT_FOLLOWLOCATION => false,
    ]);
    $response = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $error = curl_error($ch);
    if ($response === false) {
        throw new RuntimeException($error);
    }
    if ($code < 200 || $code >= 300) {
        throw new RuntimeException('HTTP '.$code.': '.mb_substr(trim(strip_tags((string)$response)), 0, 200));
    }
}

// minimal SMTP client: $smtp_security 'starttls' (default, port 587), 'ssl' (465)
// or 'none'; AUTH LOGIN when $smtp_user is set
function notify_smtp_send(array $to, $subject, $text) {
    $g = fn($name, $default = '') => $GLOBALS['smtp_'.$name] ?? $default;
    $host = (string)$g('host');
    $security = (string)$g('security', 'starttls');
    $port = (int)$g('port') ?: ($security === 'ssl' ? 465 : ($security === 'none' ? 25 : 587));
    $from = (string)$g('from') ?: 'php-virt-manager@'.(gethostname() ?: 'localhost');
    if ($host === '') {
        throw new RuntimeException('no SMTP server ($smtp_host)');
    }
    $context = stream_context_create(['ssl' => ['peer_name' => $host]]);
    $smtp = @stream_socket_client(($security === 'ssl' ? 'ssl://' : 'tcp://').$host.':'.$port, $errno, $errstr, 10, STREAM_CLIENT_CONNECT, $context);
    if (!$smtp) {
        throw new RuntimeException('SMTP connection failed: '.$errstr);
    }
    stream_set_timeout($smtp, 15);
    $read = function ($expect) use ($smtp) {
        $reply = '';
        while (($line = fgets($smtp, 1024)) !== false) {
            $reply .= $line;
            if (strlen($line) < 4 || $line[3] === ' ') {
                break;
            }
        }
        if ((int)substr($reply, 0, 3) !== $expect) {
            throw new RuntimeException('SMTP: '.trim($reply ?: 'no reply'));
        }
        return $reply;
    };
    $say = function ($command, $expect) use ($smtp, $read) {
        fwrite($smtp, $command."\r\n");
        return $read($expect);
    };
    try {
        $read(220);
        $helo = 'EHLO '.(gethostname() ?: 'localhost');
        $features = $say($helo, 250);
        if ($security === 'starttls') {
            if (!str_contains($features, 'STARTTLS')) {
                throw new RuntimeException('SMTP server does not offer STARTTLS (set $smtp_security)');
            }
            $say('STARTTLS', 220);
            if (!stream_socket_enable_crypto($smtp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                throw new RuntimeException('STARTTLS failed');
            }
            $say($helo, 250);
        }
        if ((string)$g('user') !== '') {
            $say('AUTH LOGIN', 334);
            $say(base64_encode((string)$g('user')), 334);
            $say(base64_encode((string)$g('password')), 235);
        }
        $say('MAIL FROM:<'.$from.'>', 250);
        foreach ($to as $address) {
            $say('RCPT TO:<'.$address.'>', 250);
        }
        $say('DATA', 354);
        fwrite($smtp, notify_mail_message($from, $to, $subject, $text)."\r\n.\r\n");
        $read(250);
        $say('QUIT', 221);
    }
    finally {
        fclose($smtp);
    }
}

// RFC 5322 message, UTF-8 subject and body; lines starting with a dot are doubled
function notify_mail_message($from, array $to, $subject, $text) {
    $body = preg_replace('/^\./m', '..', str_replace(["\r\n", "\r", "\n"], "\r\n", (string)$text));
    return implode("\r\n", [
        'From: php-virt-manager <'.$from.'>',
        'To: '.implode(', ', $to),
        'Subject: '.mb_encode_mimeheader((string)$subject, 'UTF-8', 'B', "\r\n"),
        'Date: '.date(DATE_RFC2822),
        'Message-ID: <'.bin2hex(random_bytes(12)).'@'.(gethostname() ?: 'localhost').'>',
        'MIME-Version: 1.0',
        'Content-Type: text/plain; charset=utf-8',
        'Content-Transfer-Encoding: 8bit',
        '',
        $body,
    ]);
}

// conditions reported once: returns the keys that became active since the last
// check (and stores the current set); cleared keys can be reported again later
function notify_new_conditions($group, array $active) {
    $state = json_decode((string)setting_get('notify_state:'.$group), true) ?: [];
    $new = array_values(array_diff($active, $state));
    setting_set('notify_state:'.$group, json_encode(array_values($active)));
    return $new;
}

// periodic checks of bin/cron.php: crashed machines, free space, new release
function notify_check($now) {
    if (!notify_channels(true)) {
        return '';
    }
    $events = [];
    $crashed = [];
    $low = [];
    $min_percent = (float)($GLOBALS['notify_space_percent'] ?? 10);
    foreach (connections_list() as $key => $conn) {
        $con = @libvirt_connect($conn['uri'], true);
        if (!$con) {
            continue;
        }
        foreach (libvirt_list_domains($con) ?: [] as $name) {
            $res = libvirt_domain_lookup_by_name($con, $name);
            if ($res && (int)(libvirt_domain_get_info($res)['state'] ?? 0) === 6) {
                $crashed[$key.'/'.$name] = [$conn['label'], $name];
            }
        }
        foreach (libvirt_list_storagepools($con) ?: [] as $pool_name) {
            $pool = libvirt_storagepool_lookup_by_name($con, $pool_name);
            if (!$pool || !libvirt_storagepool_is_active($pool)) {
                continue;
            }
            $info = libvirt_storagepool_get_info($pool);
            if ($info['capacity'] > 0 && $info['available'] * 100 / $info['capacity'] < $min_percent) {
                $low[$key.'/'.$pool_name] = sprintf('storage pool %s on %s: %s free of %s', $pool_name, $conn['label'],
                    format_bytes($info['available']), format_bytes($info['capacity']));
            }
        }
    }
    $root = backup_root();
    $total = is_dir($root) ? @disk_total_space($root) : false;
    $free = is_dir($root) ? @disk_free_space($root) : false;
    if ($total && $free !== false && $free * 100 / $total < $min_percent) {
        $low['backup-dir'] = sprintf('backup directory %s: %s free of %s', $root, format_bytes($free), format_bytes($total));
    }
    foreach (notify_new_conditions('vm_crashed', array_keys($crashed)) as $id) {
        [$label, $name] = $crashed[$id];
        $events[] = notify_event('vm_crashed', 'Machine '.$name.' crashed', 'The machine '.$name.' on '.$label.' is in the state "crashed".');
    }
    foreach (notify_new_conditions('space_low', array_keys($low)) as $id) {
        $events[] = notify_event('space_low', 'Low free space', ucfirst($low[$id]).' (less than '.$min_percent.' %).');
    }
    $update = update_available(app_version(), update_last());
    if ($update && notify_new_conditions('update', [$update['version']])) {
        $events[] = notify_event('update', 'php-virt-manager '.$update['version'].' is available',
            'Running '.app_version()['version'].'. Release notes: '.$update['url']);
    }
    return $events ? count($events).' notification(s), '.array_sum($events).' delivered' : '';
}
