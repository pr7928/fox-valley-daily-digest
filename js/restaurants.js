/* Fox Valley Daily Digest: Restaurant Directory (/restaurants/). Filters, open-now (Central time), closed handling
   (CLOSED ribbon for 30 days after closed_on, then hidden), Restaurant Week badges/countdowns, shared map, suggest form. */
(function () {
  'use strict';
  var root = document.querySelector('[data-rd-page]');
  if (!root) return;
  var KEEP = parseInt(root.getAttribute('data-keep-days') || '30', 10);
  var list = root.querySelector('[data-rd-list]');
  var cards = Array.prototype.slice.call(root.querySelectorAll('[data-rd-card]'));
  var statusEl = root.querySelector('[data-rd-status]');
  var emptyEl = root.querySelector('[data-rd-empty]');
  var search = root.querySelector('[data-rd-search]');
  var clearBtn = root.querySelector('[data-rd-search-clear]');
  var selCuisine = root.querySelector('[data-rd-cuisine]');
  var selType = root.querySelector('[data-rd-type]');
  var selSort = root.querySelector('[data-rd-sort]');
  var btnOpen = root.querySelector('[data-rd-opennow]');
  var btnHide = root.querySelector('[data-rd-hideclosed]');
  var DAYS = ['sun', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat'];
  var TOWN_ORDER = { 'batavia': 0, 'geneva': 1, 'st-charles': 2 };
  var state = { town: 'all', price: 0, feats: {}, q: '', cuisine: '', type: '', open: false, hide: false, sort: 'az' };

  /* Central time "now": weekday index, minutes since midnight, and ISO date. */
  function central() {
    var d = new Date();
    try {
      var parts = new Intl.DateTimeFormat('en-US', { timeZone: 'America/Chicago', year: 'numeric', month: '2-digit', day: '2-digit',
        weekday: 'short', hour: '2-digit', minute: '2-digit', hourCycle: 'h23' }).formatToParts(d);
      var o = {};
      parts.forEach(function (p) { o[p.type] = p.value; });
      var wd = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'].indexOf(o.weekday);
      return { wd: wd, min: (parseInt(o.hour, 10) % 24) * 60 + parseInt(o.minute, 10), iso: o.year + '-' + o.month + '-' + o.day };
    } catch (e) {
      return { wd: d.getDay(), min: d.getHours() * 60 + d.getMinutes(), iso: d.toISOString().slice(0, 10) };
    }
  }
  function isoDays(a, b) { return Math.round((Date.parse(b + 'T12:00:00Z') - Date.parse(a + 'T12:00:00Z')) / 86400000); }

  function parseHours(s) {
    var h = {};
    if (!s) return null;
    s.split(';').forEach(function (part) {
      var kv = part.split('=');
      if (kv.length !== 2) return;
      h[kv[0]] = kv[1] ? kv[1].split(',').map(function (r) { var ab = r.split('-'); return [+ab[0], +ab[1]]; }) : [];
    });
    return h;
  }
  /* true / false / null (unknown). Ranges that run past midnight carry end > 1440. */
  function openAt(h, now) {
    if (!h) return null;
    var today = DAYS[now.wd], yest = DAYS[(now.wd + 6) % 7];
    if (!(today in h) && !(yest in h)) return null;
    var i, r;
    var t = h[today] || [];
    for (i = 0; i < t.length; i++) { r = t[i]; if (now.min >= r[0] && now.min < r[1]) return true; }
    var y = h[yest] || [];
    for (i = 0; i < y.length; i++) { r = y[i]; if (r[1] > 1440 && now.min + 1440 < r[1]) return true; }
    return (today in h) ? false : null;
  }

  var now = central();
  cards.forEach(function (c) {
    c._h = parseHours(c.getAttribute('data-h'));
    c._closed = c.getAttribute('data-status') === 'closed';
    c._gone = false;
    var co = c.getAttribute('data-closed-on');
    if (c._closed && co && isoDays(co, now.iso) > KEEP) { c._gone = true; c.hidden = true; }
    c._feat = (c.getAttribute('data-feat') || '').split(' ');
    c._cuis = (c.getAttribute('data-cuisines') || '').split('|');
  });

  function markOpen() {
    now = central();
    cards.forEach(function (c) {
      c._open = c._closed || c.getAttribute('data-status') === 'temp_closed' ? false : openAt(c._h, now);
      var chip = c.querySelector('[data-rd-open]');
      if (!chip) return;
      if (c._open === null) { chip.hidden = true; return; }
      chip.hidden = false;
      chip.textContent = c._open ? 'Open now' : 'Closed now';
      chip.classList.toggle('is-shut', !c._open);
    });
  }

  /* Restaurant Week badges only during the event window; countdowns update by date. */
  function rwUpdate() {
    var iso = central().iso;
    Array.prototype.forEach.call(document.querySelectorAll('[data-rd-rw-badge]'), function (b) {
      b.hidden = !(iso >= b.getAttribute('data-start') && iso <= b.getAttribute('data-end'));
    });
    Array.prototype.forEach.call(document.querySelectorAll('[data-rd-countdown]'), function (el) {
      var s = el.getAttribute('data-start'), e = el.getAttribute('data-end');
      var d = isoDays(iso, s);
      if (iso > e) el.textContent = 'Ended';
      else if (d <= 0) el.textContent = 'On now';
      else el.textContent = 'Starts in ' + d + (d === 1 ? ' day' : ' days');
    });
  }

  function norm(s) { return (s || '').toLowerCase().normalize ? (s || '').toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '') : (s || '').toLowerCase(); }

  function matches(c) {
    if (c._gone) return false;
    if (state.hide && c._closed) return false;
    if (state.town !== 'all' && c.getAttribute('data-town') !== state.town) return false;
    if (state.price && +c.getAttribute('data-price') !== state.price) return false;
    if (state.cuisine && c._cuis.indexOf(state.cuisine) < 0) return false;
    if (state.type && c.getAttribute('data-type') !== state.type) return false;
    for (var f in state.feats) { if (state.feats[f] && c._feat.indexOf(f) < 0) return false; }
    if (state.open && c._open !== true) return false;
    if (state.q) {
      var text = c._text || (c._text = norm(c.textContent + ' ' + c.getAttribute('data-cuisines')));
      var words = state.q.split(/\s+/);
      for (var i = 0; i < words.length; i++) { if (words[i] && text.indexOf(words[i]) < 0) return false; }
    }
    return true;
  }

  function sortCards() {
    var arr = cards.slice();
    arr.sort(function (a, b) {
      if (a._closed !== b._closed) return a._closed ? 1 : -1;
      if (state.sort === 'town') {
        var t = TOWN_ORDER[a.getAttribute('data-town')] - TOWN_ORDER[b.getAttribute('data-town')];
        if (t) return t;
      } else if (state.sort === 'open') {
        var oa = a._open === true ? 0 : (a._open === null ? 1 : 2), ob = b._open === true ? 0 : (b._open === null ? 1 : 2);
        if (oa !== ob) return oa - ob;
      }
      var na = a.getAttribute('data-name').replace(/^the\s+/, ''), nb = b.getAttribute('data-name').replace(/^the\s+/, '');
      return na < nb ? -1 : (na > nb ? 1 : 0);
    });
    arr.forEach(function (c) { list.appendChild(c); });
  }

  var shown = [];
  function apply() {
    shown = [];
    cards.forEach(function (c) { var ok = matches(c); c.hidden = !ok; if (ok) shown.push(c); });
    var total = cards.filter(function (c) { return !c._gone && !c._closed; }).length;
    var closedShown = shown.filter(function (c) { return c._closed; }).length;
    var filtered = state.town !== 'all' || state.price || state.cuisine || state.type || state.open || state.q || Object.keys(state.feats).some(function (k) { return state.feats[k]; });
    var n = shown.length;
    var msg = filtered ? ('Showing ' + n + ' of ' + total + ' places') : ('Showing all ' + total + ' places');
    if (closedShown) msg += ' (plus ' + closedShown + ' recently closed, shown last)';
    if (state.open) msg += ' open right now';
    statusEl.textContent = msg + '.';
    if (closedShown && !filtered) statusEl.textContent = 'Showing all ' + total + ' places, plus ' + closedShown + ' recently closed (shown last).';
    emptyEl.hidden = n > 0;
    updateMap();
  }

  /* ---- controls ---- */
  function pressGroup(attr, btn) {
    Array.prototype.forEach.call(root.querySelectorAll('[' + attr + ']'), function (b) { b.setAttribute('aria-pressed', b === btn ? 'true' : 'false'); });
  }
  root.addEventListener('click', function (e) {
    var b = e.target.closest ? e.target.closest('button') : null;
    if (!b || !root.contains(b)) return;
    if (b.hasAttribute('data-rd-town')) { state.town = b.getAttribute('data-rd-town'); pressGroup('data-rd-town', b); apply(); }
    else if (b.hasAttribute('data-rd-price')) { state.price = +b.getAttribute('data-rd-price'); pressGroup('data-rd-price', b); apply(); }
    else if (b.hasAttribute('data-rd-feat')) {
      var k = b.getAttribute('data-rd-feat'); state.feats[k] = !state.feats[k];
      b.setAttribute('aria-pressed', state.feats[k] ? 'true' : 'false'); apply();
    }
    else if (b === btnOpen) { markOpen(); state.open = !state.open; b.setAttribute('aria-pressed', state.open ? 'true' : 'false'); apply(); }
    else if (b === btnHide) { state.hide = !state.hide; b.setAttribute('aria-pressed', state.hide ? 'true' : 'false'); apply(); }
    else if (b.hasAttribute('data-rd-reset')) { reset(); }
    else if (b === clearBtn) { search.value = ''; state.q = ''; clearBtn.hidden = true; apply(); search.focus(); }
  });
  function reset() {
    state = { town: 'all', price: 0, feats: {}, q: '', cuisine: '', type: '', open: false, hide: false, sort: state.sort };
    search.value = ''; clearBtn.hidden = true; selCuisine.value = ''; selType.value = '';
    pressGroup('data-rd-town', root.querySelector('[data-rd-town="all"]'));
    pressGroup('data-rd-price', root.querySelector('[data-rd-price="0"]'));
    Array.prototype.forEach.call(root.querySelectorAll('[data-rd-feat]'), function (b) { b.setAttribute('aria-pressed', 'false'); });
    btnOpen.setAttribute('aria-pressed', 'false'); btnHide.setAttribute('aria-pressed', 'false');
    apply();
  }
  var qTimer = null;
  search.addEventListener('input', function () {
    clearBtn.hidden = !search.value;
    clearTimeout(qTimer);
    qTimer = setTimeout(function () { state.q = norm(search.value.trim()); apply(); }, 120);
  });
  var sf = root.querySelector('[data-rd-search-form]');
  if (sf) sf.addEventListener('submit', function (e) { e.preventDefault(); state.q = norm(search.value.trim()); apply(); });
  selCuisine.addEventListener('change', function () { state.cuisine = selCuisine.value; apply(); });
  selType.addEventListener('change', function () { state.type = selType.value; apply(); });
  selSort.addEventListener('change', function () { state.sort = selSort.value; if (state.sort === 'open') markOpen(); sortCards(); apply(); });

  /* Instant jumps (no smooth scroll) to cards from Restaurant Week lists; reveal the card if filtered out. */
  document.addEventListener('click', function (e) {
    var a = e.target.closest ? e.target.closest('a[data-rd-goto]') : null;
    if (!a) return;
    var id = (a.getAttribute('href') || '').slice(1);
    var el = document.getElementById(id);
    if (!el) return;
    if (el.hasAttribute('data-rd-card') && el.hidden && !el._gone) reset();
  });

  /* ---- map ---- */
  var mapWrap = document.getElementById('rd-map-wrap');
  var mapBtn = root.querySelector('[data-rd-map-toggle]');
  var map = null, layer = null;
  function esc(s) { return String(s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
  function initMap() {
    if (map || !window.L) return;
    map = L.map('rd-map', { scrollWheelZoom: false }).setView([41.8850, -88.3100], 12);
    L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: 19, attribution: '&copy; OpenStreetMap contributors' }).addTo(map);
    if (window.FVDDMapCtrlZoom) window.FVDDMapCtrlZoom(map, map.getContainer());
    layer = (L.markerClusterGroup ? L.markerClusterGroup({ showCoverageOnHover: false, maxClusterRadius: 40 }) : L.layerGroup()).addTo(map);
  }
  function updateMap() {
    if (!map || mapWrap.hidden) return;
    layer.clearLayers();
    var pts = [];
    shown.forEach(function (c) {
      var lat = parseFloat(c.getAttribute('data-lat')), lon = parseFloat(c.getAttribute('data-lon'));
      if (!isFinite(lat) || !isFinite(lon)) return;
      var nameEl = c.querySelector('.rd-card__name');
      var name = nameEl ? nameEl.textContent.replace(/\u2197.*$/, '').trim() : '';
      var cu = c.querySelector('.rd-card__cuisine');
      var m = L.marker([lat, lon], { title: name, alt: name });
      m.bindPopup('<div class="rd-pop"><strong>' + esc(name) + (c._closed ? ' (closed)' : '') + '</strong>' +
        (cu ? esc(cu.textContent) + '<br>' : '') + '<a href="#' + c.id + '" data-rd-goto>See listing</a></div>');
      layer.addLayer(m); pts.push([lat, lon]);
    });
    if (pts.length) map.fitBounds(pts, { padding: [24, 24], maxZoom: 16 });
  }
  function showMap(on) {
    mapWrap.hidden = !on;
    mapBtn.setAttribute('aria-expanded', on ? 'true' : 'false');
    mapBtn.textContent = on ? 'Hide Map' : 'Show Map';
    if (on) { initMap(); if (map) { map.invalidateSize(); updateMap(); } }
  }
  if (mapBtn) mapBtn.addEventListener('click', function () { showMap(mapWrap.hidden); });
  var mapJump = root.querySelector('[data-rd-map-jump]');
  if (mapJump) mapJump.addEventListener('click', function (e) {
    e.preventDefault(); showMap(true);
    var bar = root.querySelector('.rd-bar');
    if (bar && bar.scrollIntoView) bar.scrollIntoView({ block: 'start' });
  });

  /* ---- suggest / report form (posts to the Spin the Wheel suggestion API) ---- */
  var form = document.getElementById('rd-form');
  if (form) {
    var msg = form.querySelector('[data-rd-form-msg]');
    var sending = false;
    var stamp = function () { if (form.started) form.started.value = String(Date.now()); };
    stamp();
    var setMsg = function (t, ok) { msg.textContent = t || ''; msg.className = 'dn-sg__msg rd-form__msg' + (t ? (ok ? ' is-ok' : ' is-error') : ''); };
    var BAD = /(^|[^a-z])(fuck\w*|shit\w*|bitch\w*|cunt|dick|pussy|porn\w*|nude\w*|naked|xxx|sexy|onlyfans|strip club|trump|biden|maga|democrats?|republicans?)([^a-z]|$)/i;
    var invalid = function (el, t) { el.setAttribute('aria-invalid', 'true'); setMsg(t, false); try { el.focus(); } catch (e) {} return false; };
    var LABEL = { 'new': '[Directory: new place] ', 'change': '[Directory correction] ', 'closed': '[Directory correction: closed] ' };
    form.addEventListener('submit', function (e) {
      e.preventDefault();
      if (sending) return;
      Array.prototype.forEach.call(form.querySelectorAll('[aria-invalid]'), function (el) { if (el.name !== 'legal_agree') el.removeAttribute('aria-invalid'); });
      var name = form.restaurant.value.replace(/\s+/g, ' ').trim();
      if (name.length < 2) return invalid(form.restaurant, 'Please enter the restaurant name.');
      if (!form.town.value) return invalid(form.town, 'Please choose a town: Batavia, Geneva or St. Charles.');
      var link = form.link.value.trim();
      if (link && !/^(https?:\/\/)?[^\s.]+\.[^\s]{2,}$/i.test(link)) return invalid(form.link, 'Please enter a valid website or Google Maps link, or leave it blank.');
      var em = form.submitter_email.value.trim();
      if (em && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(em)) return invalid(form.submitter_email, 'Please enter a valid email, or leave it blank.');
      if (BAD.test([name, form.address.value, form.cuisine.value, form.why.value, form.submitter_name.value, link].join(' ')))
        return invalid(form.why, 'Please keep it family friendly and leave politics out, then try again.');
      var agree = form.querySelector('.legal-agree__input');
      if (agree && !agree.checked) return;
      if (!window.fetch || !window.FormData) { form.submit(); return; }
      var fd = new FormData(form);
      fd.set('why', (LABEL[form.rd_kind.value] || '') + form.why.value.trim());
      fd.delete('rd_kind');
      sending = true;
      var btn = form.querySelector('button[type="submit"]');
      btn.disabled = true; setMsg('Sending\u2026', true);
      fetch(form.action, { method: 'POST', body: fd, headers: { Accept: 'application/json' }, credentials: 'same-origin' })
        .then(function (r) { return r.json().catch(function () { return { ok: false }; }); })
        .then(function (d) {
          if (d && d.ok) { form.reset(); setMsg('Thanks! We\u2019ll check it and update the directory.', true); }
          else setMsg((d && (d.message || d.error)) || 'That could not be sent. Please try again.', false);
        })
        .catch(function () { setMsg('Network problem. Please try again.', false); })
        .then(function () { sending = false; btn.disabled = false; stamp(); });
    });
  }

  markOpen();
  rwUpdate();
  apply();
  setInterval(function () { markOpen(); rwUpdate(); if (state.open) apply(); }, 60000);
})();
