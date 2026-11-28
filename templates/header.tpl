{* POST form with a single button; $extra adds hidden fields, $confirm asks first *}
{function name=post_button url='' action='' label='' class='btn-outline-secondary btn-sm' confirm='' extra=[]}
<form method="post" action="{$url}" class="d-inline-block me-1 mb-1"{if $confirm} data-confirm="{$confirm}"{/if}>
  <input type="hidden" name="csrf" value="{$csrf_token}">
  <input type="hidden" name="action" value="{$action}">
{foreach $extra as $k => $v}
  <input type="hidden" name="{$k}" value="{$v}">
{/foreach}
  <button type="submit" class="btn {$class}">{$label}</button>
</form>
{/function}
<!doctype html>
<html lang="{$lang}" data-pvm-theme="{$ui_theme|default:'classic'}">
  <head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, shrink-to-fit=no">

    <!-- Bootstrap CSS, copied from vendor/ by composer (see composer.json scripts) -->
    <link rel="stylesheet" href="assets/css/bootstrap.min.css">
    <!-- looks chosen in the profile (data-pvm-theme) -->
    <link rel="stylesheet" href="assets/themes.css">
    <script>
      // theme chosen with the menu toggle (light/dark), otherwise the system preference;
      // set before the page renders so it does not flash
      (function () {
        var mode = null;
        try { mode = localStorage.getItem('pvm-theme'); } catch (e) {}
        document.documentElement.setAttribute('data-bs-theme', mode === 'light' || mode === 'dark' ? mode
          : (window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light'));
      })();
    </script>
    <style>
      /* machine table on the hypervisor page: thin usage bars, aligned digits */
      .vm-table td { padding-top: .6rem; padding-bottom: .6rem; }
      .vm-table .vm-usage { min-width: 9rem; width: 17%; }
      .vm-table .vm-num { font-variant-numeric: tabular-nums; white-space: nowrap; margin-bottom: .2rem; }
      .vm-bar { height: 5px; }
      /* title and tags under the name may wrap, so the usage columns stay visible */
      .vm-table .vm-sub { padding-left: 1.3rem; white-space: normal; min-width: 12rem; }
      .star-btn:hover { color: var(--bs-warning) !important; }
      .vm-bar .progress-bar { transition: width .6s ease; }
      /* let the content column shrink (long table cells must not push it below the menu) */
      .row > .col { min-width: 0; }
      /* tables placed directly in cards: align cell padding with the card body */
      .card > .table > :not(caption) > * > :first-child,
      .card > .table-responsive > .table > :not(caption) > * > :first-child { padding-left: 1rem; }
      .card > .table > :not(caption) > * > :last-child,
      .card > .table-responsive > .table > :not(caption) > * > :last-child { padding-right: 1rem; }
    </style>

    <title>PHP virt-manager</title>
  </head>
  <body{if isset($node) && isset($state)} data-node="{$node}" data-state="{$state.id}"{/if}>
  <br>
<div class="container">
  <div class="row">
{if $logged_user}
    <div class="col-12 col-lg-3">
    {include file="menu.tpl"}
    </div>
{/if}
    <div class="col">
{if $flash}
    <div class="alert alert-{$flash.type}" role="alert">{$flash.message}</div>
{/if}
{if $cron_warning|default:false}
    <div class="alert alert-warning" role="alert">
      <b>{'Background tasks are not being processed.'|t}</b>
      {if $cron_last_run}{'bin/cron.php last ran at %s.'|t:($cron_last_run|date_format:'%Y-%m-%d %H:%M')}{else}{'bin/cron.php has never run.'|t}{/if}
      {'It is started by the systemd timer (deploy/install.sh) or in the Docker image; on the development server run:'|t}
      <code class="d-block mt-1">php -d extension=libvirt-php bin/cron.php --loop</code>
    </div>
{/if}
