<?php

// loads the libraries and fills defaults for settings missing in older
// config.php files; shared by web pages, bin/cron.php and tests

require_once __DIR__.'/common.php';
require_once __DIR__.'/i18n.php';
require_once __DIR__.'/db.php';
require_once __DIR__.'/users.php';
require_once __DIR__.'/auth.php';
require_once __DIR__.'/ldapauth.php';
require_once __DIR__.'/actionlog.php';
require_once __DIR__.'/connections.php';
require_once __DIR__.'/domain.php';
require_once __DIR__.'/console.php';
require_once __DIR__.'/vmedit.php';
require_once __DIR__.'/storage.php';
require_once __DIR__.'/jobs.php';
require_once __DIR__.'/jobhandlers.php';
require_once __DIR__.'/stats.php';
require_once __DIR__.'/history.php';
require_once __DIR__.'/cloud.php';
require_once __DIR__.'/cloudcatalog.php';
require_once __DIR__.'/sshkeys.php';
require_once __DIR__.'/favorites.php';
require_once __DIR__.'/networks.php';
require_once __DIR__.'/hostdev.php';
require_once __DIR__.'/update.php';
require_once __DIR__.'/owners.php';
require_once __DIR__.'/schedules.php';
require_once __DIR__.'/backup.php';
require_once __DIR__.'/tags.php';
require_once __DIR__.'/import.php';
require_once __DIR__.'/notify.php';
require_once __DIR__.'/metrics.php';
require_once __DIR__.'/cluster.php';
require_once __DIR__.'/api.php';

// $GLOBALS works both at file scope (web, cron) and when included from a function (tests)
$GLOBALS['data_dir']             ??= dirname(__DIR__).'/data';
$GLOBALS['login_max_attempts']   ??= 5;
$GLOBALS['login_lock_seconds']   ??= 900;
$GLOBALS['console_enabled']      ??= false;
$GLOBALS['console_novnc_url']    ??= 'novnc/vnc_lite.html';
$GLOBALS['console_ws_path']      ??= 'websockify';
$GLOBALS['smarty_caching']       ??= 0;
$GLOBALS['auth_user']            ??= 'admin';
$GLOBALS['auth_password_hash']   ??= '';
$GLOBALS['action_log_max_bytes'] ??= 5 * 1024 * 1024;
$GLOBALS['action_log_keep']      ??= 5;
$GLOBALS['cloud_catalog_url']    ??= CLOUD_CATALOG_DEFAULT_URL;
$GLOBALS['cloud_catalog_auto_sync'] ??= true;
$GLOBALS['update_check']         ??= true;
$GLOBALS['stats_history']        ??= true;
$GLOBALS['stats_history_minute_hours'] ??= 48;
$GLOBALS['stats_history_days']   ??= 90;
$GLOBALS['timezone']             ??= system_timezone();
$GLOBALS['ui_theme']             ??= 'classic';
$GLOBALS['backup_dir']           ??= '';
$GLOBALS['notify_space_percent'] ??= 10;
$GLOBALS['smtp_host']            ??= '';
$GLOBALS['smtp_port']            ??= 0;
$GLOBALS['smtp_security']        ??= 'starttls';
$GLOBALS['smtp_user']            ??= '';
$GLOBALS['smtp_password']        ??= '';
$GLOBALS['smtp_from']            ??= '';
$GLOBALS['ldap_enabled']         ??= false;
$GLOBALS['ldap_uri']             ??= '';
$GLOBALS['ldap_starttls']        ??= false;
$GLOBALS['ldap_bind_dn']         ??= '';
$GLOBALS['ldap_bind_password']   ??= '';
$GLOBALS['ldap_base_dn']         ??= '';
$GLOBALS['ldap_user_filter']     ??= '(uid={username})';
$GLOBALS['ldap_group_attribute'] ??= 'memberOf';
$GLOBALS['ldap_group_filter']    ??= '';
$GLOBALS['ldap_group_base_dn']   ??= '';
$GLOBALS['ldap_group_roles']     ??= [];
$GLOBALS['ldap_default_role']    ??= '';
$GLOBALS['ldap_timeout']         ??= 5;

// all times in the panel, the logs and the snapshot schedules use this zone
date_default_timezone_set(in_array($GLOBALS['timezone'], timezone_identifiers_list(), true) ? $GLOBALS['timezone'] : 'UTC');
