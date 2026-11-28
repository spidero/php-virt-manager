{* schedules of one kind on the machine page with the add form; $list, $kind (snapshot or backup) *}
{foreach $list as $s}
    <div class="d-flex flex-wrap align-items-center mb-1">
      <span class="me-2">{include file="schedule_text.tpl"}</span>
      {if !$s.enabled}<span class="badge text-bg-secondary me-2">{'paused'|t}</span>{/if}
      <small class="text-body-secondary me-2">{if $s.last_run}{'last: %s'|t:($s.last_run|date_format:'%Y-%m-%d %H:%M')} - {$s.last_status}{/if}</small>
{if $allow.admin}
      {call action_button action='schedule_toggle' label=($s.enabled)?{'Pause'|t}:{'Resume'|t} class='btn-outline-secondary btn-sm' extra=['schedule'=>$s.id]}
      {if $kind=='backup'}{assign var=confirm value={'Delete this schedule? Its backups are kept.'|t}}{else}{assign var=confirm value={'Delete this schedule? Its snapshots are kept.'|t}}{/if}
      {call action_button action='schedule_delete' label={'Delete'|t} class='btn-outline-danger btn-sm' extra=['schedule'=>$s.id] confirm=$confirm}
{/if}
    </div>
{/foreach}
{if $allow.admin}
    <form method="post" action="node.php" class="d-flex flex-wrap align-items-center gap-1 mt-2">
      <input type="hidden" name="csrf" value="{$csrf_token}">
      <input type="hidden" name="node" value="{$node}">
      <input type="hidden" name="action" value="schedule_add">
      <input type="hidden" name="kind" value="{$kind}">
      <select name="frequency" class="form-select form-select-sm w-auto" aria-label="{'Frequency'|t}">
        <option value="daily">{'daily'|t}</option><option value="hourly">{'hourly'|t}</option><option value="weekly">{'weekly'|t}</option>
      </select>
      <select name="weekday" class="form-select form-select-sm w-auto" aria-label="{'Weekday'|t}">
{foreach $weekdays as $i => $day}
        <option value="{$i}"{if $i==0} selected{/if}>{$day|t}</option>
{/foreach}
      </select>
      <select name="hour" class="form-select form-select-sm w-auto" aria-label="{'Hour'|t}">
{for $h=0 to 23}
        <option value="{$h}"{if $h==2} selected{/if}>{$h|string_format:'%02d'}:00</option>
{/for}
      </select>
      <label class="small ms-1" for="keep-{$kind}">{'keep'|t}</label>
      <input type="number" id="keep-{$kind}" name="keep" value="7" min="1" max="100" class="form-control form-control-sm" style="width: 5rem">
      <button type="submit" class="btn btn-outline-primary btn-sm">{'Add schedule'|t}</button>
    </form>
    <div class="form-text">{if $kind=='backup'}{'Hour and weekday are ignored where they do not apply. Only the automatic backups of a schedule are removed by its retention.'|t}{else}{'Hour and weekday are ignored where they do not apply. Only the automatic snapshots of a schedule are removed by its retention.'|t}{/if}</div>
{/if}
