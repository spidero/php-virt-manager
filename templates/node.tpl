{include file="header.tpl"}
{* form posting an action to node.php; $confirm adds a JS confirmation *}
{function name=action_button action='' label='' class='btn-info' confirm='' extra=[]}
<form method="post" action="node.php" class="d-inline-block me-1 mb-1"{if $confirm} data-confirm="{$confirm}"{/if}>
  <input type="hidden" name="csrf" value="{$csrf_token}">
  <input type="hidden" name="node" value="{$node}">
  <input type="hidden" name="action" value="{$action}">
{foreach $extra as $k => $v}
  <input type="hidden" name="{$k}" value="{$v}">
{/foreach}
  <button type="submit" class="btn {$class}">{$label}</button>
</form>
{/function}
<div class="card mb-3">
  <div class="card-body">
    <h5>{include file="star.tpl" name=$node back='node'} {$node} <span class="badge text-bg-{$state.color}">{$state.label|t}</span>{if $managed_save} <span class="badge text-bg-info">{'saved state'|t}</span>{/if}</h5>
{if $vm_title}
    <div class="fw-semibold">{$vm_title}</div>
{/if}
{if $vm_description}
    <div class="small text-body-secondary mb-1" style="white-space: pre-line">{$vm_description}</div>
{/if}
    <p class="text-body-secondary mb-2"><small>UUID: {$domain_uuid}{if $owner} &middot; {'owner'|t}: {$owner}{/if}</small></p>
    <div class="mb-3 d-flex flex-wrap align-items-center gap-1">
{foreach $tags as $tag}
      <a href="index.php?tag={$tag|escape:'url'}" class="badge rounded-pill text-bg-light border text-decoration-none">{$tag}</a>
{/foreach}
{if $allow.operate}
      <details class="d-inline-block">
        <summary class="small text-body-secondary">{if $tags}{'edit tags'|t}{else}{'add tags'|t}{/if}</summary>
        <form method="post" action="node.php" class="d-flex gap-1 mt-1">
          <input type="hidden" name="csrf" value="{$csrf_token}">
          <input type="hidden" name="node" value="{$node}">
          <input type="hidden" name="action" value="tags">
          <input type="text" name="tags" value="{$tags|join:' '}" class="form-control form-control-sm" style="min-width: 18rem" placeholder="{'e.g. web production team-a'|t}" aria-label="{'Tags'|t}">
          <button type="submit" class="btn btn-outline-primary btn-sm">{'Save'|t}</button>
        </form>
      </details>
{/if}
    </div>

