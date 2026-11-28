{include file="header.tpl"}
<div class="card mb-3">
  <div class="card-header">{'Import a machine'|t}</div>
  <div class="card-body">
    <p class="text-body-secondary small">{'From VMware, VirtualBox, Hyper-V or another KVM host: an OVA/OVF export or a disk image (VMDK, VHDX, VHD, VDI, qcow2, raw). Disks are converted to qcow2 in the storage pool; an OVA also gives the memory, vCPUs and firmware.'|t}</p>
{if $errors}
    <div class="alert alert-danger">{foreach $errors as $e}{$e}<br>{/foreach}</div>
{/if}
    <form method="post" action="import.php" enctype="multipart/form-data">
      <input type="hidden" name="csrf" value="{$csrf_token}">
      <div class="mb-3">
        <div class="form-check form-check-inline">
          <input class="form-check-input" type="radio" name="source" id="source-upload" value="upload"{if $form.source=='upload'} checked{/if}>
          <label class="form-check-label" for="source-upload">{'Upload a file'|t}</label>
        </div>
        <div class="form-check form-check-inline">
          <input class="form-check-input" type="radio" name="source" id="source-url" value="url"{if $form.source=='url'} checked{/if}>
          <label class="form-check-label" for="source-url">{'Download from a URL'|t}</label>
        </div>
        <div class="form-check form-check-inline">
          <input class="form-check-input" type="radio" name="source" id="source-volume" value="volume"{if $form.source=='volume'} checked{/if}>
          <label class="form-check-label" for="source-volume">{'File in a storage pool'|t}</label>
        </div>
      </div>
      <div class="row">
        <div class="col-md-12 mb-3" data-import-source="upload">
          <label class="form-label" for="file">{'File'|t} <small class="text-body-secondary">({'upload limit %s'|t:$upload_limit})</small></label>
          <input type="file" class="form-control" id="file" name="file" accept=".ova,.ovf,.vmdk,.vhdx,.vhd,.vdi,.qcow2,.img,.raw">
        </div>
        <div class="col-md-12 mb-3" data-import-source="url">
          <label class="form-label" for="url">URL</label>
          <input type="url" class="form-control" id="url" name="url" value="{$form.url}" placeholder="https://example.com/appliance.ova">
        </div>
        <div class="col-md-12 mb-3" data-import-source="volume">
          <label class="form-label" for="volume">{'File in a storage pool'|t}</label>
          <select class="form-select" id="volume" name="volume">
            <option value="">-</option>
{foreach $volumes as $key => $label}
            <option value="{$key}"{if $form.volume==$key} selected{/if}>{$label}</option>
{/foreach}
          </select>
          <div class="form-text">{'For large files: copy them into a pool directory (e.g. with scp) and refresh the pool on the Storage page. The file itself is kept.'|t}</div>
        </div>
        <div class="col-md-6 mb-3">
          <label class="form-label" for="name">{'Name'|t}</label>
          <input type="text" class="form-control" id="name" name="name" value="{$form.name}" required pattern="[A-Za-z0-9][A-Za-z0-9._\-]{ldelim}0,63{rdelim}">
        </div>
        <div class="col-md-6 mb-3">
          <label class="form-label" for="pool">{'Disk storage pool'|t}</label>
          <select class="form-select" id="pool" name="pool">
{foreach $pools as $name => $free}
            <option value="{$name}"{if $form.pool==$name} selected{/if}>{$name} ({$free})</option>
{/foreach}
          </select>
        </div>
        <div class="col-md-3 mb-3">
          <label class="form-label" for="memory">{'Memory (MB)'|t}</label>
          <input type="number" class="form-control" id="memory" name="memory" value="{if $form.memory}{$form.memory}{/if}" min="256" step="256" placeholder="{'from OVF or 2048'|t}">
        </div>
        <div class="col-md-3 mb-3">
          <label class="form-label" for="vcpus">{'vCPUs'|t}</label>
          <input type="number" class="form-control" id="vcpus" name="vcpus" value="{if $form.vcpus}{$form.vcpus}{/if}" min="1" placeholder="{'from OVF or 2'|t}">
        </div>
        <div class="col-md-3 mb-3">
          <label class="form-label" for="firmware">{'Firmware'|t}</label>
          <select class="form-select" id="firmware" name="firmware">
            <option value="">{'from OVF or BIOS'|t}</option>
            <option value="bios"{if $form.firmware=='bios'} selected{/if}>BIOS</option>
            <option value="efi"{if $form.firmware=='efi'} selected{/if}>UEFI</option>
          </select>
        </div>
        <div class="col-md-3 mb-3">
          <label class="form-label" for="os">{'Operating system'|t}</label>
          <select class="form-select" id="os" name="os">
            <option value="">{'from OVF or Linux'|t}</option>
            <option value="linux"{if $form.os=='linux'} selected{/if}>{'Linux / other'|t}</option>
            <option value="windows"{if $form.os=='windows'} selected{/if}>Windows</option>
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
      </div>
      <div class="form-text mb-3">{'Windows gets SATA disks and an e1000e network card, which work without virtio drivers; install the virtio drivers later and switch to virtio for better performance.'|t}</div>
      <div class="form-check mb-3">
        <input type="checkbox" class="form-check-input" id="start" name="start" value="1"{if $form.start} checked{/if}>
        <label class="form-check-label" for="start">{'Start after import'|t}</label>
      </div>
      <button type="submit" class="btn btn-primary">{'Import'|t}</button>
    </form>
  </div>
</div>
{include file="footer.tpl"}
