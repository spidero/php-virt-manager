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

// default look of the panel (also of the login page); users choose their own
// in the profile: classic, graphite, amber, terminal, neon
$ui_theme = 'classic';

// failed logins allowed per IP before it is locked for $login_lock_seconds
$login_max_attempts = 5;
$login_lock_seconds = 900;

// LDAP / Active Directory login (needs the PHP ldap extension, php-ldap).
// Accounts created in the panel keep their local password; other usernames are
// checked in the directory and get a panel account on the first login.
// {username} in the filters is replaced (escaped), {dn} = DN of the user entry.
$ldap_enabled = false;
$ldap_uri = 'ldaps://ldap.example.com';     // ldap://host:389 or ldaps://host:636
$ldap_starttls = false;                     // STARTTLS on an ldap:// connection
// service account used to find the user entry; empty = anonymous search
$ldap_bind_dn = '';                         // e.g. 'cn=pvm,ou=services,dc=example,dc=com'
$ldap_bind_password = '';
$ldap_base_dn = 'dc=example,dc=com';
$ldap_user_filter = '(uid={username})';     // Active Directory: '(sAMAccountName={username})'
// groups of the user: attribute of the user entry (memberOf: Active Directory,
// OpenLDAP with the memberof overlay) and/or a search for groups listing the user,
// e.g. '(member={dn})' or '(memberUid={username})' under $ldap_group_base_dn
$ldap_group_attribute = 'memberOf';
$ldap_group_filter = '';
$ldap_group_base_dn = '';                   // empty = $ldap_base_dn
// role by group DN, checked on every login, the first matching entry wins; users
// in none of the groups get $ldap_default_role ('' = no access). With an empty
// mapping new accounts get $ldap_default_role and administrators set the role.
$ldap_group_roles = [
    // 'cn=pvm-admins,ou=groups,dc=example,dc=com' => 'admin',
    // 'cn=pvm-operators,ou=groups,dc=example,dc=com' => 'operator',
];
$ldap_default_role = '';
$ldap_timeout = 5;

// writable directory for the user database, action log, login lock data and
// console tokens (must not be served by the web server)
$data_dir = __DIR__.'/data';

// machine backups (definition + disks, read through libvirt); empty = $data_dir/backups.
// Needs room for full disk copies - point it to a separate disk or a mounted NFS share
// (Docker: mount a volume at /app/data/backups or set this to the mount point)
$backup_dir = '';

// notifications (channels are added on the Notifications page): free space below
// this percentage of a storage pool or of the backup directory is reported
$notify_space_percent = 10;
// SMTP server for e-mail notifications; $smtp_security: starttls (port 587),
// ssl (port 465) or none (port 25); $smtp_port 0 = the default of the security mode
$smtp_host = '';
$smtp_port = 0;
$smtp_security = 'starttls';
$smtp_user = '';
$smtp_password = '';
$smtp_from = '';                            // default: php-virt-manager@<host name>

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
