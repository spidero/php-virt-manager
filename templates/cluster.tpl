{include file="header.tpl"}
{function name=usage_bar pct=0 label=''}
<div class="progress vm-bar" role="progressbar" aria-label="{$label}" aria-valuenow="{$pct}" aria-valuemin="0" aria-valuemax="100">
  <div class="progress-bar{if $pct >= 90} bg-danger{elseif $pct >= 75} bg-warning{else} bg-success{/if}" style="width: {$pct}%"></div>
</div>
{/function}
<div class="row">
  <div class="col-4 mb-3">
    <div class="card text-center"><div class="card-body py-3">
      <div class="fs-2 fw-bold text-primary">{$totals.up} / {$totals.hosts}</div>
      <div class="text-body-secondary">{'hosts online'|t}</div>
    </div></div>
  </div>
  <div class="col-4 mb-3">
    <div class="card text-center"><div class="card-body py-3">
      <div class="fs-2 fw-bold text-success">{$totals.running} / {$totals.vms}</div>
      <div class="text-body-secondary">{'machines running'|t}</div>
    </div></div>
  </div>
  <div class="col-4 mb-3">
    <div class="card text-center"><div class="card-body py-3">
      <div class="fs-2 fw-bold text-secondary">{$totals.mem_pct} %</div>
      <div class="text-body-secondary">{'memory used'|t}</div>
    </div></div>
  </div>
</div>

<div class="row g-3 mb-3">
{foreach $hosts as $h}
  <div class="col-md-6 col-xl-4">
    <div class="card h-100{if !$h.up} border-danger{/if}">
      <div class="card-header d-flex justify-content-between align-items-center">
        <a href="index.php?conn={$h.key|escape:'url'}" class="fw-semibold text-decoration-none text-truncate" title="{$h.uri}">{$h.label}</a>
        <span>
          {if $h.readonly}<span class="badge text-bg-secondary">{'read-only'|t}</span>{/if}
          {if $h.up}<span class="badge text-bg-success">{'online'|t}</span>{else}<span class="badge text-bg-danger">{'offline'|t}</span>{/if}
        </span>
      </div>
{if $h.up}
      <div class="card-body small">
        <div class="d-flex justify-content-between"><span>{'Machines'|t}</span><span class="vm-num">{$h.vms_text}</span></div>
        <div class="d-flex justify-content-between mt-2"><span>CPU</span><span class="vm-num">{$h.cpu_text}</span></div>
{if isset($h.cpu_percent)}
        {call usage_bar pct=$h.cpu_percent label='CPU'}
{/if}
        <div class="d-flex justify-content-between mt-2"><span>{'Memory'|t}</span><span class="vm-num">{$h.mem_text}</span></div>
        {call usage_bar pct=$h.memory.percent label={'Memory'|t}}
        <div class="text-body-secondary mt-1">{$h.vm_mem_text}</div>
{if $h.pool_capacity > 0}
        <div class="d-flex justify-content-between mt-2"><span>{'Storage'|t}</span><span class="vm-num">{$h.pool_text}</span></div>
        {call usage_bar pct=$h.pool_pct label={'Storage'|t}}
{/if}
      </div>
{if $can.admin && !$h.readonly && count($hosts) > 1 && $h.vms}
      <div class="card-footer">
        <form method="get" action="cluster.php" class="d-flex flex-wrap gap-2 align-items-center">
          <input type="hidden" name="plan" value="{$h.key}">
          <div class="form-check mb-0 small"><input type="checkbox" class="form-check-input" id="stopped-{$h.key}" name="stopped" value="1"> <label class="form-check-label" for="stopped-{$h.key}">{'also shut off'|t}</label></div>
          <div class="form-check mb-0 small"><input type="checkbox" class="form-check-input" id="copy-{$h.key}" name="copy" value="1"> <label class="form-check-label" for="copy-{$h.key}">{'copy the disks'|t}</label></div>
          <button type="submit" class="btn btn-outline-warning btn-sm ms-auto">{'Evacuate...'|t}</button>
        </form>
      </div>
{/if}
{else}
      <div class="card-body small text-body-secondary">{$h.uri}</div>
{/if}
    </div>
  </div>
{/foreach}
</div>