{if $allow.operate}
    <div class="mb-3">
    {if $info['state']==1}
        {call action_button action='stop' label={'Shut down'|t}}
        {call action_button action='reboot' label={'Reboot'|t}}
        {call action_button action='suspend' label={'Pause'|t}}
        {call action_button action='save' label={'Save state'|t} class='btn-outline-secondary' confirm={'Save the memory of %s to disk and stop it? The next start continues where it left off.'|t:$node}}
        {call action_button action='reset' label={'Reset'|t} class='btn-outline-danger' confirm={'Reset %s like the reset button? Unsaved data in the machine will be lost.'|t:$node}}
        {call action_button action='destroy' label={'Force stop'|t} class='btn-danger' confirm={'Force stop %s? Unsaved data in the machine will be lost.'|t:$node}}
    {elseif $info['state']==3}
        {call action_button action='resume' label={'Resume'|t}}
        {call action_button action='destroy' label={'Force stop'|t} class='btn-danger' confirm={'Force stop %s? Unsaved data in the machine will be lost.'|t:$node}}
    {elseif $info['state']==5}
        {call action_button action='start' label=($managed_save)?{'Restore'|t}:{'Start'|t} class='btn-success'}
      {if $managed_save}
        {call action_button action='discard_save' label={'Discard saved state'|t} class='btn-outline-danger' confirm={'Discard the saved state of %s? The next start boots the machine from scratch, unsaved data is lost.'|t:$node}}
      {/if}
    {/if}
        <a href="edit.php?node={$node|escape:'url'}" class="btn btn-outline-secondary mb-1">{'Edit'|t}</a>
    {if $graphics && $graphics.type=='vnc' && $active && $console_enabled}
        <a href="console.php?node={$node|escape:'url'}" target="_blank" class="btn btn-secondary mb-1">{'Console'|t}</a>
    {/if}
    {if $serial_port && $active && $console_enabled}
        <a href="serial.php?node={$node|escape:'url'}" target="_blank" class="btn btn-secondary mb-1">{'Text console'|t}</a>
    {/if}
    </div>
    {if $info['state']==1 && !$readonly}
    <div class="mb-3">{include file="sendkeys.tpl"}</div>
    {/if}
{/if}

    <div class="row">
      <div class="col-md-6">
        <table class="table table-sm">
          <tr><th>{'Memory'|t}</th><td>{'%s GB (max %s GB)'|t:$info['memory']:$info['maxMem']}</td></tr>
          <tr><th>{'vCPUs'|t}</th><td>{$info['nrVirtCpu']}</td></tr>
          <tr><th>{'CPU time'|t}</th><td>{$info['cpuUsed']} s</td></tr>
          <tr><th>{'Autostart'|t}</th><td>
            {if $autostart}{'on'|t}{else}{'off'|t}{/if}
            {if $allow.operate}
              {call action_button action='autostart' label=($autostart)?{'disable'|t}:{'enable'|t} class='btn-link btn-sm p-0 ms-2' extra=['enable'=>($autostart)?'0':'1']}
            {/if}
          </td></tr>
          <tr><th>{'Graphics'|t}</th><td>
{if $graphics}
            {$graphics.type|upper}{if $active && $graphics.port > 0} {$graphics.listen}:{$graphics.port}{/if}
{else}
            {'none'|t}
{/if}
{if $persistent_graphics && $persistent_graphics.type=='spice' && $allow.operate}
            {call action_button action='switch_vnc' label={'switch to VNC'|t} class='btn-link btn-sm p-0 ms-2' confirm={'Switch %s from SPICE to VNC? SPICE agent channels and USB redirection will be removed. Takes effect after the machine is shut down and started again.'|t:$node}}
{/if}
          </td></tr>
        </table>
      </div>
      <div class="col-md-6 text-center">
{if $active && $graphics}
        <img id="screenshot" src="screenshot.php?node={$node|escape:'url'}" alt="{'screen of %s'|t:$node}" class="img-fluid border" style="max-height: 240px;">
        <div><small class="text-body-secondary">{'screen preview, refreshed every 5 s'|t}</small></div>
{/if}
      </div>
    </div>
  </div>
</div>

{if $active || $stats_history}
<div class="card mb-3">
  <div class="card-header">
{if $stats_history}
    <div class="btn-group btn-group-sm float-end" role="group" aria-label="{'Time range'|t}" data-range-switch data-empty-text="{'No data for this period yet'|t}">
{if $active}
      <button type="button" class="btn btn-outline-secondary active" data-range="live">{'Live'|t}</button>
{/if}
{foreach ['1h' => '1 h', '6h' => '6 h', '24h' => '24 h', '7d' => '7 days', '30d' => '30 days'] as $r => $label}
      <button type="button" class="btn btn-outline-secondary" data-range="{$r}">{$label|t}</button>
{/foreach}
    </div>
{/if}
    {'Usage'|t} <small class="text-body-secondary" data-range-note data-live-note="{'last 5 minutes, every 5 s'|t}" data-history-note="{'collected every minute'|t}">{if $active}({'last 5 minutes, every 5 s'|t}){/if}</small>
  </div>
  <div class="card-body">
    <div class="row g-3">
      <div class="col-md-6"><canvas class="w-100" style="height: 110px" data-series="cpu" data-labels="{'CPU'|t}" data-unit="%"></canvas></div>
      <div class="col-md-6"><canvas class="w-100" style="height: 110px" data-series="mem" data-labels="{'Memory (host RSS)'|t}" data-unit="MB"></canvas></div>
      <div class="col-md-6"><canvas class="w-100" style="height: 110px" data-series="disk_rd,disk_wr" data-labels="{'Disk read'|t},{'Disk write'|t}" data-unit="MB/s"></canvas></div>
      <div class="col-md-6"><canvas class="w-100" style="height: 110px" data-series="net_rx,net_tx" data-labels="{'Network in'|t},{'Network out'|t}" data-unit="MB/s"></canvas></div>
    </div>
  </div>
</div>
{/if}

