/* MinIo Provisioning - client area */
(function () {
  'use strict';
  var root = document.getElementById('mzp-root');
  if (!root || !root.dataset.ajax) { return; }

  /* "Not ready" screens (pending / provisioning / ...): only the status poller runs. */
  if (root.dataset.ready === '0') {
    if (root.dataset.state !== 'provisioning') { return; }
    var label = document.getElementById('mzp-wait-check'), tries = 0;
    var poll = function () {
      tries++;
      var fd = new FormData();
      fd.append('action', 'ready'); fd.append('csrf', root.dataset.csrf); fd.append('serviceid', root.dataset.service);
      fetch(root.dataset.ajax, { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } })
        .then(function (r) { return r.json(); })
        .then(function (j) {
          if (j && j.success && j.ready) {
            if (label) { label.textContent = 'Your storage is ready, opening dashboard\u2026'; }
            root.classList.add('is-ready');
            setTimeout(function () { window.location.reload(); }, 900);
            return;
          }
          if (label) { label.textContent = 'Last checked ' + new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', second: '2-digit' }) + ' \u00b7 checking again automatically'; }
          if (tries < 40) { setTimeout(poll, 15000); }
        })
        .catch(function () { if (tries < 40) { setTimeout(poll, 20000); } });
    };
    setTimeout(poll, 4000);
    return;
  }

  var AJAX = root.dataset.ajax, CSRF = root.dataset.csrf, SID = root.dataset.service;
  var ACTIVE = root.dataset.status === 'Active';
  var pwCache = null;

  // Move modals + toast to <body> (escape transformed parents); keep .mzp scope for CSS vars.
  var portal = document.createElement('div');
  portal.className = 'mzp mzp-portal';
  document.body.appendChild(portal);
  ['mzp-modal-password', 'mzp-modal-key', 'mzp-modal-secret', 'mzp-toast'].forEach(function (id) {
    var el = document.getElementById(id);
    if (el) { portal.appendChild(el); }
  });

  function $(id) { return document.getElementById(id); }

  var ICONS = {
    database: '<ellipse cx="12" cy="5" rx="9" ry="3"/><path d="M3 5v14a9 3 0 0 0 18 0V5"/><path d="M3 12a9 3 0 0 0 18 0"/>',
    shield: '<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><path d="m9 12 2 2 4-4"/>',
    key: '<circle cx="7.5" cy="15.5" r="5.5"/><path d="m21 2-9.6 9.6"/><path d="m15.5 7.5 3 3L22 7l-3-3"/>',
    globe: '<circle cx="12" cy="12" r="10"/><path d="M2 12h20"/><path d="M12 2a15.3 15.3 0 0 1 4 10 15.3 15.3 0 0 1-4 10 15.3 15.3 0 0 1-4-10 15.3 15.3 0 0 1 4-10z"/>',
    pin: '<path d="M20 10c0 6-8 12-8 12s-8-6-8-12a8 8 0 0 1 16 0Z"/><circle cx="12" cy="10" r="3"/>',
    layers: '<path d="m12 2 10 5-10 5L2 7l10-5z"/><path d="m2 17 10 5 10-5"/><path d="m2 12 10 5 10-5"/>',
    drive: '<path d="M22 12H2"/><path d="M5.45 5.11 2 12v6a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-6l-3.45-6.89A2 2 0 0 0 16.76 4H7.24a2 2 0 0 0-1.79 1.11z"/><path d="M6 16h.01M10 16h.01"/>',
    gauge: '<path d="M21.21 15.89A10 10 0 1 1 8 2.83"/><path d="M22 12A10 10 0 0 0 12 2v10z"/>',
    refresh: '<path d="M21 12a9 9 0 1 1-3-6.7L21 8"/><path d="M21 3v5h-5"/>',
    lock: '<rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/>',
    card: '<rect x="2" y="5" width="20" height="14" rx="2"/><path d="M2 10h20"/>',
    package: '<path d="m7.5 4.27 9 5.15"/><path d="M21 8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16Z"/><path d="m3.3 7 8.7 5 8.7-5"/><path d="M12 22V12"/>',
    dollar: '<path d="M12 2v20"/><path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/>',
    clock: '<circle cx="12" cy="12" r="10"/><path d="M12 6v6l4 2"/>',
    terminal: '<path d="m4 17 6-6-6-6"/><path d="M12 19h8"/>',
    copy: '<rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/>',
    eye: '<path d="M2 12s3-7 10-7 10 7 10 7-3 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/>',
    eyeoff: '<path d="M9.9 4.2A10 10 0 0 1 12 4c7 0 10 8 10 8a13 13 0 0 1-1.7 2.7"/><path d="M6.6 6.6A13.5 13.5 0 0 0 2 12s3 8 10 8a9.7 9.7 0 0 0 5.4-1.6"/><path d="m2 2 20 20"/><path d="M14.1 14.1a3 3 0 1 1-4.2-4.2"/>',
    chev: '<path d="m9 18 6-6-6-6"/>',
    info: '<circle cx="12" cy="12" r="10"/><path d="M12 16v-4M12 8h.01"/>',
    folder: '<path d="M20 20a2 2 0 0 0 2-2V8a2 2 0 0 0-2-2h-7.9a2 2 0 0 1-1.7-.9l-.8-1.2A2 2 0 0 0 7.9 3H4a2 2 0 0 0-2 2v13a2 2 0 0 0 2 2Z"/>',
    folderplus: '<path d="M12 10v6M9 13h6"/><path d="M20 20a2 2 0 0 0 2-2V8a2 2 0 0 0-2-2h-7.9a2 2 0 0 1-1.7-.9l-.8-1.2A2 2 0 0 0 7.9 3H4a2 2 0 0 0-2 2v13a2 2 0 0 0 2 2Z"/>',
    search: '<circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/>',
    upload: '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><path d="m17 8-5-5-5 5"/><path d="M12 3v12"/>',
    download: '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><path d="m7 10 5 5 5-5"/><path d="M12 15V3"/>',
    trash: '<path d="M3 6h18"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6"/><path d="M8 6V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/>',
    link: '<path d="M10 13a5 5 0 0 0 7.5.5l3-3a5 5 0 0 0-7-7l-1.7 1.7"/><path d="M14 11a5 5 0 0 0-7.5-.5l-3 3a5 5 0 0 0 7 7l1.7-1.7"/>',
    pencil: '<path d="M17 3a2.8 2.8 0 1 1 4 4L7.5 20.5 2 22l1.5-5.5Z"/>',
    image: '<rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="9" cy="9" r="2"/><path d="m21 15-3.1-3.1a2 2 0 0 0-2.8 0L6 21"/>',
    film: '<rect x="2" y="2" width="20" height="20" rx="2.2"/><path d="M7 2v20M17 2v20M2 12h20M2 7h5M2 17h5M17 17h5M17 7h5"/>',
    music: '<path d="M9 18V5l12-2v13"/><circle cx="6" cy="18" r="3"/><circle cx="18" cy="16" r="3"/>',
    file: '<path d="M14.5 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7.5L14.5 2z"/><path d="M14 2v6h6"/>',
    filetext: '<path d="M14.5 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7.5L14.5 2z"/><path d="M14 2v6h6M16 13H8M16 17H8M10 9H8"/>',
    filecode: '<path d="M14.5 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7.5L14.5 2z"/><path d="M14 2v6h6"/><path d="m10 13-2 2 2 2M14 17l2-2-2-2"/>',
    archive: '<rect x="2" y="3" width="20" height="5" rx="1"/><path d="M4 8v11a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8M10 12h4"/>',
    cornerup: '<path d="M9 14 4 9l5-5"/><path d="M20 20v-7a4 4 0 0 0-4-4H4"/>',
    x: '<path d="M18 6 6 18M6 6l12 12"/>'
  };
  function svgIcon(name) {
    return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + (ICONS[name] || '') + '</svg>';
  }
  function hydrateIcons(scope) {
    (scope || document).querySelectorAll('.mzp-i[data-i]').forEach(function (el) {
      if (!el.firstChild) { el.innerHTML = svgIcon(el.dataset.i); }
    });
  }
  hydrateIcons(root);


  // Module sidebar tabs (Access Policy -> #MzpPolicy, API Access -> #MzpApi) are Lagom tab panes.
  // Move them next to #Overview so Lagom's tab switching (pane id = hash without "tab") works.
  (function () {
    var ov = $('Overview');
    var lagom = ov && ov.parentNode && ov.classList.contains('tab-pane');
    document.querySelectorAll('.mzp-tabpane').forEach(function (pane) {
      if (lagom) { ov.parentNode.appendChild(pane); }
      else { pane.classList.remove('tab-pane'); } // non-Lagom fallback: show inline
    });
  })();

  function fmtBytes(b) {
    b = Number(b) || 0;
    if (b <= 0) { return '0 B'; }
    var u = ['B', 'KB', 'MB', 'GB', 'TB', 'PB'], i = Math.min(Math.floor(Math.log(b) / Math.log(1024)), u.length - 1);
    var v = b / Math.pow(1024, i);
    return (v >= 100 || i === 0 ? v.toFixed(0) : v.toFixed(2)) + ' ' + u[i];
  }

  function ago(ts) {
    if (!ts) { return 'not measured yet'; }
    var d = new Date(ts.replace(' ', 'T'));
    if (isNaN(d)) { return 'updated ' + ts; }
    var s = Math.max(0, Math.round((Date.now() - d.getTime()) / 1000));
    if (s < 60) { return 'updated just now'; }
    if (s < 3600) { return 'updated ' + Math.round(s / 60) + ' min ago'; }
    if (s < 86400) { return 'updated ' + Math.round(s / 3600) + ' h ago'; }
    return 'updated ' + ts;
  }

  var toastTimer;
  function toast(msg, isErr) {
    var t = $('mzp-toast');
    if (!t) { return; }
    t.textContent = msg;
    t.classList.toggle('is-error', !!isErr);
    t.classList.add('is-show');
    clearTimeout(toastTimer);
    toastTimer = setTimeout(function () { t.classList.remove('is-show'); }, isErr ? 6000 : 3000);
  }

  function api(action, data) {
    var fd = new FormData();
    fd.append('action', action);
    fd.append('csrf', CSRF);
    fd.append('serviceid', SID);
    Object.keys(data || {}).forEach(function (k) { fd.append(k, data[k]); });
    return fetch(AJAX, {
      method: 'POST', body: fd, credentials: 'same-origin',
      headers: { 'X-Requested-With': 'XMLHttpRequest' }
    }).then(function (r) {
      return r.json().catch(function () { return { success: false, error: 'Unexpected server response (' + r.status + ').' }; });
    }).then(function (j) {
      if (!j || !j.success) { throw new Error((j && j.error) || 'Request failed.'); }
      return j;
    });
  }

  function busy(btn, on) {
    if (!btn) { return; }
    btn.classList.toggle('is-loading', on);
    btn.disabled = on;
  }

  function copyText(text) {
    if (!text) { return; }
    var done = function () { toast('Copied to clipboard'); };
    if (navigator.clipboard && window.isSecureContext) {
      navigator.clipboard.writeText(text).then(done, function () { fallbackCopy(text); done(); });
    } else { fallbackCopy(text); done(); }
  }
  function fallbackCopy(text) {
    var ta = document.createElement('textarea');
    ta.value = text; ta.style.position = 'fixed'; ta.style.opacity = '0';
    document.body.appendChild(ta); ta.select();
    try { document.execCommand('copy'); } catch (e) { }
    document.body.removeChild(ta);
  }

  /* ---------------- usage ---------------- */
  function setText(id, v) { var el = $(id); if (el) { el.textContent = v; } }
  function renderUsage(usage, quota, objects, updated) {
    usage = Number(usage) || 0; quota = Number(quota) || 0;
    var pct = quota > 0 ? Math.min(100, (usage / quota) * 100) : 0;
    var pctTxt = quota > 0 ? (pct < 1 && usage > 0 ? '<1' : Math.round(pct)) + '%' : '\u2013';
    var free = quota > 0 ? Math.max(0, quota - usage) : 0;
    setText('mzp-used', fmtBytes(usage));
    setText('mzp-quota', quota > 0 ? fmtBytes(quota) : 'Unlimited');
    setText('mzp-free', quota > 0 ? fmtBytes(free) : 'Unlimited');
    setText('mzp-pct', pctTxt);
    setText('mzp-objects', Number(objects).toLocaleString());
    setText('mzp-updated', ago(updated));
    setText('mzp-kpi-used', fmtBytes(usage));
    setText('mzp-kpi-pct', quota > 0 ? pctTxt + ' of quota' : 'no quota set');
    setText('mzp-kpi-quota', quota > 0 ? fmtBytes(quota) : 'Unlimited');
    setText('mzp-kpi-free', quota > 0 ? fmtBytes(free) + ' available' : 'hard limit off');
    setText('mzp-kpi-objects', Number(objects).toLocaleString());
    var ring = $('mzp-ring');
    if (ring) {
      var c = 2 * Math.PI * 50;
      var shown = usage > 0 ? Math.max(pct, 1.5) : 0; // keep a visible sliver for tiny usage
      ring.setAttribute('stroke-dasharray', c.toFixed(2));
      requestAnimationFrame(function () { ring.setAttribute('stroke-dashoffset', (c * (1 - shown / 100)).toFixed(2)); });
      var wrap = ring.closest('.mzp-ring');
      wrap.classList.toggle('is-warn', pct >= 80 && pct < 95);
      wrap.classList.toggle('is-danger', pct >= 95);
    }
    var h = $('mzp-health');
    if (h) {
      h.classList.toggle('is-warn', pct >= 80 && pct < 95);
      h.classList.toggle('is-danger', pct >= 95);
      setText('mzp-health-text', pct >= 95 ? 'Almost full \u2013 upgrade recommended' : (pct >= 80 ? 'Running low on space' : 'Healthy'));
    }
    var bar = $('mzp-bar');
    if (bar) { bar.style.width = pct.toFixed(1) + '%'; }
  }

  var uc = $('mzp-usage');
  if (uc) {
    renderUsage(+uc.dataset.usage, +uc.dataset.quota, +uc.dataset.objects, uc.dataset.updated);
    // lazy refresh (server caches for 10 min)
    api('usage', {}).then(function (j) { renderUsage(j.usage, j.quota, j.objects, j.updated); }).catch(function () { });
  }

  /* ---------------- password ---------------- */
  function setPwDisplay(show) {
    var el = $('mzp-pw');
    el.dataset.shown = show ? '1' : '0';
    el.textContent = show ? pwCache : '\u2022\u2022\u2022\u2022\u2022\u2022\u2022\u2022';
    $('mzp-pw-eye').innerHTML = '<i class="mzp-i">' + svgIcon(show ? 'eyeoff' : 'eye') + '</i>';
  }
  function getPassword() {
    if (pwCache) { return Promise.resolve(pwCache); }
    return api('showPassword', {}).then(function (j) { pwCache = j.password; return pwCache; });
  }

  /* ---------------- modals ---------------- */
  function openModal(id) { var m = $(id); if (m) { m.hidden = false; } }
  function closeModals() { portal.querySelectorAll('.mzp-modal').forEach(function (m) { m.hidden = true; }); }

  document.addEventListener('keydown', function (e) { if (e.key === 'Escape') { closeModals(); } });
  portal.addEventListener('click', function (e) { if (e.target.classList.contains('mzp-modal') && e.target.id !== 'mzp-modal-secret') { closeModals(); } });

  document.querySelectorAll('input[name="mzp-pwmode"]').forEach(function (r) {
    r.addEventListener('change', function () {
      portal.querySelector('.mzp-custom-pw').classList.toggle('is-hidden', this.value !== 'custom');
    });
  });

  /* ---------------- policy ---------------- */
  var presetBox = $('mzp-policy');
  if (presetBox) {
    presetBox.querySelectorAll('input[name="mzp-preset"]').forEach(function (r) {
      r.addEventListener('change', function () {
        presetBox.querySelectorAll('.mzp-preset').forEach(function (l) { l.classList.remove('is-active'); });
        this.closest('.mzp-preset').classList.add('is-active');
        $('mzp-policy-editor').classList.toggle('is-hidden', this.value !== 'custom');
      });
    });
  }

  /* ---------------- tabs ---------------- */
  document.querySelectorAll('.mzp-tab').forEach(function (t) {
    t.addEventListener('click', function () {
      var card = this.closest('.mzp-card'), tab = this.dataset.tab;
      card.querySelectorAll('.mzp-tab').forEach(function (x) { x.classList.toggle('is-active', x === t); });
      card.querySelectorAll('[data-pane]').forEach(function (p) { p.classList.toggle('is-hidden', p.dataset.pane !== tab); });
    });
  });

  function requireActive() {
    if (!ACTIVE) { toast('This action is only available while the service is active.', true); return false; }
    return true;
  }

  function showSecret(title, note, ak, sk) {
    $('mzp-secret-title').textContent = title;
    $('mzp-secret-note').textContent = note;
    $('mzp-secret-ak').textContent = ak;
    $('mzp-secret-sk').textContent = sk;
    closeModals();
    openModal('mzp-modal-secret');
  }

  /* ---------------- click router ---------------- */
  document.addEventListener('click', function (e) {
    var c = e.target.closest('[data-copy]');
    if (c) { copyText(c.dataset.copy); return; }
    var cf = e.target.closest('[data-copy-from]');
    if (cf) { copyText($(cf.dataset.copyFrom).textContent); return; }

    var go = e.target.closest('[data-mzp-goto]');
    if (go) {
      var link = document.querySelector('a[menuItemName="' + go.dataset.mzpGoto + '"]');
      if (link) {
        link.click();
        var top = (root.getBoundingClientRect().top + window.pageYOffset) - 90;
        window.scrollTo({ top: Math.max(0, top), behavior: 'smooth' });
      }
      return;
    }
    var el = e.target.closest('[data-mzp]');
    if (!el || el.matches('input')) { return; }
    var act = el.dataset.mzp;

    switch (act) {
      case 'refresh-usage':
        busy(el, true);
        api('usage', { force: 1 }).then(function (j) {
          renderUsage(j.usage, j.quota, j.objects, j.updated);
          toast('Usage updated');
        }).catch(function (err) { toast(err.message, true); }).then(function () { busy(el, false); });
        break;

      case 'toggle-password':
        if ($('mzp-pw').dataset.shown === '1') { setPwDisplay(false); break; }
        if (!requireActive()) { break; }
        getPassword().then(function () { setPwDisplay(true); }).catch(function (err) { toast(err.message, true); });
        break;

      case 'copy-env':
        if (!requireActive()) { break; }
        getPassword().then(function (pw) {
          var r = root.dataset;
          copyText([
            'AWS_ACCESS_KEY_ID=' + r.username,
            'AWS_SECRET_ACCESS_KEY=' + pw,
            'AWS_DEFAULT_REGION=' + r.region,
            'AWS_ENDPOINT_URL=' + r.endpoint,
            'S3_BUCKET=' + r.bucket
          ].join('\n') + '\n');
        }).catch(function (err) { toast(err.message, true); });
        break;

      case 'copy-password':
        if (!requireActive()) { break; }
        getPassword().then(copyText).catch(function (err) { toast(err.message, true); });
        break;

      case 'open-password':
        if (!requireActive()) { break; }
        $('mzp-pw-msg').textContent = '';
        $('mzp-newpw').value = ''; $('mzp-newpw2').value = '';
        openModal('mzp-modal-password');
        break;

      case 'save-password':
        var mode = (portal.querySelector('input[name="mzp-pwmode"]:checked') || {}).value || 'random';
        var data = { mode: mode };
        var msg = $('mzp-pw-msg');
        msg.className = 'mzp-modal-msg';
        if (mode === 'custom') {
          data.password = $('mzp-newpw').value; data.password2 = $('mzp-newpw2').value;
          if (data.password !== data.password2) { msg.textContent = 'The two passwords do not match.'; msg.classList.add('is-error'); break; }
          if (data.password.length < 8) { msg.textContent = 'Password must be at least 8 characters.'; msg.classList.add('is-error'); break; }
        }
        busy(el, true);
        api('changePassword', data).then(function (j) {
          pwCache = j.password;
          setPwDisplay(false);
          showSecret('Password changed', 'Your new password is below. Update it in every app that uses this bucket.', root.dataset.username, j.password);
          $('mzp-secret-ak').closest('.mzp-field').querySelector('label').textContent = 'Username';
          $('mzp-secret-sk').closest('.mzp-field').querySelector('label').textContent = 'New Password';
          portal.querySelector('[data-mzp="close-reload"]').dataset.noreload = '1';
        }).catch(function (err) { msg.textContent = err.message; msg.classList.add('is-error'); }).then(function () { busy(el, false); });
        break;

      case 'apply-policy':
        if (!requireActive()) { break; }
        var preset = (presetBox.querySelector('input[name="mzp-preset"]:checked') || {}).value;
        var pub = $('mzp-public').checked;
        var wasPub = $('mzp-public').defaultChecked;
        var payload = { preset: preset };
        if (preset === 'custom') { payload.policy = $('mzp-policy-json').value; }
        busy(el, true);
        api('applyPolicy', payload).then(function (j) {
          if (j.policy) { $('mzp-policy-json').value = j.policy; }
          if (pub !== wasPub) {
            return api('publicRead', { public: pub ? 1 : 0 }).then(function () { $('mzp-public').defaultChecked = pub; });
          }
        }).then(function () { toast('Policy saved'); })
          .catch(function (err) { toast(err.message, true); }).then(function () { busy(el, false); });
        break;

      case 'open-key':
        if (!requireActive()) { break; }
        $('mzp-key-msg').textContent = ''; $('mzp-key-name').value = '';
        openModal('mzp-modal-key');
        break;

      case 'save-key':
        var kmsg = $('mzp-key-msg');
        kmsg.className = 'mzp-modal-msg';
        busy(el, true);
        api('createKey', { name: $('mzp-key-name').value, preset: $('mzp-key-preset').value, expires: $('mzp-key-expires').value })
          .then(function (j) {
            showSecret('API key created', 'This secret is shown only once. Copy it now and keep it safe.', j.accessKey, j.secretKey);
            $('mzp-secret-ak').closest('.mzp-field').querySelector('label').textContent = 'Access Key';
            $('mzp-secret-sk').closest('.mzp-field').querySelector('label').textContent = 'Secret Key';
            portal.querySelector('[data-mzp="close-reload"]').dataset.noreload = '';
          })
          .catch(function (err) { kmsg.textContent = err.message; kmsg.classList.add('is-error'); })
          .then(function () { busy(el, false); });
        break;

      case 'delete-key':
        if (!requireActive()) { break; }
        var tr = el.closest('tr'), key = tr.dataset.key;
        if (!window.confirm('Delete API key ' + key + '? Apps using it will lose access immediately.')) { break; }
        busy(el, true);
        api('deleteKey', { accessKey: key }).then(function () {
          tr.parentNode.removeChild(tr);
          toast('API key deleted');
          setTimeout(function () { window.location.reload(); }, 700);
        }).catch(function (err) { toast(err.message, true); busy(el, false); });
        break;

      case 'close-modal':
        closeModals();
        break;

      case 'close-reload':
        closeModals();
        $('mzp-secret-sk').textContent = '';
        if (!el.dataset.noreload) { window.location.reload(); }
        break;
    }
  });

  // key enable/disable switches
  document.querySelectorAll('input[data-mzp="toggle-key"]').forEach(function (cb) {
    cb.addEventListener('change', function () {
      var box = this, key = this.closest('tr').dataset.key, en = this.checked;
      if (!ACTIVE) { box.checked = !en; toast('This action is only available while the service is active.', true); return; }
      box.disabled = true;
      api('toggleKey', { accessKey: key, enabled: en ? 1 : 0 })
        .then(function () { toast('API key ' + (en ? 'enabled' : 'disabled')); })
        .catch(function (err) { box.checked = !en; toast(err.message, true); })
        .then(function () { box.disabled = false; });
    });
  });

  /* ======================================================================
   * File Browser (tab #MzpFiles). Files go browser <-> MinIO directly using
   * signed URLs / POST policies issued by client.php. All DOM is built with
   * textContent (file names are untrusted).
   * ==================================================================== */
  (function () {
    var fb = $('mzp-fb');
    if (!fb) { return; }
    ['mzp-modal-share', 'mzp-modal-prompt', 'mzp-modal-preview', 'mzp-uploads'].forEach(function (id) {
      var el = $(id); if (el) { portal.appendChild(el); }
    });
    hydrateIcons(portal);

    var MAX = Number(fb.dataset.maxUpload) || 1073741824;
    var st = { prefix: '', search: '', folders: [], files: [], next: '', sort: 'name', dir: 1, loaded: false, busy: false, sel: {} };
    var body = $('mzp-fb-body');
    var wrap = fb.querySelector('.mzp-fb-table-wrap');

    var EXT = {
      image: ['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg', 'bmp', 'avif', 'ico'],
      video: ['mp4', 'webm', 'mov', 'm4v', 'ogv'],
      audio: ['mp3', 'wav', 'ogg', 'm4a', 'flac', 'aac'],
      pdf: ['pdf'],
      text: ['txt', 'log', 'md', 'json', 'csv', 'xml', 'yml', 'yaml', 'ini', 'conf', 'cfg', 'env', 'sh', 'py', 'js', 'ts', 'css', 'html', 'htm', 'php', 'sql', 'go', 'rb', 'java', 'c', 'h', 'cpp', 'rs', 'toml'],
      archive: ['zip', 'tar', 'gz', 'tgz', 'bz2', 'xz', '7z', 'rar', 'zst']
    };
    function kind(name) {
      var e = (name.split('.').pop() || '').toLowerCase();
      for (var k in EXT) { if (EXT[k].indexOf(e) !== -1) { return k; } }
      return 'file';
    }
    var KIND_ICON = { image: 'image', video: 'film', audio: 'music', pdf: 'filetext', text: 'filecode', archive: 'archive', file: 'file' };

    function el(tag, attrs, kids) {
      var n = document.createElement(tag);
      Object.keys(attrs || {}).forEach(function (k) {
        if (k === 'text') { n.textContent = attrs[k]; }
        else if (k === 'cls') { n.className = attrs[k]; }
        else if (k.indexOf('data-') === 0 || k === 'title' || k === 'type' || k === 'aria-label' || k === 'colspan') { n.setAttribute(k, attrs[k]); }
        else { n[k] = attrs[k]; }
      });
      (kids || []).forEach(function (c) { if (c) { n.appendChild(c); } });
      return n;
    }
    function icon(name, cls) { var i = el('i', { cls: 'mzp-i' + (cls ? ' ' + cls : '') }); i.innerHTML = svgIcon(name); return i; }
    function iconBtn(name, fbAct, title, extra) {
      var b = el('button', { type: 'button', cls: 'mzp-icon-btn' + (extra ? ' ' + extra : ''), title: title, 'data-fb': fbAct, 'aria-label': title });
      b.appendChild(icon(name)); return b;
    }
    function fmtDate(iso) {
      if (!iso) { return ''; }
      var d = new Date(iso); if (isNaN(d)) { return iso; }
      return d.toLocaleDateString(undefined, { year: 'numeric', month: 'short', day: '2-digit' }) + ', ' + d.toLocaleTimeString(undefined, { hour: '2-digit', minute: '2-digit' });
    }
    function sleep(ms) { return new Promise(function (r) { setTimeout(r, ms); }); }
    function apiRetry(action, data, tries) {
      tries = tries || 6;
      return api(action, data).catch(function (err) {
        if (/wait a moment/i.test(err.message) && tries > 1) { return sleep(350).then(function () { return apiRetry(action, data, tries - 1); }); }
        throw err;
      });
    }

    /* ---------------- listing ---------------- */
    function load(append) {
      if (st.busy) { return Promise.resolve(); }
      st.busy = true;
      if (!append) { st.sel = {}; updateSel(); body.innerHTML = ''; body.appendChild(el('tr', { cls: 'mzp-fb-msg' }, [el('td', { colspan: '5', text: 'Loading\u2026' })])); wrap.scrollTop = 0; }
      else { body.appendChild(el('tr', { cls: 'mzp-fb-loading-more' }, [el('td', { colspan: '5', text: 'Loading more\u2026' })])); }
      return apiRetry('fbList', { prefix: st.prefix, search: st.search, token: append ? st.next : '' }).then(function (j) {
        st.loaded = true;
        if (append) { st.folders = st.folders.concat(j.folders); st.files = st.files.concat(j.files); }
        else { st.folders = j.folders; st.files = j.files; }
        st.next = j.next || '';
        var keep = append ? wrap.scrollTop : 0;
        render();
        wrap.scrollTop = keep;
      }).catch(function (err) {
        body.innerHTML = '';
        body.appendChild(el('tr', { cls: 'mzp-fb-msg is-error' }, [el('td', { colspan: '5', text: err.message })]));
      }).then(function () { st.busy = false; });
    }

    function crumbs() {
      var nav = $('mzp-crumbs'); nav.innerHTML = '';
      var root = el('button', { type: 'button', cls: 'mzp-crumb', 'data-prefix': '' }, [icon('database'), document.createTextNode(' ' + (document.getElementById('mzp-root').dataset.bucket || 'bucket'))]);
      nav.appendChild(root);
      var acc = '';
      st.prefix.split('/').filter(Boolean).forEach(function (seg) {
        acc += seg + '/';
        nav.appendChild(el('span', { cls: 'mzp-crumb-sep', text: '/' }));
        nav.appendChild(el('button', { type: 'button', cls: 'mzp-crumb', 'data-prefix': acc, text: seg }));
      });
      var last = nav.querySelectorAll('.mzp-crumb'); last[last.length - 1].classList.add('is-current');
    }

    function sorted() {
      var k = st.sort, d = st.dir;
      var folders = st.folders.slice().sort(function (a, b) { return a.name.localeCompare(b.name, undefined, { numeric: true }) * (k === 'name' ? d : 1); });
      var files = st.files.slice().sort(function (a, b) {
        var r = k === 'size' ? a.size - b.size : (k === 'modified' ? String(a.modified).localeCompare(String(b.modified)) : a.name.localeCompare(b.name, undefined, { numeric: true }));
        return r * d;
      });
      return { folders: folders, files: files };
    }

    function render() {
      crumbs();
      fb.querySelectorAll('.mzp-fb-sort').forEach(function (b) {
        b.querySelector('span').textContent = b.dataset.sort === st.sort ? (st.dir > 0 ? '\u2191' : '\u2193') : '';
        b.classList.toggle('is-active', b.dataset.sort === st.sort);
      });
      var s = sorted();
      body.innerHTML = '';
      if (st.prefix) {
        var up = st.prefix.replace(/[^/]+\/$/, '');
        body.appendChild(el('tr', { cls: 'mzp-fb-row mzp-fb-up', 'data-open': up }, [
          el('td', { cls: 'mzp-fb-chk' }), el('td', { colspan: '4' }, [el('span', { cls: 'mzp-fb-name' }, [el('span', { cls: 'mzp-fb-ico mzp-k-folder' }, [icon('cornerup')]), el('span', { text: '..' })])])
        ]));
      }
      s.folders.forEach(function (f) {
        body.appendChild(el('tr', { cls: 'mzp-fb-row is-folder', 'data-key': f.key, 'data-open': f.key }, [
          el('td', { cls: 'mzp-fb-chk' }, [el('input', { type: 'checkbox', cls: 'mzp-fb-cb', 'aria-label': 'Select ' + f.name, checked: !!st.sel[f.key] })]),
          el('td', {}, [el('button', { type: 'button', cls: 'mzp-fb-name', 'data-fb': 'open' }, [el('span', { cls: 'mzp-fb-ico mzp-k-folder' }, [icon('folder')]), el('span', { cls: 'mzp-fb-label', text: f.name, title: f.name })])]),
          el('td', { cls: 'mzp-fb-size mzp-muted', text: '\u2014' }),
          el('td', { cls: 'mzp-fb-date mzp-muted', text: 'Folder' }),
          el('td', { cls: 'mzp-fb-acts' }, [iconBtn('trash', 'delete', 'Delete folder', 'mzp-fb-act is-danger')])
        ]));
      });
      s.files.forEach(function (f) {
        var k = kind(f.name);
        body.appendChild(el('tr', { cls: 'mzp-fb-row', 'data-key': f.key }, [
          el('td', { cls: 'mzp-fb-chk' }, [el('input', { type: 'checkbox', cls: 'mzp-fb-cb', 'aria-label': 'Select ' + f.name, checked: !!st.sel[f.key] })]),
          el('td', {}, [el('button', { type: 'button', cls: 'mzp-fb-name', 'data-fb': 'preview', title: 'Preview' }, [el('span', { cls: 'mzp-fb-ico mzp-k-' + k }, [icon(KIND_ICON[k])]), el('span', { cls: 'mzp-fb-label', text: f.name, title: f.name })])]),
          el('td', { cls: 'mzp-fb-size', text: fmtBytes(f.size) }),
          el('td', { cls: 'mzp-fb-date mzp-muted', text: fmtDate(f.modified) }),
          el('td', { cls: 'mzp-fb-acts' }, [
            iconBtn('download', 'download', 'Download'),
            iconBtn('link', 'share', 'Share link', 'mzp-fb-act'),
            iconBtn('pencil', 'rename', 'Rename', 'mzp-fb-act'),
            iconBtn('trash', 'delete', 'Delete', 'mzp-fb-act is-danger')
          ])
        ]));
      });
      if (!s.folders.length && !s.files.length) {
        body.appendChild(el('tr', { cls: 'mzp-fb-empty' }, [el('td', { colspan: '5' }, [
          el('div', { cls: 'mzp-fb-empty-ico' }, [icon(st.search ? 'search' : 'upload')]),
          el('b', { text: st.search ? 'No matches for "' + st.search + '"' : 'This folder is empty' }),
          el('small', { text: st.search ? 'Search matches names that start with your text.' : 'Drag files here or use the Upload button.' })
        ])]));
      }
      $('mzp-fb-more').hidden = !st.next;
      var total = st.files.reduce(function (a, f) { return a + f.size; }, 0);
      $('mzp-fb-stats').textContent = s.folders.length + ' folder' + (s.folders.length === 1 ? '' : 's') + ', ' + s.files.length + ' file' + (s.files.length === 1 ? '' : 's') + (s.files.length ? ' \u00b7 ' + fmtBytes(total) : '') + (st.next ? ' (more available)' : '');
      $('mzp-fb-all').checked = false;
      fb.classList.toggle('is-readonly', !ACTIVE);
    }

    function go(prefix) { st.prefix = prefix; st.search = ''; $('mzp-fb-search').value = ''; load(false); }

    /* infinite scroll inside the list + header shadow */
    wrap.addEventListener('scroll', function () {
      wrap.classList.toggle('is-scrolled', wrap.scrollTop > 2);
      if (st.next && !st.busy && wrap.scrollTop + wrap.clientHeight >= wrap.scrollHeight - 120) { load(true); }
    }, { passive: true });

    /* ---------------- selection ---------------- */
    function updateSel() {
      var n = Object.keys(st.sel).length;
      $('mzp-fb-selbar').hidden = n === 0;
      $('mzp-fb-selcount').textContent = n;
    }
    body.addEventListener('change', function (e) {
      if (!e.target.classList.contains('mzp-fb-cb')) { return; }
      var key = e.target.closest('tr').dataset.key;
      if (e.target.checked) { st.sel[key] = 1; } else { delete st.sel[key]; }
      e.target.closest('tr').classList.toggle('is-selected', e.target.checked);
      updateSel();
    });
    $('mzp-fb-all').addEventListener('change', function () {
      var on = this.checked;
      body.querySelectorAll('.mzp-fb-cb').forEach(function (cb) {
        cb.checked = on; var key = cb.closest('tr').dataset.key;
        if (on) { st.sel[key] = 1; } else { delete st.sel[key]; }
        cb.closest('tr').classList.toggle('is-selected', on);
      });
      updateSel();
    });

    /* ---------------- search ---------------- */
    var searchT;
    $('mzp-fb-search').addEventListener('input', function () {
      var v = this.value.replace(/\//g, '');
      clearTimeout(searchT);
      searchT = setTimeout(function () { st.search = v; load(false); }, 350);
    });

    /* ---------------- uploads ---------------- */
    var queue = [], running = 0, CONC = 3, batchDone = 0, batchTotal = 0, batchFailed = 0;
    function uploadsPanel() { var p = $('mzp-uploads'); p.hidden = false; return p; }
    function addFiles(list) {
      if (!ACTIVE) { toast('Uploads are only available while the service is active.', true); return; }
      var files = Array.prototype.slice.call(list || []);
      if (!files.length) { return; }
      uploadsPanel();
      files.forEach(function (file) {
        var row = el('div', { cls: 'mzp-up' }, [
          el('div', { cls: 'mzp-up-top' }, [el('span', { cls: 'mzp-up-name', text: file.name, title: file.name }), el('span', { cls: 'mzp-up-pct', text: 'Queued' })]),
          el('div', { cls: 'mzp-up-bar' }, [el('div', { cls: 'mzp-up-fill' })]),
          el('div', { cls: 'mzp-up-sub mzp-muted', text: fmtBytes(file.size) })
        ]);
        $('mzp-uploads-list').prepend(row);
        var item = { file: file, row: row, prefix: st.prefix };
        if (file.size > MAX) { fail(item, 'Larger than the 1 GB limit'); batchTotal++; batchDone++; batchFailed++; return; }
        queue.push(item); batchTotal++;
      });
      updateUploadTitle();
      pump();
    }
    function updateUploadTitle() {
      $('mzp-uploads-title').textContent = (running || queue.length) ? 'Uploading ' + batchDone + ' / ' + batchTotal : 'Uploads finished (' + (batchTotal - batchFailed) + ' ok' + (batchFailed ? ', ' + batchFailed + ' failed' : '') + ')';
    }
    function fail(item, msg) {
      item.row.classList.add('is-error');
      item.row.querySelector('.mzp-up-pct').textContent = 'Failed';
      item.row.querySelector('.mzp-up-sub').textContent = msg;
    }
    function pump() {
      while (running < CONC && queue.length) { run(queue.shift()); }
      if (!running && !queue.length && batchTotal) {
        updateUploadTitle();
        if (!batchFailed) {
          setTimeout(function () {
            if (!running && !queue.length && !batchFailed) { $('mzp-uploads').hidden = true; $('mzp-uploads-list').innerHTML = ''; batchDone = batchTotal = 0; }
          }, 4000);
        }
        load(false);
        api('usage', { force: 1 }).then(function (j) { renderUsage(j.usage, j.quota, j.objects, j.updated); }).catch(function () { });
      }
    }
    function run(item) {
      running++;
      var pct = item.row.querySelector('.mzp-up-pct'), fill = item.row.querySelector('.mzp-up-fill');
      pct.textContent = 'Preparing\u2026';
      apiRetry('fbUpload', { prefix: item.prefix, name: item.file.name, size: item.file.size, type: item.file.type || 'application/octet-stream' })
        .then(function (sig) {
          return new Promise(function (resolve, reject) {
            var fd = new FormData();
            Object.keys(sig.fields).forEach(function (k) { fd.append(k, sig.fields[k]); });
            fd.append('file', item.file);
            var xhr = new XMLHttpRequest();
            item.xhr = xhr;
            xhr.open('POST', sig.url);
            xhr.upload.onprogress = function (e) {
              if (!e.lengthComputable) { return; }
              var p = Math.round(e.loaded / e.total * 100);
              fill.style.width = p + '%'; pct.textContent = p + '%';
              item.row.querySelector('.mzp-up-sub').textContent = fmtBytes(e.loaded) + ' of ' + fmtBytes(item.file.size);
            };
            xhr.onload = function () {
              if (xhr.status >= 200 && xhr.status < 300) { resolve(); return; }
              var m = /<Message>([\s\S]*?)<\/Message>/.exec(xhr.responseText || '');
              var c = /<Code>([\s\S]*?)<\/Code>/.exec(xhr.responseText || '');
              var msg = m ? m[1] : 'HTTP ' + xhr.status;
              if (c && /EntityTooLarge|QuotaExceeded/i.test(c[1])) { msg = 'Not enough space or file too large'; }
              reject(new Error(msg));
            };
            xhr.onerror = function () { reject(new Error('Network error while uploading')); };
            xhr.send(fd);
          });
        })
        .then(function () {
          fill.style.width = '100%'; pct.textContent = 'Done'; item.row.classList.add('is-done');
          item.row.querySelector('.mzp-up-sub').textContent = fmtBytes(item.file.size);
        })
        .catch(function (err) { batchFailed++; fail(item, err.message); })
        .then(function () { running--; batchDone++; updateUploadTitle(); pump(); });
    }
    $('mzp-fb-file').addEventListener('change', function () { addFiles(this.files); this.value = ''; });

    var drop = $('mzp-fb-drop'), dragDepth = 0;
    drop.addEventListener('dragenter', function (e) { if (!ACTIVE) { return; } e.preventDefault(); dragDepth++; drop.classList.add('is-drag'); });
    drop.addEventListener('dragover', function (e) { if (ACTIVE) { e.preventDefault(); } });
    drop.addEventListener('dragleave', function () { dragDepth = Math.max(0, dragDepth - 1); if (!dragDepth) { drop.classList.remove('is-drag'); } });
    drop.addEventListener('drop', function (e) {
      e.preventDefault(); dragDepth = 0; drop.classList.remove('is-drag');
      var items = e.dataTransfer.items, dirs = 0;
      if (items) { for (var i = 0; i < items.length; i++) { var en = items[i].webkitGetAsEntry && items[i].webkitGetAsEntry(); if (en && en.isDirectory) { dirs++; } } }
      if (dirs) { toast('Folder upload is not supported yet. Create the folder, open it and drop the files inside.', true); }
      var files = Array.prototype.filter.call(e.dataTransfer.files, function (f) { return f.size > 0 || f.type !== ''; });
      addFiles(files);
    });

    /* ---------------- prompt helper ---------------- */
    var promptCb = null;
    function ask(title, value, okLabel, cb) {
      $('mzp-prompt-title').textContent = title;
      $('mzp-prompt-input').value = value || '';
      $('mzp-prompt-msg').textContent = ''; $('mzp-prompt-msg').className = 'mzp-modal-msg';
      $('mzp-prompt-ok').textContent = okLabel;
      promptCb = cb;
      openModal('mzp-modal-prompt');
      setTimeout(function () { var i = $('mzp-prompt-input'); i.focus(); var dot = value ? value.lastIndexOf('.') : -1; i.setSelectionRange(0, dot > 0 ? dot : (value || '').length); }, 30);
    }
    $('mzp-prompt-input').addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); $('mzp-prompt-ok').click(); } });

    /* ---------------- share ---------------- */
    var shareKey = null, shareTtl = 3600;
    function openShare(key) {
      shareKey = key; shareTtl = 3600;
      $('mzp-share-name').textContent = key.split('/').pop();
      $('mzp-share-out').hidden = true; $('mzp-share-msg').textContent = ''; $('mzp-share-download').checked = false;
      $('mzp-share-ttl').querySelectorAll('button').forEach(function (b) { b.classList.toggle('is-active', b.dataset.ttl === '3600'); });
      openModal('mzp-modal-share');
    }
    $('mzp-share-download').addEventListener('change', function () { $('mzp-share-out').hidden = true; });
    $('mzp-share-ttl').addEventListener('click', function (e) {
      var b = e.target.closest('button[data-ttl]'); if (!b) { return; }
      shareTtl = Number(b.dataset.ttl);
      this.querySelectorAll('button').forEach(function (x) { x.classList.toggle('is-active', x === b); });
      $('mzp-share-out').hidden = true;
    });

    /* ---------------- preview ---------------- */
    var previewKey = null;
    function openPreview(key) {
      var name = key.split('/').pop(), k = kind(name), pb = $('mzp-preview-body');
      if (['image', 'video', 'audio', 'pdf', 'text'].indexOf(k) === -1) { download(key); return; }
      previewKey = key;
      $('mzp-preview-name').textContent = name;
      pb.innerHTML = ''; pb.appendChild(el('div', { cls: 'mzp-preview-msg', text: 'Loading preview\u2026' }));
      openModal('mzp-modal-preview');
      apiRetry('fbPreview', { key: key }).then(function (j) {
        pb.innerHTML = '';
        if (k === 'image') { pb.appendChild(el('img', { src: j.url, alt: name })); }
        else if (k === 'video') { pb.appendChild(el('video', { src: j.url, controls: true, autoplay: false })); }
        else if (k === 'audio') { pb.appendChild(el('audio', { src: j.url, controls: true })); }
        else if (k === 'pdf') { pb.appendChild(el('iframe', { src: j.url, title: name })); }
        else {
          if (j.size > 2 * 1048576) { pb.appendChild(el('div', { cls: 'mzp-preview-msg', text: 'This text file is larger than 2 MB. Download it to view.' })); return; }
          return fetch(j.url).then(function (r) { if (!r.ok) { throw new Error('HTTP ' + r.status); } return r.text(); })
            .then(function (t) { pb.appendChild(el('pre', { cls: 'mzp-preview-text', text: t })); });
        }
      }).catch(function (err) { pb.innerHTML = ''; pb.appendChild(el('div', { cls: 'mzp-preview-msg is-error', text: err.message })); });
    }
    function clearPreview() { var pb = $('mzp-preview-body'); if (pb) { pb.innerHTML = ''; } previewKey = null; }

    function download(key) {
      apiRetry('fbDownload', { key: key }).then(function (j) {
        var a = el('a', { href: j.url }); a.setAttribute('download', j.name); a.rel = 'noopener';
        document.body.appendChild(a); a.click(); a.remove();
      }).catch(function (err) { toast(err.message, true); });
    }

    function del(keys) {
      if (!keys.length) { return; }
      var folders = keys.filter(function (k) { return /\/$/.test(k); }).length;
      var label = keys.length === 1 ? '"' + keys[0].replace(/\/$/, '').split('/').pop() + '"' + (folders ? ' and everything inside it' : '') : keys.length + ' items' + (folders ? ' (folders include everything inside)' : '');
      if (!window.confirm('Delete ' + label + '? This cannot be undone.')) { return; }
      var total = 0;
      (function step() {
        return api('fbDelete', { keys: JSON.stringify(keys) }).then(function (j) {
          total += j.deleted;
          if (j.more) { toast('Deleted ' + total + ' objects, continuing\u2026'); return sleep(1100).then(step); }
          toast('Deleted ' + total + ' object' + (total === 1 ? '' : 's'));
          st.sel = {}; updateSel(); load(false);
          api('usage', { force: 1 }).then(function (u) { renderUsage(u.usage, u.quota, u.objects, u.updated); }).catch(function () { });
        });
      })().catch(function (err) { toast(err.message, true); load(false); });
    }

    /* ---------------- click router ---------------- */
    function onClick(e) {
      var crumb = e.target.closest('.mzp-crumb');
      if (crumb && fb.contains(crumb)) { go(crumb.dataset.prefix); return; }
      var t = e.target.closest('[data-fb]');
      var row = e.target.closest('tr.mzp-fb-row');
      if (!t) {
        if (row && row.dataset.open !== undefined && !e.target.closest('input')) { go(row.dataset.open); }
        return;
      }
      var a = t.dataset.fb, key = row ? row.dataset.key : null;
      var writes = ['upload', 'mkdir', 'delete', 'delete-sel', 'rename', 'share', 'download', 'preview', 'share-create'];
      if (writes.indexOf(a) !== -1 && !requireActive()) { return; }
      switch (a) {
        case 'open': go(row.dataset.open); break;
        case 'refresh': load(false); break;
        case 'more': load(true); break;
        case 'upload': $('mzp-fb-file').click(); break;
        case 'mkdir':
          ask('New folder', '', 'Create', function (name, done) {
            api('fbMkdir', { prefix: st.prefix, name: name }).then(function () { done(); toast('Folder created'); load(false); }).catch(function (err) { done(err); });
          });
          break;
        case 'rename':
          ask('Rename file', key.split('/').pop(), 'Rename', function (name, done) {
            api('fbRename', { key: key, name: name }).then(function () { done(); toast('Renamed'); load(false); }).catch(function (err) { done(err); });
          });
          break;
        case 'prompt-ok':
          var v = $('mzp-prompt-input').value.trim(), msg = $('mzp-prompt-msg');
          if (!v || v.indexOf('/') !== -1) { msg.textContent = 'Please enter a name without "/".'; msg.className = 'mzp-modal-msg is-error'; return; }
          busy(t, true);
          promptCb(v, function (err) {
            busy(t, false);
            if (err) { msg.textContent = err.message; msg.className = 'mzp-modal-msg is-error'; } else { closeModals(); }
          });
          break;
        case 'delete': del([key]); break;
        case 'delete-sel': del(Object.keys(st.sel)); break;
        case 'clear-sel': st.sel = {}; updateSel(); render(); break;
        case 'download': download(key); break;
        case 'preview': openPreview(key); break;
        case 'preview-download': if (previewKey) { download(previewKey); } break;
        case 'share': openShare(key); break;
        case 'share-create':
          busy(t, true);
          var dl = $('mzp-share-download').checked;
          api('fbShare', { key: shareKey, ttl: shareTtl, download: dl ? 1 : 0 }).then(function (j) {
            $('mzp-share-url').textContent = j.url; $('mzp-share-url').title = j.url;
            $('mzp-share-exp').textContent = (dl ? 'Download link. ' : 'Opens in the browser (files the browser cannot show will download). ') + 'Expires ' + new Date(j.expires).toLocaleString() + '. Anyone with this link can access the file until then.';
            $('mzp-share-out').hidden = false;
            copyText(j.url);
          }).catch(function (err) { $('mzp-share-msg').textContent = err.message; $('mzp-share-msg').className = 'mzp-modal-msg is-error'; })
            .then(function () { busy(t, false); });
          break;
        case 'close-uploads':
          if (running || queue.length) { toast('Uploads are still running.', true); break; }
          $('mzp-uploads').hidden = true; $('mzp-uploads-list').innerHTML = ''; batchDone = batchTotal = batchFailed = 0;
          break;
      }
    }
    fb.addEventListener('click', onClick);
    portal.addEventListener('click', function (e) {
      if (e.target.closest('[data-fb]')) { onClick(e); }
      if (e.target.closest('#mzp-modal-preview [data-mzp="close-modal"]') || e.target.id === 'mzp-modal-preview') { clearPreview(); }
    });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') { clearPreview(); } });

    fb.querySelectorAll('.mzp-fb-sort').forEach(function (b) {
      b.addEventListener('click', function () {
        if (st.sort === b.dataset.sort) { st.dir = -st.dir; } else { st.sort = b.dataset.sort; st.dir = b.dataset.sort === 'name' ? 1 : -1; }
        render();
      });
    });

    window.addEventListener('beforeunload', function (e) { if (running || queue.length) { e.preventDefault(); e.returnValue = ''; } });

    /* lazy load when the tab is first shown */
    var pane = $('MzpFiles');
    function maybeLoad() { if (!st.loaded && pane && pane.classList.contains('active')) { load(false); } }
    if (pane) { new MutationObserver(maybeLoad).observe(pane, { attributes: true, attributeFilter: ['class'] }); }
    setTimeout(maybeLoad, 0);
  })();

})();
