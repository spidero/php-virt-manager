<?php

require_once 'function.php';
// importing creates machines outside the quotas of own-machine roles: roles that see the host
require_permission('create');
require_permission('view');

$pools = storage_active_pools($con);
$networks = nic_targets_for($con, $connection);
$form = ['source' => 'upload', 'url' => '', 'volume' => '', 'name' => '', 'memory' => 0, 'vcpus' => 0, 'firmware' => '',
    'os' => '', 'pool' => array_key_first($pools) ?? '', 'network' => nic_target_default($networks), 'start' => 0];
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // a body larger than post_max_size arrives empty (no CSRF token either)
    if (!$_POST && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        flash_set('danger', t('The file is larger than the upload limit (%s).', ini_get('post_max_size')));
        redirect('import.php');
    }
    csrf_require();
    readonly_guard('import.php', 'create');
    ['errors' => $errors, 'form' => $form, 'params' => $params] = import_request($con, $_POST);
    if (!$errors && $form['source'] === 'upload') {
        $file = $_FILES['file'] ?? null;
        if (!$file || $file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
            $errors[] = ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_INI_SIZE
                ? t('The file is larger than the upload limit (%s).', ini_get('upload_max_filesize'))
                : t('Choose a file to upload.');
        }
        else {
            $params['file'] = data_path('tmp/upload-'.bin2hex(random_bytes(8)));
            if (!move_uploaded_file($file['tmp_name'], $params['file'])) {
                $errors[] = t('The uploaded file could not be stored.');
            }
            $details = $file['name'].' ('.format_bytes($file['size']).')';
        }
    }
    if (!$errors) {
        $id = job_create('import', $params + owner_job_params());
        action_log('import_queued', $form['name'], true, ($details ?? ($form['url'] ?: $form['volume'])).' (job #'.$id.')');
        flash_set('success', t('Import of %s started in the background (job #%d).', $form['name'], $id));
        redirect('jobs.php');
    }
}

$smarty->assign('form', $form);
$smarty->assign('errors', $errors);
$smarty->assign('pools', $pools);
$smarty->assign('networks', $networks);
$smarty->assign('volumes', import_volumes($con));
$smarty->assign('upload_limit', ini_get('upload_max_filesize'));
$smarty->display('import.tpl');