{if $show_plan}
<div class="card mb-3 border-warning" id="plan">
  <div class="card-header">{'Evacuation of %s'|t:$plan_label}</div>
  <div class="card-body small">
    <p class="mb-2">{'Each machine goes to the host with the most free memory that passes the checks. Migrations run one after another as background tasks.'|t}</p>
{if !$plan}
    <p class="text-body-secondary mb-0">{'No machines to move.'|t}</p>
{/if}
  </div>
{if $plan}
  <div class="table-responsive">
  <table class="table table-sm align-middle mb-0">
    <thead class="small text-body-secondary"><tr><th>{'Name'|t}</th><th>{'State'|t}</th><th>{'Destination'|t}</th><th>{'Checks'|t}</th></tr></thead>
    <tbody>
{foreach $plan as $name => $row}
      <tr>
        <td class="fw-semibold">{$name}</td>
        <td>{if $row.active}{'running'|t}{else}{'shut off'|t}{/if}</td>
        <td>{if $row.pending}<span class="text-body-secondary">{'already being migrated'|t}</span>{elseif isset($row.dest)}{$conn_labels[$row.dest]}{else}<span class="text-danger">{'stays (no suitable host)'|t}</span>{/if}</td>
        <td class="small">
{foreach $row.problems as $p}
          <div class="text-{if $p.level == 'error'}danger{else}warning-emphasis{/if}">{$p.text}</div>
{foreachelse}
          <span class="text-success">{'OK'|t}</span>
{/foreach}
        </td>
      </tr>
{/foreach}
    </tbody>
  </table>
  </div>
{if $plan_writable}
  <div class="card-footer d-flex gap-2">
    <form method="post" action="cluster.php" class="m-0" data-confirm="{'Move the machines of %s to the other hypervisors?'|t:$plan_label}">
      <input type="hidden" name="csrf" value="{$csrf_token}">
      <input type="hidden" name="action" value="evacuate">
      <input type="hidden" name="conn" value="{$plan_key}">
{if $include_stopped}<input type="hidden" name="stopped" value="1">{/if}
{if $copy_storage}<input type="hidden" name="copy" value="1">{/if}
      <button type="submit" class="btn btn-warning btn-sm">{'Start the evacuation'|t}</button>
    </form>
    <a href="cluster.php" class="btn btn-outline-secondary btn-sm">{'Cancel'|t}</a>
  </div>
{/if}
{/if}
</div>
{/if}

<div class="card">
  <div class="card-header d-flex justify-content-between align-items-center">
    <span>{'Machines on all hypervisors'|t}{if $tag_filter} <span class="badge rounded-pill text-bg-primary">{$tag_filter}</span> <a href="cluster.php" class="small">{'all'|t}</a>{/if}</span>
    <small class="text-body-secondary">{count($cluster_vms)}</small>
  </div>
  <div class="table-responsive">
  <table class="table table-hover align-middle mb-0 vm-table">
    <thead class="small text-body-secondary">
      <tr><th>{'Name'|t}</th><th>{'Hypervisor'|t}</th><th>{'State'|t}</th><th>IP</th><th>{'Memory'|t}</th></tr>
    </thead>
    <tbody>
{foreach $cluster_vms as $vm}
      <tr>
        <td class="text-nowrap">
          <a href="node.php?node={$vm.name|escape:'url'}&amp;conn={$vm.conn|escape:'url'}" class="fw-semibold text-decoration-none">{$vm.name}</a>
          <div class="small text-body-secondary">{if $vm.title}{$vm.title} - {/if}{'%d vCPU'|t:$vm.vcpus}{foreach $vm.tags as $tag} <a href="cluster.php?tag={$tag|escape:'url'}" class="badge rounded-pill text-bg-light border text-decoration-none fw-normal">{$tag}</a>{/foreach}</div>
        </td>
        <td><a href="index.php?conn={$vm.conn|escape:'url'}" class="text-decoration-none">{$vm.conn_label}</a></td>
        <td><span class="badge rounded-pill text-bg-{$vm.color}">{$vm.label|t}</span></td>
        <td class="small text-nowrap">
{foreach $vm.addresses as $a}
          <div><span class="user-select-all font-monospace">{$a.addr}</span></div>
{foreachelse}
          <span class="text-body-secondary">-</span>
{/foreach}
        </td>
        <td class="small vm-num">{$vm.mem_text}</td>
      </tr>
{foreachelse}
      <tr><td colspan="5" class="text-body-secondary">{'No machines found'|t}</td></tr>
{/foreach}
    </tbody>
  </table>
  </div>
</div>
{include file="footer.tpl"}
