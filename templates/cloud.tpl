{include file="header.tpl"}
<div class="card mb-3">
  <div class="card-header d-flex justify-content-between align-items-center">
    <span>{'Cloud images'|t}</span>
{if $can.admin}
    <a href="cloud-catalog.php" class="small">{'Edit catalog'|t}</a>
{/if}
  </div>
  <div class="table-responsive">
  <table class="table table-sm align-middle mb-0">
    <thead><tr><th>{'Image'|t}</th><th>{'State'|t}</th><th></th></tr></thead>
    <tbody>
{foreach $catalog as $key => $img}
      <tr>
        <td>{$img.label}</td>
        <td>
{if isset($downloaded[$key]) && !isset($downloading[$key])}
          <span class="badge text-bg-success">{'downloaded'|t}</span> <small class="text-body-secondary">{$downloaded[$key].pool}, {$downloaded[$key].size}</small>
{elseif isset($downloading[$key])}
          {include file="job_progress.tpl" job=$downloading[$key]}
{else}
          <span class="badge text-bg-secondary">{'not downloaded'|t}</span>
{/if}
        </td>
        <td class="text-end">
{if isset($downloaded[$key]) && !isset($downloading[$key]) && $allow.admin && count($pools) > 1}
          <form method="post" action="cloud.php" class="d-inline-flex gap-1">
            <input type="hidden" name="csrf" value="{$csrf_token}">
            <input type="hidden" name="action" value="move">
            <input type="hidden" name="image" value="{$key}">
            <select name="pool" class="form-select form-select-sm w-auto" aria-label="{'Move to storage pool'|t}">
{foreach $pools as $name => $free}{if $name != $downloaded[$key].pool}
              <option value="{$name}">{$name} ({$free})</option>
{/if}{/foreach}
            </select>
            <button type="submit" class="btn btn-outline-secondary btn-sm text-nowrap">{'Move'|t}</button>
          </form>
{/if}
{if !isset($downloaded[$key]) && !isset($downloading[$key]) && $allow.admin && $pools}
          <form method="post" action="cloud.php" class="d-inline-flex gap-1">
            <input type="hidden" name="csrf" value="{$csrf_token}">
            <input type="hidden" name="action" value="download">
            <input type="hidden" name="image" value="{$key}">
            <select name="pool" class="form-select form-select-sm w-auto" aria-label="{'Storage pool'|t}">
{foreach $pools as $name => $free}
              <option value="{$name}">{$name} ({$free})</option>
{/foreach}
            </select>
            <button type="submit" class="btn btn-outline-primary btn-sm text-nowrap">{'Download'|t}</button>
          </form>
{/if}
        </td>
      </tr>
{/foreach}
    </tbody>
  </table>
  </div>
</div>

