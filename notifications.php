<?php

require_once 'function.php';
require_permission('admin');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_require();
    $action = (string)($_POST['action'] ?? '');
    $channel = notify_channel_find((int)($_POST['id'] ?? 0));
    if ($action === 'add') {
        $type = (string)($_POST['type'] ?? '');
        $target = trim((string)($_POST['target'] ?? ''));
        $events = array_values(array_map('strval', (array)($_POST['events'] ?? [])));
        if ($problem = notify_channel_problem($type, $target, $events)) {
            flash_set('danger', $problem);
        }
        else {
            $id = notify_channel_add($type, $target, $events);
            action_log('notify_channel_add', NOTIFY_TYPES[$type], true, '#'.$id.' '.implode(',', $events));
            flash_set('success', t('Channel added. Send a test to check it.'));
        }
    }
    elseif (!$channel) {
        flash_set('danger', t('Unknown channel.'));
    }
    elseif ($action === 'test') {
        $ok = notify_send($channel, 'test', 'Test notification', 'This is a test from php-virt-manager ('.current_user()['username'].').');
        $channel = notify_channel_find($channel['id']);
        flash_set($ok ? 'success' : 'danger', $ok ? t('Test sent.') : t('Test failed: %s', (string)$channel['last_status']));
    }
    elseif ($action === 'toggle') {
        notify_channel_set_enabled($channel['id'], !$channel['enabled']);
        flash_set('success', $channel['enabled'] ? t('Channel paused.') : t('Channel resumed.'));
    }
    elseif ($action === 'delete') {
        notify_channel_delete($channel['id']);
        action_log('notify_channel_delete', NOTIFY_TYPES[$channel['type']] ?? $channel['type'], true, '#'.$channel['id']);
        flash_set('success', t('Channel deleted.'));
    }
    redirect('notifications.php');
}

$smarty->assign('channels', notify_channels());
$smarty->assign('types', NOTIFY_TYPES);
$smarty->assign('events', NOTIFY_EVENTS);
$smarty->assign('smtp_ready', trim((string)$smtp_host) !== '');
$smarty->assign('space_percent', $notify_space_percent);
$smarty->display('notifications.tpl');