<div class="card mb-3">
  <div class="card-header">{'Disks'|t}</div>
  <table class="table table-sm mb-0">
    <thead><tr><th>{'Target'|t}</th><th>{'Type'|t}</th><th>{'Bus'|t}</th><th>{'Source'|t}</th><th>{'Size'|t}</th></tr></thead>
    <tbody>
{foreach from=$disks item=d}
      <tr><td>{$d.target}</td><td>{$d.device}</td><td>{$d.bus}</td><td><small>{$d.source|default:'-'}</small></td><td>{$d.size}</td></tr>
{foreachelse}
      <tr><td colspan="5">{'No disks'|t}</td></tr>
{/foreach}
    </tbody>
  </table>
</div>

<div class="card mb-3">
  <div class="card-header">{'Network interfaces'|t}</div>
  <table class="table table-sm mb-0">
    <thead><tr><th>{'Device'|t}</th><th>{'Source'|t}</th><th>{'Model'|t}</th><th>MAC</th><th>IP</th></tr></thead>
    <tbody>
{foreach from=$interfaces item=i}
      <tr>
        <td>{$i.target|default:'-'}</td><td>{$i.type}: {$i.source}</td><td>{$i.model}</td><td><code>{$i.mac}</code></td>
        <td>{foreach $i.addresses as $a}<span class="user-select-all">{$a.addr}</span><br>{foreachelse}<span class="text-body-secondary">-</span>{/foreach}</td>
      </tr>
{foreachelse}
      <tr><td colspan="5">{'No network interfaces'|t}</td></tr>
{/foreach}
    </tbody>
  </table>
</div>

<div class="card mb-3">
  <div class="card-header">{'Snapshots'|t}</div>
  <table class="table table-sm mb-0">
    <thead><tr><th>{'Name'|t}</th><th>{'Created'|t}</th><th>{'VM state'|t}</th><th>{'Description'|t}</th><th></th></tr></thead>
    <tbody>
{foreach from=$snapshots item=s}
      <tr>
        <td>{$s.name}</td><td>{$s.created|date_format:'%Y-%m-%d %H:%M'}</td><td>{$s.state|t}</td><td>{$s.description}</td>
        <td class="text-end text-nowrap">
{if $allow.operate}
          {call action_button action='snapshot_revert' label={'Revert'|t} class='btn-outline-warning btn-sm' extra=['snapshot'=>$s.name] confirm={'Revert %s to snapshot %s? Current state will be lost.'|t:$node:$s.name}}
          {call action_button action='snapshot_delete' label={'Delete'|t} class='btn-outline-danger btn-sm' extra=['snapshot'=>$s.name] confirm={'Delete snapshot %s?'|t:$s.name}}
{/if}
        </td>
      </tr>
{foreachelse}
      <tr><td colspan="5">{'No snapshots'|t}</td></tr>
{/foreach}
    </tbody>
  </table>
{if $schedules || $allow.admin}
  <div class="card-body border-bottom">
    <h6>{'Automatic snapshots'|t}</h6>
    {include file="schedule_form.tpl" list=$schedules kind='snapshot'}
  </div>
{/if}
{if $allow.operate}
  <div class="card-body">
    <form method="post" action="node.php" class="d-flex flex-wrap align-items-center">
      <input type="hidden" name="csrf" value="{$csrf_token}">
      <input type="hidden" name="node" value="{$node}">
      <input type="hidden" name="action" value="snapshot_create">
      <input type="text" name="name" class="form-control form-control-sm w-auto me-2 mb-1" placeholder="{'name (default: date)'|t}" pattern="[A-Za-z0-9][A-Za-z0-9._\-]{ldelim}0,63{rdelim}">
      <input type="text" name="description" class="form-control form-control-sm w-auto me-2 mb-1" placeholder="{'description'|t}">
      <button type="submit" class="btn btn-primary btn-sm mb-1">{'Create snapshot'|t}</button>
    </form>
  </div>
{/if}
</div>