<div class="card mb-3">
  <div class="card-header">{'New machine from a cloud image'|t}</div>
  <div class="card-body">
{if !$iso_tool}
    <div class="alert alert-warning">{'xorriso or genisoimage is required to build the cloud-init ISO.'|t}</div>
{/if}
{if $errors}
    <div class="alert alert-danger">{foreach $errors as $e}{$e}<br>{/foreach}</div>
{/if}
{if !$downloaded}
    <p class="text-body-secondary mb-0">{'Download an image first.'|t}</p>
{else}
    <form method="post" action="cloud.php">
      <input type="hidden" name="csrf" value="{$csrf_token}">
      <input type="hidden" name="action" value="create">
      <div class="row">
        <div class="col-md-6 mb-3">
          <label class="form-label" for="image">{'Image'|t}</label>
          <select class="form-select" id="image" name="image">
{foreach $downloaded as $key => $d}
            <option value="{$key}"{if $form.image==$key} selected{/if}>{$image_labels[$key]|default:$key}</option>
{/foreach}
          </select>
        </div>
        <div class="col-md-6 mb-3">
          <label class="form-label" for="name">{'Name'|t} ({'also the hostname'|t})</label>
          <input type="text" class="form-control" id="name" name="name" value="{$form.name}" required pattern="[A-Za-z0-9][A-Za-z0-9._\-]{ldelim}0,63{rdelim}">
        </div>
        <div class="col-md-4 mb-3">
          <label class="form-label" for="memory">{'Memory (MB)'|t}</label>
          <input type="number" class="form-control" id="memory" name="memory" value="{$form.memory}" min="256" max="{$max_memory_mb}" step="256" required>
        </div>
        <div class="col-md-4 mb-3">
          <label class="form-label" for="vcpus">{'vCPUs'|t}</label>
          <input type="number" class="form-control" id="vcpus" name="vcpus" value="{$form.vcpus}" min="1" max="{$max_vcpus}" required>
        </div>
        <div class="col-md-4 mb-3">
          <label class="form-label" for="disk">{'Disk (GB, qcow2)'|t}</label>
          <input type="number" class="form-control" id="disk" name="disk" value="{$form.disk}" min="3" max="4096" required>
        </div>
        <div class="col-md-6 mb-3">
          <label class="form-label" for="pool">{'Disk storage pool'|t}</label>
          <select class="form-select" id="pool" name="pool">
{foreach $pools as $name => $free}
            <option value="{$name}"{if $form.pool==$name} selected{/if}>{$name} ({$free})</option>
{/foreach}
          </select>
        </div>
        <div class="col-md-6 mb-3">
          <label class="form-label" for="network">{'Network'|t}</label>
          <select class="form-select" id="network" name="network">
{foreach $networks as $target => $label}
            <option value="{$target}"{if $form.network==$target} selected{/if}>{$label}</option>
{/foreach}
          </select>
        </div>
        <div class="col-md-6 mb-3">
          <label class="form-label" for="user">{'User in the machine'|t}</label>
          <input type="text" class="form-control" id="user" name="user" value="{$form.user}" required pattern="[a-z_][a-z0-9_\-]{ldelim}0,31{rdelim}">
          <select class="form-select form-select-sm mt-1" id="sudo" name="sudo" aria-label="sudo">
            <option value="nopasswd"{if $form.sudo=='nopasswd'} selected{/if}>{'sudo without a password'|t}</option>
            <option value="password"{if $form.sudo=='password'} selected{/if}>{'sudo with the password'|t}</option>
            <option value="none"{if $form.sudo=='none'} selected{/if}>{'no sudo'|t}</option>
          </select>
        </div>
        <div class="col-md-6 mb-3">
          <label class="form-label" for="password">{'Password'|t} ({'optional'|t})</label>
          <input type="password" class="form-control" id="password" name="password" autocomplete="new-password">
          <div class="form-text">{'Enables password login over SSH and on the console.'|t}</div>
        </div>
        <div class="col-12 mb-3">
          <div class="form-label">{'Saved SSH keys'|t}</div>
{foreach $saved_keys as $k}
          <div class="form-check">
            <input type="checkbox" class="form-check-input" id="ssh_key_{$k.id}" name="ssh_key_ids[]" value="{$k.id}"{if isset($selected_keys[$k.id])} checked{/if}>
            <label class="form-check-label" for="ssh_key_{$k.id}">{$k.name} <small class="text-body-secondary font-monospace">{$k.fingerprint}</small></label>
          </div>
{foreachelse}
          <div class="form-text mt-0">{'No saved keys yet.'|t}</div>
{/foreach}
          <div class="form-text"><a href="sshkeys.php">{'Manage your SSH keys'|t}</a></div>
        </div>
        <div class="col-12 mb-3">
          <label class="form-label" for="ssh_keys">{'Additional SSH public keys'|t} ({'one per line'|t})</label>
          <textarea class="form-control font-monospace small" id="ssh_keys" name="ssh_keys" rows="3" placeholder="ssh-ed25519 AAAA... user@host">{$form.ssh_keys}</textarea>
        </div>
      </div>
      <details class="mb-3"{if $form.ip || $form.dns || $form.user_data} open{/if}>
        <summary class="mb-2">{'Network address and additional cloud-init configuration'|t}</summary>
        <div class="row">
          <div class="col-md-4 mb-3">
            <label class="form-label" for="ip">{'Static address'|t}</label>
            <input type="text" class="form-control" id="ip" name="ip" value="{$form.ip}" placeholder="192.168.122.50/24">
            <div class="form-text">{'Empty: DHCP.'|t}</div>
          </div>
          <div class="col-md-4 mb-3">
            <label class="form-label" for="gateway">{'Gateway'|t}</label>
            <input type="text" class="form-control" id="gateway" name="gateway" value="{$form.gateway}" placeholder="192.168.122.1">
          </div>
          <div class="col-md-4 mb-3">
            <label class="form-label" for="dns">{'DNS servers'|t}</label>
            <input type="text" class="form-control" id="dns" name="dns" value="{$form.dns}" placeholder="192.168.122.1, 1.1.1.1">
          </div>
          <div class="col-12 mb-3">
            <label class="form-label" for="user_data">{'Additional cloud-init configuration'|t} ({'optional'|t})</label>
            <textarea class="form-control font-monospace small" id="user_data" name="user_data" rows="6" placeholder="#cloud-config&#10;packages: [nginx]&#10;runcmd:&#10;  - systemctl enable --now nginx">{$form.user_data}</textarea>
            <div class="form-text">{'A #cloud-config document or a script starting with #!. It is added to the configuration of the panel: lists (packages, runcmd, write_files) are appended, settings made by the panel (user, hostname) are kept.'|t}</div>
          </div>
        </div>
      </details>
      <div class="form-check mb-3">
        <input type="checkbox" class="form-check-input" id="start" name="start" value="1"{if $form.start} checked{/if}>
        <label class="form-check-label" for="start">{'Start after creation'|t}</label>
      </div>
      <button type="submit" class="btn btn-primary">{'Create'|t}</button>
    </form>
{/if}
  </div>
</div>
{include file="footer.tpl"}
