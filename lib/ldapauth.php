<?php

// LDAP / Active Directory login (settings $ldap_* in config.php).
// Accounts with auth_source 'local' always use the password stored in the panel;
// other usernames are checked against the directory: search the user entry
// (with the service account or anonymously), then bind with its DN and the
// given password. The account is created in the panel on the first login.
//
// Role: when $ldap_group_roles is not empty it decides on every login (the first
// group in the order of the mapping the user belongs to, else $ldap_default_role,
// else the login is refused). With an empty mapping new accounts get
// $ldap_default_role and an administrator changes the role in the panel.

const LDAP_AUTH_SOURCES = ['local', 'ldap'];

// replaces {username} (and {dn}) in a filter, values escaped for LDAP filters
function ldapauth_filter($template, $username, $dn = '') {
    return strtr((string)$template, [
        '{username}' => ldapauth_escape($username),
        '{dn}'       => ldapauth_escape($dn),
    ]);
}

// RFC 4515 filter escaping; same as ldap_escape(..., LDAP_ESCAPE_FILTER), which
// is not available without the extension (tests, the message about it missing)
function ldapauth_escape($value) {
    return preg_replace_callback('/[\\\\*()\x00]/', fn($m) => sprintf('\\%02x', ord($m[0])), (string)$value);
}

// whether role mapping by groups is configured
function ldapauth_group_roles() {
    $map = [];
    foreach ((array)($GLOBALS['ldap_group_roles'] ?? []) as $group => $role) {
        if (isset(ROLES[$role])) {
            $map[(string)$group] = $role;
        }
    }
    return $map;
}

// role for the given group DNs: first mapped group (in mapping order) the user
// belongs to, then the default role; null = no access.
// $current_role: role of an existing account, kept when no mapping is configured
function ldapauth_role(array $groups, $current_role = null) {
    $default = (string)($GLOBALS['ldap_default_role'] ?? '');
    $default = isset(ROLES[$default]) ? $default : null;
    $map = ldapauth_group_roles();
    if (!$map) {
        return $current_role ?? $default;
    }
    $member = [];
    foreach ($groups as $dn) {
        $member[ldapauth_normalize_dn($dn)] = true;
    }
    foreach ($map as $group => $role) {
        if (isset($member[ldapauth_normalize_dn($group)])) {
            return $role;
        }
    }
    return $default;
}

// DN comparison: case and spaces around separators do not matter
function ldapauth_normalize_dn($dn) {
    return mb_strtolower(preg_replace('/\s*([,=])\s*/', '$1', trim((string)$dn)));
}

// values of one attribute from an ldap_get_entries() entry (lower-case keys)
function ldapauth_entry_values(array $entry, $attribute) {
    $values = $entry[strtolower((string)$attribute)] ?? [];
    unset($values['count']);
    return array_values(array_map('strval', (array)$values));
}

// checks the password in the directory:
// ['status' => 'ok', 'dn' => ..., 'groups' => [...]], ['status' => 'invalid']
// or ['status' => 'error', 'error' => message for the log]
function ldapauth_login($username, $password) {
    $cfg = fn($name, $default = '') => $GLOBALS['ldap_'.$name] ?? $default;
    // empty password = unauthenticated bind, which many servers accept
    if ($password === '' || !preg_match(USERNAME_PATTERN, $username)) {
        return ['status' => 'invalid'];
    }
    if (!function_exists('ldap_connect')) {
        return ['status' => 'error', 'error' => 'PHP ldap extension is not installed'];
    }
    $link = @ldap_connect((string)$cfg('uri'));
    if (!$link) {
        return ['status' => 'error', 'error' => 'invalid LDAP URI'];
    }
    ldap_set_option($link, LDAP_OPT_PROTOCOL_VERSION, 3);
    ldap_set_option($link, LDAP_OPT_REFERRALS, 0);
    ldap_set_option($link, LDAP_OPT_NETWORK_TIMEOUT, (int)$cfg('timeout', 5));
    if ($cfg('starttls', false) && !@ldap_start_tls($link)) {
        return ldapauth_error($link, 'STARTTLS');
    }
    // search with the service account, or anonymously when none is set
    $bind_dn = (string)$cfg('bind_dn');
    if (!@ldap_bind($link, $bind_dn !== '' ? $bind_dn : null, $bind_dn !== '' ? (string)$cfg('bind_password') : null)) {
        return ldapauth_error($link, 'service bind');
    }
    $group_attr = (string)$cfg('group_attribute', 'memberOf');
    $base = (string)$cfg('base_dn');
    $search = @ldap_search($link, $base, ldapauth_filter($cfg('user_filter', '(uid={username})'), $username),
        array_filter(['dn', $group_attr]), 0, 2);
    if (!$search) {
        return ldapauth_error($link, 'user search');
    }
    $entries = ldap_get_entries($link, $search);
    // unknown or ambiguous name: not distinguishable from a wrong password for the user
    if (($entries['count'] ?? 0) !== 1) {
        return ['status' => 'invalid'];
    }
    $dn = (string)$entries[0]['dn'];
    $groups = $group_attr !== '' ? ldapauth_entry_values($entries[0], $group_attr) : [];

    if (!@ldap_bind($link, $dn, $password)) {
        // 49 = invalid credentials, anything else is a server problem
        return ldap_errno($link) === 49 ? ['status' => 'invalid'] : ldapauth_error($link, 'user bind');
    }

    // groups listing their members (e.g. groupOfNames or posixGroup without memberOf);
    // searched with the service account again, the user may not read the groups
    $group_filter = (string)$cfg('group_filter');
    if ($group_filter !== '') {
        if ($bind_dn !== '' && !@ldap_bind($link, $bind_dn, (string)$cfg('bind_password'))) {
            return ldapauth_error($link, 'service bind');
        }
        $found = @ldap_search($link, (string)$cfg('group_base_dn', $base) ?: $base,
            ldapauth_filter($group_filter, $username, $dn), ['dn']);
        if (!$found) {
            return ldapauth_error($link, 'group search');
        }
        $list = ldap_get_entries($link, $found);
        for ($i = 0; $i < ($list['count'] ?? 0); $i++) {
            $groups[] = (string)$list[$i]['dn'];
        }
    }
    ldap_unbind($link);
    return ['status' => 'ok', 'dn' => $dn, 'groups' => $groups];
}

function ldapauth_error($link, $step) {
    $error = $step.': '.ldap_error($link);
    @ldap_unbind($link);
    return ['status' => 'error', 'error' => $error];
}

// after a successful directory login: creates or updates the panel account;
// returns the account, or null when the user has no role (no access)
function ldapauth_sync_user($username, array $groups) {
    $account = user_find_by_name($username);
    $role = ldapauth_role($groups, $account['role'] ?? null);
    if ($role === null) {
        return null;
    }
    if (!$account) {
        // the password is checked by the directory, the stored hash never matches
        $id = user_create($username, '', $role, 'ldap');
        action_log('user_create', $username, true, $role.', LDAP', $username);
        return user_find($id);
    }
    if ($account['role'] !== $role) {
        user_update($account['id'], ['role' => $role]);
        action_log('user_role', $account['username'], true, $role.', LDAP', $account['username']);
        $account['role'] = $role;
    }
    return $account;
}
