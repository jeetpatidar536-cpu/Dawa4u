/* dawa4u pharmacy dashboard: light/dark switch, live order counts, a chime for new orders. */
(function () {
  var cfg = window.d4uPh || {};
  var root = document.documentElement;

  /* ---------- light / dark (same setting as the website) ---------- */
  var KEY = 'd4u-theme', ORDER = ['auto', 'light', 'dark'];
  function applyTheme(m) {
    var light = m === 'light' || (m === 'auto' && window.matchMedia && matchMedia('(prefers-color-scheme: light)').matches);
    root.setAttribute('data-theme', light ? 'light' : 'dark');
    root.setAttribute('data-theme-mode', m);
  }
  document.addEventListener('click', function (e) {
    var b = e.target.closest && e.target.closest('.d4p-theme');
    if (!b) return;
    var m = 'auto';
    try { m = localStorage.getItem(KEY) || 'auto'; } catch (x) {}
    m = ORDER[(ORDER.indexOf(m) + 1) % ORDER.length];
    try { localStorage.setItem(KEY, m); } catch (x) {}
    applyTheme(m);
  });

  /* ---------- copy buttons (API key, address, message) ---------- */
  document.addEventListener('click', function (e) {
    var b = e.target.closest && e.target.closest('[data-copy]');
    if (!b) return;
    var text = b.getAttribute('data-copy'), label = b.textContent;
    function done(ok) { b.textContent = ok ? 'Copied ✓' : 'Select and copy'; setTimeout(function () { b.textContent = label; }, 1800); }
    if (navigator.clipboard && window.isSecureContext) {
      navigator.clipboard.writeText(text).then(function () { done(true); }, function () { done(false); });
    } else {
      var t = document.createElement('textarea');
      t.value = text; t.setAttribute('readonly', ''); t.style.position = 'fixed'; t.style.opacity = '0';
      document.body.appendChild(t); t.select();
      var ok = false; try { ok = document.execCommand('copy'); } catch (x) {}
      document.body.removeChild(t); done(ok);
    }
  });

  /* ---------- Billing software screen: software picker, drop-to-upload ---------- */
  (function () {
    var SW = 'd4u-billsw', btns = document.querySelectorAll('[data-d4p-sw]');
    function pick(k) {
      if (!document.querySelector('[data-d4p-swtext="' + k + '"]')) return;
      Array.prototype.forEach.call(btns, function (b) { var on = b.getAttribute('data-d4p-sw') === k; b.classList.toggle('on', on); b.setAttribute('aria-pressed', on ? 'true' : 'false'); });
      Array.prototype.forEach.call(document.querySelectorAll('[data-d4p-swtext]'), function (p) { p.hidden = p.getAttribute('data-d4p-swtext') !== k; });
    }
    if (btns.length) {
      try { var saved = localStorage.getItem(SW); if (saved) pick(saved); } catch (x) {}
      Array.prototype.forEach.call(btns, function (b) {
        b.addEventListener('click', function () { var k = b.getAttribute('data-d4p-sw'); pick(k); try { localStorage.setItem(SW, k); } catch (x) {} });
      });
    }
    Array.prototype.forEach.call(document.querySelectorAll('.d4p-drop'), function (zone) {
      var input = zone.querySelector('input[type=file]'), big = zone.querySelector('.d4p-drop__big');
      if (!input) return;
      ['dragenter', 'dragover'].forEach(function (ev) { zone.addEventListener(ev, function () { zone.classList.add('is-over'); }); });
      ['dragleave', 'drop'].forEach(function (ev) { zone.addEventListener(ev, function () { zone.classList.remove('is-over'); }); });
      input.addEventListener('change', function () {
        if (!input.files || !input.files.length) return;
        zone.classList.add('is-busy');
        if (big) big.textContent = 'Uploading ' + input.files[0].name + '…';
        input.form.submit();
      });
    });
  })();

  /* ---------- Item codes: choosing "another medicine" clears the radio, and back ---------- */
  document.addEventListener('change', function (e) {
    var t = e.target, box = t.closest && t.closest('.d4p-codes__item');
    if (!box) return;
    if (t.tagName === 'SELECT' && t.value) Array.prototype.forEach.call(box.querySelectorAll('input[type=radio]'), function (r) { r.checked = false; });
    if (t.type === 'radio') { var s = box.querySelector('select'); if (s) s.value = ''; }
  });

  if (!cfg.poll || !cfg.counts) return;

  /* ---------- typing protection: never reload over a half-filled form ---------- */
  var lastInput = 0;
  document.addEventListener('input', function (e) {
    lastInput = Date.now();
    var f = e.target.closest && e.target.closest('form');
    if (f) f.classList.add('d4u-dirty');
  });
  function busy() {
    var a = document.activeElement;
    return Date.now() - lastInput < 60000 ||
      document.querySelector('form.d4u-dirty, details[open], [data-d4p-stay]') ||
      Array.prototype.some.call(document.querySelectorAll('video'), function (v) { return !v.paused; }) ||
      (a && /^(INPUT|SELECT|TEXTAREA)$/.test(a.tagName));
  }

  /* ---------- chime (sound starts working after the first tap on the page) ---------- */
  var ctx = null;
  function unlock() {
    try {
      if (!ctx) ctx = new (window.AudioContext || window.webkitAudioContext)();
      if (ctx.state === 'suspended') ctx.resume();
    } catch (x) {}
  }
  document.addEventListener('pointerdown', unlock, { once: false, passive: true });
  function chime() {
    unlock();
    if (!ctx) return;
    [[880, 0], [1320, 0.18]].forEach(function (n) {
      var o = ctx.createOscillator(), g = ctx.createGain(), t = ctx.currentTime + n[1];
      o.type = 'sine'; o.frequency.value = n[0];
      g.gain.setValueAtTime(0.0001, t);
      g.gain.exponentialRampToValueAtTime(0.25, t + 0.02);
      g.gain.exponentialRampToValueAtTime(0.0001, t + 0.35);
      o.connect(g); g.connect(ctx.destination); o.start(t); o.stop(t + 0.4);
    });
  }

  /* ---------- live counts ---------- */
  var seen = cfg.counts, banner = document.getElementById('d4p-new'), text = document.getElementById('d4p-new-text'), go = document.getElementById('d4p-new-go'), target = location.href;
  function setBadges(c) {
    ['rx', 'pack', 'requests', 'rider'].forEach(function (k) {
      document.querySelectorAll('[data-count="' + k + '"]').forEach(function (b) {
        b.textContent = c[k]; b.hidden = !c[k];
      });
      document.querySelectorAll('[data-count="' + k + '-tile"]').forEach(function (b) { b.textContent = c[k]; });
    });
    document.title = (c.action ? '(' + c.action + ') ' : '') + 'Pharmacy · dawa4u';
  }
  function check() {
    fetch(cfg.poll, { credentials: 'same-origin', cache: 'no-store' })
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(function (res) {
        if (!res || !res.success) return;
        var c = res.data, grew = null;
        ['rx', 'requests', 'pack'].forEach(function (k) { if (c[k] > seen[k] && !grew) grew = k; });
        var changed = ['rx', 'pack', 'requests', 'rider'].some(function (k) { return c[k] !== seen[k]; });
        setBadges(c);
        if (grew) {
          chime();
          var words = { rx: 'New prescription to check', requests: 'New prescription request', pack: 'New order to pack' };
          text.textContent = words[grew];
          target = cfg.urls[grew] || location.href;
          banner.hidden = false;
        }
        seen = c;
        if (changed && !busy()) setTimeout(function () { if (busy()) return; if (grew) location.href = target; else location.reload(); }, grew ? 4000 : 0);
      })
      .catch(function () {});
  }
  if (go) go.addEventListener('click', function () { location.href = target; });
  setInterval(check, 20000);
  document.addEventListener('visibilitychange', function () { if (!document.hidden) check(); });
})();