<div class="card mb-3" id="backups">
  <div class="card-header">{'Backups'|t}</div>
  <table class="table table-sm align-middle mb-0">
    <thead><tr><th>{'Created'|t}</th><th>{'Size'|t}</th><th>{'Consistency'|t}</th><th>{'Disks'|t}</th>{if $can_restore}<th></th>{/if}</tr></thead>
    <tbody>
{foreach $backups as $b}
      <tr>
        <td class="text-nowrap">{$b.created_at|date_format:'%Y-%m-%d %H:%M'}{if $b.schedule} <span class="badge text-bg-secondary">{'scheduled'|t}</span>{/if}</td>
        <td class="text-nowrap">{$b.size|format_bytes}</td>
        <td><small>{include file="backup_consistency.tpl"}</small></td>
        <td><small>{foreach $b.disks as $d}{$d.target}{if !$d@last}, {/if}{/foreach}</small></td>
{if $can_restore}
        <td class="text-end"><a class="btn btn-outline-secondary btn-sm" href="backups.php?machine={$node|escape:'url'}&amp;backup={$b.id|escape:'url'}#restore">{'Restore'|t}</a></td>
{/if}
      </tr>
{foreachelse}
      <tr><td colspan="5">{'No backups'|t}</td></tr>
{/foreach}
    </tbody>
  </table>
{if $backup_schedules || $allow.admin}
  <div class="card-body border-top">
    <h6>{'Automatic backups'|t}</h6>
    {include file="schedule_form.tpl" list=$backup_schedules kind='backup'}
  </div>
{/if}
{if $allow.operate}
  <div class="card-body border-top">
    {call action_button action='backup_create' label={'Back up now'|t} class='btn-primary btn-sm'}
    <div class="form-text">{'A copy of the definition and all disks in the backup directory. A running machine keeps running: its disks are frozen for the copy, consistently when the QEMU guest agent runs in it.'|t}</div>
  </div>
{/if}
</div>

{if $allow.admin}
<div class="card mb-3">
  <div class="card-header">{'Owner'|t}</div>
  <div class="card-body">
{if $owner_candidates}
    <form method="post" action="node.php" class="d-flex flex-wrap gap-2 align-items-center">
      <input type="hidden" name="csrf" value="{$csrf_token}">
      <input type="hidden" name="node" value="{$node}">
      <input type="hidden" name="action" value="owner">
      <select name="owner" class="form-select form-select-sm w-auto" aria-label="{'Owner'|t}">
        <option value="0">{'(no owner)'|t}</option>
{foreach $owner_candidates as $u}
        <option value="{$u.id}"{if $u.id==$owner_id} selected{/if}>{$u.username} ({$u.role|t})</option>
{/foreach}
      </select>
      <button type="submit" class="btn btn-outline-primary btn-sm">{'Save'|t}</button>
    </form>
{/if}
    <div class="form-text">{'Users with the role user or localadmin see and operate only the machines they own.'|t}</div>
  </div>
</div>

<div class="card mb-3">
  <div class="card-header">{'Migration'|t}</div>
  <div class="card-body">
{if $migration_targets}
    <form method="post" action="node.php" class="d-flex flex-wrap gap-2 align-items-center" data-confirm="{'Move %s to the selected hypervisor? It is removed from this one.'|t:$node}">
      <input type="hidden" name="csrf" value="{$csrf_token}">
      <input type="hidden" name="node" value="{$node}">
      <input type="hidden" name="action" value="migrate">
      <select name="dest" class="form-select form-select-sm w-auto" aria-label="{'Destination'|t}">
{foreach $migration_targets as $key => $c}
        <option value="{$key}">{$c.label} ({$c.uri})</option>
{/foreach}
      </select>
      <div class="form-check mb-0"><input type="checkbox" class="form-check-input" id="copy_storage" name="copy_storage" value="1"> <label class="form-check-label small" for="copy_storage">{'copy the disks (no shared storage)'|t}</label></div>
      <div class="form-check mb-0"><input type="checkbox" class="form-check-input" id="force_migrate" name="force" value="1"> <label class="form-check-label small" for="force_migrate">{'ignore failed checks'|t}</label></div>
      <button type="submit" class="btn btn-outline-primary btn-sm">{'Migrate'|t}</button>
    </form>
    <div class="form-text">{'Before the migration the destination is checked: free memory, networks and bridges, storage pools for the disks, the processor and a machine of the same name.'|t}</div>
    <div class="form-text">{'A running machine moves live (it keeps running), a shut off one as its definition only. With copied disks the destination needs storage pools with the same paths; otherwise both hosts need the disks on shared storage.'|t}</div>
{else}
    <p class="small text-body-secondary mb-0">{'Add another hypervisor on the Connections page to migrate machines.'|t}</p>
{/if}
  </div>
</div>
{/if}

{if $active}
<script>
  // refresh screen preview without caching
  setInterval(function () {
    var img = document.getElementById('screenshot');
    if (img) img.src = img.src.replace(/&t=\d+$/, '') + '&t=' + Date.now();
  }, 5000);
</script>
{/if}
{include file="footer.tpl"}
