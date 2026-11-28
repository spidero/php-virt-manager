<?php

// Prometheus metrics, see lib/metrics.php; scrape with an API token:
//   authorization: {type: Bearer, credentials: pvm_...}

require_once __DIR__.'/config.php';
require_once __DIR__.'/vendor/autoload.php';
require_once __DIR__.'/lib/bootstrap.php';

header('Cache-Control: no-store');
$ip = client_ip();
$user = login_locked_for($ip) ? null : api_token_user(api_bearer_token($_SERVER));
if (!$user || !role_allows($user['role'], 'view')) {
    if (!$user) {
        login_register_failure($ip);
    }
    http_response_code($user ? 403 : 401);
    header('Content-Type: text/plain; charset=utf-8');
    echo $user ? "the role of the token does not see the hosts (viewer or higher needed)\n" : "invalid or missing token (Authorization: Bearer pvm_...)\n";
    exit;
}
header('Content-Type: text/plain; version=0.0.4; charset=utf-8');
echo metrics_render(metrics_collect());
