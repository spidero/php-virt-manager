// php-virt-manager: live machine states and charts, polling stats.php every 5 s;
// chart history ranges from history.php
(function () {
  'use strict';

  var INTERVAL = 5000;
  var POINTS = 60; // 5 minutes of samples
  var body = document.body;
  var node = body.getAttribute('data-node') || '';
  var initialState = body.getAttribute('data-state');
  var prev = null;
  var series = {};

  function css(name, fallback) {
    var v = getComputedStyle(document.documentElement).getPropertyValue(name).trim();
    return v || fallback;
  }

  // state dots of the starred machines in the menu and the state tiles
  function updateStates(domains) {
    var counts = {};
    domains.forEach(function (d) {
      counts[d.state] = (counts[d.state] || 0) + 1;
      var dot = document.querySelector('[data-domain-dot="' + CSS.escape(d.name) + '"]');
      if (dot) {
        dot.className = 'text-' + d.color;
        dot.title = d.label;
      }
    });
    document.querySelectorAll('[data-count-state]').forEach(function (el) {
      el.textContent = counts[el.getAttribute('data-count-state')] || 0;
    });
  }

  // live samples: key => [{t, v}], the last LIVE_SECONDS up to liveTo (server time)
  var LIVE_SECONDS = POINTS * INTERVAL / 1000;
  var liveTo = 0;
  function push(key, value, time) {
    var s = series[key] || (series[key] = []);
    s.push({ t: time, v: value });
    while (s.length && s[0].t < time - LIVE_SECONDS) s.shift();
    liveTo = Math.max(liveTo, time);
  }

  // selected range of the chart card ([data-range-switch]): 'live' or a history range
  // loaded from history.php into history = {from, to, step, series: key => [{t, v}]}
  var range = 'live';
  var history = null;

  function format(value, unit) {
    if (unit === '%') return value.toFixed(1) + ' %';
    if (unit === 'MB') return Math.round(value) + ' MB';
    if (unit === 'GB') return value.toFixed(1) + ' GB';
    return (value < 10 ? value.toFixed(2) : value.toFixed(1)) + ' MB/s';
  }

  function formatTime(t, withDate) {
    var options = { hour: '2-digit', minute: '2-digit' };
    if (withDate) { options.day = '2-digit'; options.month = '2-digit'; }
    return new Date(t * 1000).toLocaleString(document.documentElement.lang || undefined, options);
  }

  // point of a series nearest to time t, at most maxGap seconds away
  function nearest(s, t, maxGap) {
    var best = null;
    s.forEach(function (p) {
      if (Math.abs(p.t - t) <= maxGap && (!best || Math.abs(p.t - t) < Math.abs(best.t - t))) best = p;
    });
    return best;
  }

  // line chart of one or more series on a canvas, live or history, with the values
  // under the mouse pointer in the legend
  function draw(canvas) {
    var keys = canvas.getAttribute('data-series').split(',');
    var labels = canvas.getAttribute('data-labels').split(',');
    var unit = canvas.getAttribute('data-unit');
    var colors = [css('--bs-primary', '#0d6efd'), css('--bs-danger', '#dc3545')];
    var ratio = window.devicePixelRatio || 1;
    var w = canvas.clientWidth, h = canvas.clientHeight;
    canvas.width = w * ratio;
    canvas.height = h * ratio;
    var ctx = canvas.getContext('2d');
    ctx.scale(ratio, ratio);
    ctx.clearRect(0, 0, w, h);

    var live = range === 'live';
    var data = live ? series : (history ? history.series : {});
    var to = live ? liveTo : (history ? history.to : 0);
    var from = live ? to - LIVE_SECONDS : (history ? history.from : 0);
    // points further apart are not joined (machine stopped, missed samples)
    var gap = live ? INTERVAL / 1000 * 3 : (history ? history.step * 2.5 : 0);
    var get = function (k) { return data[k] || []; };

    // fixed scale (data-max, e.g. host memory) or the highest value plus a margin
    var fixed = parseFloat(canvas.getAttribute('data-max') || '0');
    var max = unit === '%' ? 100 : 0;
    keys.forEach(function (k) {
      get(k).concat(get(k + '_max')).forEach(function (p) { if (p.v !== null) max = Math.max(max, p.v); });
    });
    if (max === 0) max = 1;
    max = fixed > 0 ? fixed : max * (unit === '%' ? 1 : 1.15);

    var top = 18, bottom = h - (live ? 4 : 16), left = 4, right = w - 4;
    var xOf = function (t) { return left + (t - from) / Math.max(1, to - from) * (right - left); };
    ctx.strokeStyle = css('--bs-border-color', '#dee2e6');
    ctx.lineWidth = 1;
    [0, 0.5, 1].forEach(function (f) {
      var y = Math.round(top + (bottom - top) * f) + 0.5;
      ctx.beginPath(); ctx.moveTo(left, y); ctx.lineTo(right, y); ctx.stroke();
    });

    var line = function (s, color, width, alpha) {
      ctx.strokeStyle = color;
      ctx.lineWidth = width;
      ctx.globalAlpha = alpha;
      ctx.beginPath();
      var prevT = null;
      s.forEach(function (p) {
        if (p.v === null || p.t < from - gap) { prevT = null; return; }
        var x = xOf(p.t), y = bottom - (Math.min(p.v, max) / max) * (bottom - top);
        if (prevT === null || p.t - prevT > gap) {
          ctx.moveTo(x, y);
          // a single point would be invisible
          ctx.lineTo(x + 0.5, y);
        }
        else ctx.lineTo(x, y);
        prevT = p.t;
      });
      ctx.stroke();
      ctx.globalAlpha = 1;
    };

    ctx.font = '11px system-ui, sans-serif';
    var hover = canvas.hoverX !== undefined ? from + (canvas.hoverX - left) / (right - left) * (to - from) : null;
    var legendX = left, empty = true;
    keys.forEach(function (k, i) {
      var s = get(k), color = colors[i % colors.length];
      if (s.length) empty = false;
      // hourly history: the hourly maximum as a faint line above the average
      if (get(k + '_max').length) line(get(k + '_max'), color, 1, 0.35);
      line(s, color, 2, 1);
      var p = hover !== null ? nearest(s, hover, gap) : s[s.length - 1];
      var text = labels[i] + ': ' + (p && p.v !== null ? format(p.v, unit) : '-');
      var pMax = hover !== null && p ? nearest(get(k + '_max'), p.t, 1) : null;
      if (pMax && pMax.v !== null) text += ' (max ' + format(pMax.v, unit) + ')';
      ctx.fillStyle = color;
      ctx.fillText(text, legendX, 12);
      legendX += ctx.measureText(text).width + 14;
    });

    ctx.fillStyle = css('--bs-secondary-color', '#6c757d');
    var corner = format(max, unit);
    if (hover !== null) {
      corner = formatTime(hover, !live && to - from > 86400);
      ctx.strokeStyle = css('--bs-secondary-color', '#6c757d');
      ctx.lineWidth = 1;
      ctx.beginPath(); ctx.moveTo(canvas.hoverX + 0.5, top); ctx.lineTo(canvas.hoverX + 0.5, bottom); ctx.stroke();
    }
    ctx.fillText(corner, right - ctx.measureText(corner).width, 12);

    if (!live) {
      // time axis: start, middle and end of the range
      var withDate = to - from > 86400;
      [[from, 'left'], [(from + to) / 2, 'center'], [to, 'right']].forEach(function (a) {
        ctx.textAlign = a[1];
        ctx.fillText(formatTime(a[0], withDate), a[1] === 'left' ? left : (a[1] === 'right' ? right : (left + right) / 2), h - 3);
      });
      ctx.textAlign = 'left';
      if (empty && history) {
        var note = (document.querySelector('[data-range-switch]') || canvas).getAttribute('data-empty-text') || '';
        ctx.fillText(note, (left + right - ctx.measureText(note).width) / 2, (top + bottom) / 2 + 4);
      }
    }
  }

  function drawAll() {
    document.querySelectorAll('canvas[data-series]').forEach(draw);
  }

  function updateCharts(sample, time) {
    if (prev) {
      var dt = time - prev.time;
      if (dt > 0) {
        var d = function (k) { return Math.max(0, sample[k] - prev.sample[k]) / dt; };
        push('cpu', Math.min(100, d('cpu_ns') / 1e9 / sample.vcpus * 100), time);
        push('mem', sample.mem_rss / 1024, time);
        push('disk_rd', d('disk_rd') / 1048576, time);
        push('disk_wr', d('disk_wr') / 1048576, time);
        push('net_rx', d('net_rx') / 1048576, time);
        push('net_tx', d('net_tx') / 1048576, time);
      }
    }
    prev = { sample: sample, time: time };
    if (range === 'live') drawAll();
  }

  // history.php fields => canvas series of the machine page (node) or the hypervisor page (host)
  var HISTORY_KEYS = {
    node: { cpu: ['cpu', 1], mem_mb: ['mem', 1], disk_rd: ['disk_rd', 1], disk_wr: ['disk_wr', 1], net_rx: ['net_rx', 1], net_tx: ['net_tx', 1] },
    host: { cpu: ['host_cpu', 1], mem_mb: ['host_mem', 1 / 1024] }
  };
  var historyTimer = null;
  function loadHistory() {
    var target = node ? 'node' : 'host';
    var wanted = range;
    var url = 'history.php?range=' + encodeURIComponent(range) + (node ? '&node=' + encodeURIComponent(node) : '&host=1');
    fetch(url, { credentials: 'same-origin', cache: 'no-store' })
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(function (data) {
        if (!data || wanted !== range) return;
        var out = {};
        data.points.forEach(function (p) {
          Object.keys(HISTORY_KEYS[target]).forEach(function (field) {
            var m = HISTORY_KEYS[target][field];
            [['', field], ['_max', field + '_max']].forEach(function (v) {
              if (!(v[1] in p)) return;
              var key = m[0] + v[0];
              (out[key] || (out[key] = [])).push({ t: p.t, v: p[v[1]] === null ? null : p[v[1]] * m[1] });
            });
          });
        });
        history = { from: data.from, to: data.to, step: data.step, series: out };
        drawAll();
      })
      .catch(function () {});
  }

  document.querySelectorAll('[data-range-switch]').forEach(function (group) {
    var note = group.parentNode.querySelector('[data-range-note]');
    var select = function (button) {
      group.querySelectorAll('[data-range]').forEach(function (b) {
        b.classList.toggle('active', b === button);
        b.setAttribute('aria-pressed', b === button ? 'true' : 'false');
      });
      range = button.getAttribute('data-range');
      history = null;
      clearInterval(historyTimer);
      if (note) note.textContent = '(' + note.getAttribute(range === 'live' ? 'data-live-note' : 'data-history-note') + ')';
      if (range !== 'live') {
        loadHistory();
        historyTimer = setInterval(function () { if (!document.hidden) loadHistory(); }, 60000);
      }
      drawAll();
    };
    group.querySelectorAll('[data-range]').forEach(function (b) {
      b.addEventListener('click', function () { select(b); });
    });
    // a stopped machine has no live view: start with the last 24 hours
    select(group.querySelector('[data-range="live"]') || group.querySelector('[data-range="24h"]'));
  });

  // values under the mouse pointer
  document.querySelectorAll('canvas[data-series]').forEach(function (canvas) {
    canvas.addEventListener('mousemove', function (e) {
      canvas.hoverX = e.clientX - canvas.getBoundingClientRect().left;
      draw(canvas);
    });
    canvas.addEventListener('mouseleave', function () {
      delete canvas.hoverX;
      draw(canvas);
    });
  });

  // machine table of the hypervisor page ([data-vm] rows): CPU % from two samples, memory
  var vmPrev = {};
  function fmtBytes(kib) {
    var units = ['KB', 'MB', 'GB', 'TB'], v = kib, i = 0;
    while (v >= 1024 && i < units.length - 1) { v /= 1024; i++; }
    return (Math.round(v * 10) / 10) + ' ' + units[i];
  }
  function setBar(cell, pct) {
    var bar = cell && cell.querySelector('.progress-bar');
    if (!bar) return;
    pct = Math.max(0, Math.min(100, pct));
    bar.style.width = pct + '%';
    bar.parentNode.setAttribute('aria-valuenow', Math.round(pct));
    bar.classList.toggle('bg-danger', pct >= 90);
    bar.classList.toggle('bg-warning', pct >= 75 && pct < 90);
    bar.classList.toggle('bg-success', pct < 75);
  }
  function updateVmTable(vms, domains, time) {
    var states = {};
    domains.forEach(function (d) { states[d.name] = d; });
    document.querySelectorAll('[data-vm]').forEach(function (row) {
      var name = row.getAttribute('data-vm');
      var d = states[name], c = vms[name];
      // state changed (started, stopped): reload for IPs, bars and links
      if (!d || String(d.state) !== row.getAttribute('data-vm-state')) {
        window.location.reload();
        return;
      }
      if (!c || [1, 2, 3].indexOf(c.state) < 0) return;
      var cpuText = row.querySelector('[data-vm-cpu-text]');
      var prevSample = vmPrev[name];
      if (cpuText && prevSample && time > prevSample.time) {
        var cpu = Math.min(100, Math.max(0, c.cpu_ns - prevSample.c.cpu_ns) / 1e9 / (time - prevSample.time) / c.vcpus * 100);
        cpuText.textContent = cpu.toFixed(1) + ' %';
        setBar(cpuText.parentNode, cpu);
      }
      vmPrev[name] = { c: c, time: time };
      var memText = row.querySelector('[data-vm-mem-text]');
      if (memText && memText.parentNode.querySelector('.progress-bar')) {
        var guest = c.mem_avail > 0 && c.mem_usable > 0;
        var used = guest ? Math.max(0, c.mem_avail - c.mem_usable) : Math.min(c.mem_rss, c.mem_total);
        var total = guest ? c.mem_avail : c.mem_total;
        if (total > 0) {
          memText.textContent = memText.getAttribute('data-of').replace('%1', fmtBytes(used)).replace('%2', fmtBytes(total));
          setBar(memText.parentNode, used / total * 100);
        }
      }
    });
  }

  function poll() {
    if (document.hidden) return;
    var params = [];
    if (node) params.push('node=' + encodeURIComponent(node));
    if (document.querySelector('[data-vm]')) params.push('all=1');
    if (document.querySelector('canvas[data-series^="host_"]')) params.push('host=1');
    var url = 'stats.php' + (params.length ? '?' + params.join('&') : '');
    fetch(url, { credentials: 'same-origin', cache: 'no-store' })
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(function (data) {
        if (!data) return;
        updateStates(data.domains);
        if (data.vms) updateVmTable(data.vms, data.domains, data.time);
        if (data.host) {
          if (data.host.cpu !== null) push('host_cpu', data.host.cpu, data.time);
          push('host_mem', data.host.mem_used / 1073741824, data.time);
          document.querySelectorAll('canvas[data-series^="host_"]').forEach(function (c) {
            if (c.getAttribute('data-series') === 'host_mem') c.setAttribute('data-max', data.host.mem_total / 1073741824);
            if (range === 'live') draw(c);
          });
        }
        if (node) {
          var current = data.domains.filter(function (d) { return d.name === node; })[0];
          // state changed elsewhere (or the machine is gone): reload for the right buttons
          if (!current || String(current.state) !== initialState) {
            window.location.reload();
            return;
          }
          if (data.node) updateCharts(data.node, data.time);
        }
      })
      .catch(function () {});
  }

  // progress bars of background jobs ([data-job]); the page reloads when one finishes
  function pollJobs() {
    var bars = document.querySelectorAll('[data-job]');
    if (!bars.length || document.hidden) return;
    var ids = Array.prototype.map.call(bars, function (el) { return el.getAttribute('data-job'); });
    fetch('jobs.php?ids=' + ids.join(','), { credentials: 'same-origin', cache: 'no-store' })
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(function (states) {
        if (!states) return;
        var finished = false;
        bars.forEach(function (el) {
          var id = el.getAttribute('data-job');
          var job = states[id];
          if (!job || job.status === 'done' || job.status === 'failed') {
            finished = true;
            return;
          }
          var bar = el.firstElementChild;
          var known = job.progress !== null;
          bar.style.width = (known ? job.progress : 100) + '%';
          // queued: translated label from the template (data-queued-text)
          bar.textContent = known ? job.progress + '%' : (job.status === 'queued' ? el.getAttribute('data-queued-text') : '');
          bar.classList.toggle('bg-secondary', job.status === 'queued');
          var msg = document.querySelector('[data-job-message="' + id + '"]');
          if (msg) msg.textContent = job.message;
        });
        if (finished) window.location.reload();
      })
      .catch(function () {});
  }

  // theme toggle in the menu: automatic (system) -> light -> dark; stored in the browser
  var THEMES = ['auto', 'light', 'dark'];
  var systemDark = window.matchMedia('(prefers-color-scheme: dark)');
  function themeMode() {
    var mode = null;
    try { mode = localStorage.getItem('pvm-theme'); } catch (e) {}
    return mode === 'light' || mode === 'dark' ? mode : 'auto';
  }
  function applyTheme() {
    var mode = themeMode();
    document.documentElement.setAttribute('data-bs-theme', mode === 'auto' ? (systemDark.matches ? 'dark' : 'light') : mode);
    document.querySelectorAll('[data-theme-toggle]').forEach(function (btn) {
      var label = btn.getAttribute('data-label-' + mode);
      btn.setAttribute('title', label);
      btn.setAttribute('aria-label', label);
      btn.querySelectorAll('[data-theme-icon]').forEach(function (icon) {
        icon.classList.toggle('d-none', icon.getAttribute('data-theme-icon') !== mode);
      });
    });
    // charts read their colors from the theme
    drawAll();
  }
  document.querySelectorAll('[data-theme-toggle]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var next = THEMES[(THEMES.indexOf(themeMode()) + 1) % THEMES.length];
      try {
        if (next === 'auto') localStorage.removeItem('pvm-theme');
        else localStorage.setItem('pvm-theme', next);
      } catch (e) {}
      applyTheme();
    });
  });
  if (systemDark.addEventListener) systemDark.addEventListener('change', applyTheme);
  applyTheme();

  // new machine wizard: an operating system profile fills in the recommended values
  document.querySelectorAll('[data-os-profile]').forEach(function (select) {
    select.addEventListener('change', function () {
      var o = select.options[select.selectedIndex];
      var set = function (id, value) { var el = document.getElementById(id); if (el && value !== null) el.value = value; };
      set('memory', o.getAttribute('data-memory'));
      set('disk', o.getAttribute('data-disk'));
      set('vcpus', o.getAttribute('data-vcpus'));
      set('firmware', o.getAttribute('data-firmware'));
      var tpm = document.getElementById('tpm');
      if (tpm) tpm.checked = o.getAttribute('data-tpm') === '1';
    });
  });

  // import form: only the field of the chosen source is shown
  var importSources = document.querySelectorAll('input[name="source"]');
  if (document.querySelector('[data-import-source]')) {
    var showSource = function () {
      var checked = document.querySelector('input[name="source"]:checked');
      document.querySelectorAll('[data-import-source]').forEach(function (el) {
        el.classList.toggle('d-none', !checked || el.getAttribute('data-import-source') !== checked.value);
      });
    };
    importSources.forEach(function (radio) { radio.addEventListener('change', showSource); });
    showSource();
  }

  // new user form: LDAP accounts have no password in the panel
  document.querySelectorAll('[data-toggle-password]').forEach(function (select) {
    var password = select.form && select.form.querySelector('input[name="password"]');
    if (!password) return;
    function update() {
      var ldap = select.value === 'ldap';
      password.disabled = ldap;
      password.required = !ldap;
      if (ldap) password.value = '';
    }
    select.addEventListener('change', update);
    update();
  });

  poll();
  setInterval(poll, INTERVAL);
  pollJobs();
  setInterval(pollJobs, 2000);
  window.addEventListener('resize', drawAll);
})();
