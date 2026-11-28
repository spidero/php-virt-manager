<?php

// JSON endpoint of the chart range switch: usage history of one machine (?node=)
// or of the host (?host=1) for ?range= (1h, 6h, 24h, 7d, 30d), see lib/history.php

require_once 'function.php';

$node = (string)($_GET['node'] ?? '');
$host = !empty($_GET['host']);
$range = (string)($_GET['range'] ?? '');
if (!isset(HISTORY_RANGES[$range]) || ($host ? !can('view') : !machine_visible($con, $node))) {
    http_response_code(404);
    exit;
}

header('Content-Type: application/json');
header('Cache-Control: no-store');
echo json_encode(history_series(connection_current_key(), $host ? '' : $node, $range, time()));
