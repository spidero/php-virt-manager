{include file="header.tpl"}
<div class="card mb-3">
  <div class="card-header">{'Notifications'|t}</div>
  <div class="table-responsive">
  <table class="table table-sm align-middle mb-0">
    <thead><tr><th>{'Channel'|t}</th><th>{'Address'|t}</th><th>{'Events'|t}</th><th>{'Last message'|t}</th><th></th></tr></thead>
    <tbody>
{foreach $channels as $c}
      <tr>
        <td class="text-nowrap">{$types[$c.type]|default:$c.type}{if !$c.enabled} <span class="badge text-bg-secondary">{'paused'|t}</span>{/if}</td>
        <td class="text-break small font-monospace">{$c.target}</td>
        <td class="small">{foreach $c.events as $e}{$events[$e]|default:$e|t}{if !$e@last}<br>{/if}{/foreach}</td>
        <td class="small">{if $c.last_sent}{$c.last_sent|date_format:'%Y-%m-%d %H:%M'}<br><span class="{if $c.last_status=='ok'}text-success{else}text-danger{/if}">{$c.last_status}</span>{else}-{/if}</td>
        <td class="text-end text-nowrap">
          {call post_button url='notifications.php' action='test' label={'Test'|t} class='btn-outline-primary btn-sm' extra=['id'=>$c.id]}
          {call post_button url='notifications.php' action='toggle' label=($c.enabled)?{'Pause'|t}:{'Resume'|t} extra=['id'=>$c.id]}
          {call post_button url='notifications.php' action='delete' label={'Delete'|t} class='btn-outline-danger btn-sm' extra=['id'=>$c.id] confirm={'Delete this channel?'|t}}
        </td>
      </tr>
{foreachelse}
      <tr><td colspan="5">{'No channels yet.'|t}</td></tr>
{/foreach}
    </tbody>
  </table>
  </div>
</div>

<div class="card mb-3">
  <div class="card-header">{'New channel'|t}</div>
  <div class="card-body">
    <form method="post" action="notifications.php">
      <input type="hidden" name="csrf" value="{$csrf_token}">
      <input type="hidden" name="action" value="add">
      <div class="row g-2">
        <div class="col-md-4">
          <label class="form-label" for="type">{'Type'|t}</label>
          <select class="form-select" id="type" name="type">
{foreach $types as $key => $label}
            <option value="{$key}"{if $key=='email' && !$smtp_ready} disabled{/if}>{$label}{if $key=='email' && !$smtp_ready} ({'needs $smtp_host in config.php'|t}){/if}</option>
{/foreach}
          </select>
        </div>
        <div class="col-md-8">
          <label class="form-label" for="target">{'Webhook URL or e-mail addresses'|t}</label>
          <input type="text" class="form-control" id="target" name="target" required placeholder="https://ntfy.sh/my-topic">
        </div>
        <div class="col-12">
          <div class="form-label mt-2">{'Events'|t}</div>
{foreach $events as $key => $label}
          <div class="form-check">
            <input class="form-check-input" type="checkbox" name="events[]" id="ev-{$key}" value="{$key}" checked>
            <label class="form-check-label" for="ev-{$key}">{$label|t}</label>
          </div>
{/foreach}
        </div>
      </div>
      <button type="submit" class="btn btn-primary mt-3">{'Add channel'|t}</button>
    </form>
    <div class="form-text mt-3">
      {'ntfy: the topic URL, e.g. https://ntfy.sh/my-topic. Slack, Mattermost, Discord: an incoming webhook URL. Microsoft Teams: the URL of a "Post to a channel when a webhook request is received" workflow. JSON: any URL, receives {"event", "title", "message", "host", "time"}. E-mail: addresses separated by commas.'|t}
      {'Machine crashes and free space (below %s %%) are checked every minute; each problem is reported once, and again after it was fixed and comes back.'|t:$space_percent}
    </div>
  </div>
</div>
{include file="footer.tpl"}
