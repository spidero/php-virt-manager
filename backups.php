<?php

require_once 'function.php';
// backups of all machines of the connection, also of deleted ones; restoring
// creates a machine (create), deleting a backup is for administrators
require_permission('view');

$conn = connection_current_key();
$back = 'backups.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_require();
    $action = (string)($_POST['action'] ?? '');
    $machine = (string)($_POST['machine'] ?? '');
    $backup = backup_find($conn, $machine, (string)($_POST['backup'] ?? ''));
    if (!$backup) {
        flash_set('danger', t('Unknown backup.'));
        redirect($back);
    }
    if ($action === 'restore') {
        readonly_guard($back, 'create');
        $name = trim((string)($_POST['name'] ?? ''));
        $pool = (string)($_POST['pool'] ?? '');
        if ($problem = backup_restore_problem($con, $backup, $name, $pool)) {
            flash_set('danger', $problem);
            redirect($back.'?machine='.urlencode($machine).'&backup='.urlencode($backup['id']).'#restore');
        }
        if (job_pending('backup_restore', 'name', $name)) {
            flash_set('warning', t('Machine %s is already being restored.', $name));
            redirect($back);
        }
        $id = job_create('backup_restore', ['conn' => $conn, 'machine' => $machine, 'backup' => $backup['id'],
            'name' => $name, 'pool' => $pool, 'start' => !empty($_POST['start'])] + owner_job_params());
        action_log('backup_restore_queued', $name, true, $machine.' '.$backup['id'].' (job #'.$id.')');
        flash_set('success', t('Restore of %s started in the background (job #%d).', $name, $id));
        redirect('jobs.php');
    }
    if ($action === 'delete') {
        readonly_guard($back, 'admin');
        $ok = backup_delete($backup);
        action_log('backup_delete', $machine, $ok, $backup['id']);
        flash_set($ok ? 'success' : 'danger', $ok ? t('Backup %s of %s deleted.', $backup['id'], $machine) : t('Backup %s could not be deleted.', $backup['id']));
        redirect($back);
    }
    flash_set('danger', t('Unknown action: %s', $action));
    redirect($back);
}

$all = backup_list_all($conn);
$existing = libvirt_list_domains($con) ?: [];
$selected = null;
if (isset($_GET['machine'], $_GET['backup'])) {
    $selected = backup_find($conn, (string)$_GET['machine'], (string)$_GET['backup']);
}
$total = 0;
foreach ($all as $list) {
    $total += array_sum(array_column($list, 'size'));
}
$free = @disk_free_space(is_dir(backup_root()) ? backup_root() : dirname(backup_root()));

$smarty->assign('all_backups', $all);
$smarty->assign('existing', array_flip($existing));
$smarty->assign('selected', $selected);
$smarty->assign('restore_name', $selected ? (in_array($selected['machine'], $existing, true) ? $selected['machine'].'-restored' : $selected['machine']) : '');
$smarty->assign('pools', array_keys(storage_active_pools($con)));
$smarty->assign('backup_root', backup_root());
$smarty->assign('backup_total', $total);
$smarty->assign('backup_free', $free === false ? null : $free);
$smarty->assign('can_restore', can('create') && !$readonly);
$smarty->display('backups.tpl');
