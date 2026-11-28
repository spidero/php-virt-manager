<?php
// Copy this file to config.php and adjust the settings below.

// libvirt connections (hypervisors); users switch between them in the menu.
// readonly = 1 blocks all changes on that connection. Remote hosts over SSH
// (qemu+ssh://user@host/system) need an SSH key for the web server user;
// the browser console works for local connections only.
$connections = [
    'local' => ['uri' => 'qemu:///system', 'label' => 'Local (qemu:///system)', 'readonly' => 0],
    // 'lab' => ['uri' => 'qemu+ssh://admin@lab.example.com/system', 'label' => 'Lab server', 'readonly' => 0],
];

// first administrator, created in the user database on the first run
// (later manage users in the panel); generate the hash with:
// php -r 'echo password_hash("your-password", PASSWORD_DEFAULT), PHP_EOL;'
$auth_user = 'admin';
$auth_password_hash = '';

// time zone for the panel and snapshot schedules, e.g. 'Europe/Warsaw';
// default: the zone of the operating system
// $timezone = 'Europe/Warsaw';

// failed logins allowed per IP before it is locked for $login_lock_seconds
$login_max_attempts = 5;
$login_lock_seconds = 900;

// writable directory for the user database, action log, login lock data and
// console tokens (must not be served by the web server)
$data_dir = __DIR__.'/data';

// action log rotation (bin/cron.php): size limit and number of kept files
$action_log_max_bytes = 5 * 1024 * 1024;
$action_log_keep = 5;

// browser console (noVNC + websockify), requires the nginx deployment
// from deploy/ or the Docker image; paths are relative to the panel URL
$console_enabled = false;
$console_novnc_url = 'novnc/vnc_lite.html';
$console_ws_path = 'websockify';

// cloud image catalog: synchronized from this URL (a JSON file like
// cloud-images.json) by the button on the catalog page and, when enabled,
// once a day by bin/cron.php; synchronization only adds and updates entries
$cloud_catalog_url = 'https://raw.githubusercontent.com/spidero/php-virt-manager/master/cloud-images.json';
$cloud_catalog_auto_sync = true;

// check once a day whether a newer release exists (version.json on GitHub);
// administrators see it in the footer and on the dashboard
$update_check = true;

// usage history for the charts: bin/cron.php samples every running machine and
// the host once a minute; minute values are kept for $stats_history_minute_hours,
// hourly averages and maxima for $stats_history_days
$stats_history = true;
$stats_history_minute_hours = 48;
$stats_history_days = 90;

// additional fixed cloud images (key => label, qcow2 URL), added to the
// catalog edited in the panel
// $cloud_images = [
//     'fedora-43' => ['label' => 'Fedora 43', 'url' => 'https://.../Fedora-Cloud-Base-43.qcow2'],
// ];

// enable/disable smarty caching
$smarty_caching = 0;
