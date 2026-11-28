{include file="header.tpl"}
{if $selected}
<div class="card mb-3" id="restore">
  <div class="card-header">{'Restore %s from %s'|t:$selected.machine:($selected.created_at|date_format:'%Y-%m-%d %H:%M')}</div>
  <div class="card-body">
{if $can_restore}
    <form method="post" action="backups.php" class="row g-2 align-items-end">
      <input type="hidden" name="csrf" value="{$csrf_token}">
      <input type="hidden" name="action" value="restore">
      <input type="hidden" name="machine" value="{$selected.machine}">
      <input type="hidden" name="backup" value="{$selected.id}">
      <div class="col-md-4">
        <label class="form-label" for="name">{'New machine name'|t}</label>
        <input type="text" class="form-control" id="name" name="name" value="{$restore_name}" required pattern="[A-Za-z0-9][A-Za-z0-9._\-]{ldelim}0,63{rdelim}">
      </div>
      <div class="col-md-3">
        <label class="form-label" for="pool">{'Storage pool'|t}</label>
        <select class="form-select" id="pool" name="pool">
{foreach $pools as $p}
          <option value="{$p}">{$p}</option>
{/foreach}
        </select>
      </div>
      <div class="col-md-2">
        <div class="form-check mb-2"><input type="checkbox" class="form-check-input" id="start" name="start" value="1"> <label class="form-check-label" for="start">{'start'|t}</label></div>
      </div>
      <div class="col-md-3">
        <button type="submit" class="btn btn-primary w-100">{'Restore'|t}</button>
      </div>
    </form>
    <div class="form-text">{'The backup becomes a new machine with new MAC addresses; the original machine, if it still exists, is not changed. UEFI variables and TPM state are not part of the backup.'|t}</div>
{else}
    <p class="mb-0">{'You do not have permission for this action.'|t}</p>
{/if}
  </div>
</div>
{/if}

<div class="card mb-3">
  <div class="card-header">{'Backups'|t}</div>
{foreach $all_backups as $machine => $list}
  <div class="card-body pb-0">
    <h6 class="mb-1">{if isset($existing[$machine])}<a href="node.php?node={$machine|escape:'url'}#backups">{$machine}</a>{else}{$machine} <span class="badge text-bg-secondary">{'deleted machine'|t}</span>{/if}</h6>
  </div>
  <div class="table-responsive">
  <table class="table table-sm align-middle mb-2">
    <tbody>
{foreach $list as $b}
      <tr>
        <td class="text-nowrap">{$b.created_at|date_format:'%Y-%m-%d %H:%M'}{if $b.schedule} <span class="badge text-bg-secondary">{'scheduled'|t}</span>{/if}</td>
        <td class="text-nowrap">{$b.size|format_bytes}</td>
        <td><small>{include file="backup_consistency.tpl"}</small></td>
        <td><small>{foreach $b.disks as $d}{$d.target}{if !$d@last}, {/if}{/foreach}</small></td>
        <td class="text-end text-nowrap">
{if $can_restore}
          <a class="btn btn-outline-secondary btn-sm" href="backups.php?machine={$machine|escape:'url'}&amp;backup={$b.id|escape:'url'}#restore">{'Restore'|t}</a>
{/if}
{if $allow.admin}
          {call post_button url='backups.php' action='delete' label={'Delete'|t} class='btn-outline-danger btn-sm' extra=['machine'=>$machine, 'backup'=>$b.id] confirm={'Delete this backup?'|t}}
{/if}
        </td>
      </tr>
{/foreach}
    </tbody>
  </table>
  </div>
{foreachelse}
  <div class="card-body">{'No backups yet. Back up a machine on its page, in the Backups section.'|t}</div>
{/foreach}
  <div class="card-footer text-body-secondary small">
    {'Directory: %s'|t:$backup_root} - {'used %s'|t:($backup_total|format_bytes)}{if $backup_free !== null}, {'free %s'|t:($backup_free|format_bytes)}{/if}
  </div>
</div>
{include file="footer.tpl"}