/* ---------- live AI panel on Item codes: updates every 2 seconds while the AI checks the stock file ---------- */
(function () {
  var box = document.querySelector('.d4p-live[data-live]');
  if (!box || !window.fetch) return;
  var url = box.getAttribute('data-live'), bar = box.querySelector('.d4p-live__bar i'), state = box.querySelector('.d4p-live__state'),
    title = box.querySelector('.d4p-live__title'), model = box.querySelector('.d4p-live__model'), feed = box.querySelector('.d4p-live__feed'),
    seenLines = {}, wasLeft = null, timer = null;
  function fmt(n) { return (n || 0).toLocaleString('en-IN'); }
  function dur(s) { s = Math.max(0, Math.round(s)); return s < 60 ? s + ' sec' : Math.floor(s / 60) + ' min ' + (s % 60 ? (s % 60) + ' sec' : ''); }
  function ago(s) { return s < 5 ? 'now' : s < 60 ? s + 's ago' : Math.floor(s / 60) + 'm ago'; }
  function el(tag, cls, text) { var e = document.createElement(tag); if (cls) e.className = cls; if (text != null) e.textContent = text; return e; }
  function draw(d) {
    box.classList.toggle('is-waiting', d.state === 'waiting');
    box.classList.toggle('is-done', d.state === 'done');
    ['done', 'left', 'linked', 'added', 'web', 'check'].forEach(function (k) {
      var b = box.querySelector('[data-k="' + k + '"]');
      if (b) b.textContent = fmt(d[k]);
    });
    bar.style.width = (d.items ? Math.round(100 * (d.items - d.left) / d.items) : 100) + '%';
    model.textContent = d.model + (d.google ? ' · Google Search on' : '');
    if (d.state === 'done') {
      title.textContent = 'AI finished checking your stock';
      state.textContent = 'All lines checked' + (d.secs ? ' in ' + dur(d.secs) : '') + '. ' + fmt(d.linked) + ' linked, ' + fmt(d.added) + ' added new' + (d.check ? ', ' + fmt(d.check) + ' left for you to check.' : '.');
    } else if (d.state === 'waiting') {
      title.textContent = 'AI is waiting';
      state.textContent = (d.error || 'The AI service did not answer.') + (d.retry ? ' Next try in ' + d.retry + ' sec.' : ' Trying again now…') + ' ' + fmt(d.left) + ' lines waiting.';
    } else {
      title.textContent = 'AI is checking your stock';
      state.textContent = (d.now ? 'Checking ' + fmt(d.now) + ' lines right now' + (d.google ? ' on Google' : '') + ' · ' : '') + fmt(d.left) + ' lines left' +
        (d.perMin ? ' · ' + fmt(d.perMin) + ' lines a minute' : '') + (d.eta != null ? ' · about ' + dur(d.eta) + ' to go' : '');
    }
    var fresh = {};
    feed.textContent = '';
    (d.feed || []).forEach(function (f) {
      var key = f.line + '|' + f.text, li = el('li', 'is-' + f.kind + (seenLines[key] ? '' : ' is-fresh'));
      li.appendChild(el('b', '', f.line)); li.appendChild(el('span', '', f.text)); li.appendChild(el('em', '', ago(f.ago)));
      feed.appendChild(li); fresh[key] = 1;
    });
    seenLines = fresh;
    if (wasLeft && !d.left && d.state === 'done') { // just finished: show the new lists
      setTimeout(function () { if (!document.querySelector('form.d4u-dirty')) location.reload(); }, 4000);
    }
    wasLeft = d.left;
  }
  function tick() {
    if (document.hidden) return;
    fetch(url, { credentials: 'same-origin', cache: 'no-store' })
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(function (res) { if (res && res.success) draw(res.data); })
      .catch(function () {});
  }
  tick();
  timer = setInterval(tick, 2000);
  document.addEventListener('visibilitychange', function () { if (!document.hidden) tick(); });
})();
