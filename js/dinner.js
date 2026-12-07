/* Spin the Wheel: Local Dinner Picker (/games/dinner/).
   Picks are saved only in this browser (localStorage "fvdd.dinner.v1"). If My Fox Valley has a
   town ("fvdd.my") and the visitor has not picked one here yet, that town is preselected. */
(function () {
  'use strict';
  var cfgEl = document.getElementById('dinner-config');
  if (!cfgEl || !document.querySelector) return;
  var cfg;
  try { cfg = JSON.parse(cfgEl.textContent); } catch (e) { return; }
  var ALL = cfg.restaurants || [];
  var KEY = 'fvdd.dinner.v1', RECENT = 3, MAX_SEG = 12;
  var TOWN_NAMES = { batavia: 'Batavia', geneva: 'Geneva', stcharles: 'St. Charles' };
  var VIBE_NAMES = { casual: 'Casual', date: 'Date Night', kids: 'Kid-Friendly', patio: 'Patio' };
  var PRICE_WORDS = { '$': 'Inexpensive', '$$': 'Moderate', '$$$': 'Pricey', '$$$$': 'Splurge' };
  // Dark and light segments alternate so no two neighbors look alike.
  var COLORS = ['#0B3D5C', '#C9A227', '#8B3044', '#F3E7C7', '#1A6B7A', '#E0C45A', '#1B4F91', '#FFFCF7'];
  var LIGHT = { '#C9A227': 1, '#F3E7C7': 1, '#E0C45A': 1, '#FFFCF7': 1 };
  var $ = function (id) { return document.getElementById(id); };
  var svg = $('dn-wheel'), spinBtn = $('dn-spin'), againBtn = $('dn-again'), count = $('dn-count'), msg = $('dn-msg');
  var result = $('dn-result');
  var NS = 'http://www.w3.org/2000/svg';
  var rot = 0, busy = false, segs = [];
  // Re-read on each spin. styles.css sets `* { transition: none !important }` when
  // Reduce Motion is on, so the wheel transition must be set with setProperty(..., 'important')
  // or it jumps instead of spinning (pt980u).
  function prefersReduce() {
    return !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);
  }

  function load() {
    try { var s = JSON.parse(localStorage.getItem(KEY) || '{}'); return (s && typeof s === 'object') ? s : {}; } catch (e) { return {}; }
  }
  function save(s) { try { localStorage.setItem(KEY, JSON.stringify(s)); } catch (e) { /* private mode */ } }
  var state = load();
  if (!Array.isArray(state.recent)) state.recent = [];
  if (typeof state.town !== 'string' || (state.town && !TOWN_NAMES[state.town])) state.town = '';
  if (typeof state.vibe !== 'string' || (state.vibe && !VIBE_NAMES[state.vibe])) state.vibe = '';
  if (!state.townSet) {
    try {
      var my = JSON.parse(localStorage.getItem('fvdd.my') || 'null');
      if (my && TOWN_NAMES[my.town]) state.town = my.town;
    } catch (e) { /* ignore */ }
  }

  function matches() {
    return ALL.filter(function (r) {
      return (!state.town || r.town === state.town) && (!state.vibe || r.vibes.indexOf(state.vibe) >= 0);
    });
  }
  function shuffle(a) {
    for (var i = a.length - 1; i > 0; i--) { var j = Math.floor(Math.random() * (i + 1)); var t = a[i]; a[i] = a[j]; a[j] = t; }
    return a;
  }
  function short(name) { return name.length > 17 ? name.slice(0, 16).replace(/[\s,&+'’.-]+$/, '') + '…' : name; }

  function el(tag, attrs) {
    var n = document.createElementNS(NS, tag);
    for (var k in attrs) if (attrs.hasOwnProperty(k)) n.setAttribute(k, attrs[k]);
    return n;
  }
  function pt(deg, r) { var a = (deg - 90) * Math.PI / 180; return [r * Math.cos(a), r * Math.sin(a)]; }

  function draw(list) {
    segs = list;
    while (svg.firstChild) svg.removeChild(svg.firstChild);
    var n = list.length;
    if (!n) {
      svg.appendChild(el('circle', { cx: 0, cy: 0, r: 100, fill: '#E2DDD4' }));
      return;
    }
    var step = 360 / n;
    var palette = COLORS.slice();
    list.forEach(function (r, i) {
      var g = el('g', { 'class': 'dn-seg', 'data-id': r.id });
      var color = palette[i % palette.length];
      if (n > 1 && i === n - 1 && color === palette[0]) color = palette[2]; // last segment touches the first
      if (LIGHT[color]) g.setAttribute('class', 'dn-seg dn-seg--light');
      if (n === 1) {
        g.appendChild(el('circle', { cx: 0, cy: 0, r: 100, fill: color }));
      } else {
        var a = pt(i * step, 100), b = pt((i + 1) * step, 100);
        g.appendChild(el('path', { d: 'M0 0 L' + a[0].toFixed(2) + ' ' + a[1].toFixed(2) + ' A100 100 0 ' + (step > 180 ? 1 : 0) + ' 1 ' + b[0].toFixed(2) + ' ' + b[1].toFixed(2) + ' Z', fill: color }));
      }
      var mid = i * step + step / 2;
      var fs = n <= 4 ? 9 : n <= 8 ? 8 : 7;
      var t = el('text', { x: 58, y: 0, 'text-anchor': 'middle', 'dominant-baseline': 'central', 'font-size': fs,
                           transform: 'rotate(' + (mid - 90).toFixed(2) + ')' });
      t.textContent = short(r.name);
      g.appendChild(t);
      svg.appendChild(g);
    });
  }

  function preview() {
    var list = matches();
    var pick = shuffle(list.slice()).slice(0, MAX_SEG);
    draw(pick);
    return list;
  }

  function label(list) {
    var n = list.length;
    while (count.firstChild) count.removeChild(count.firstChild);
    count.classList.toggle('is-empty', !n);
    if (n) {
      count.appendChild(document.createTextNode(n + (n === 1 ? ' place' : ' places') + ' in the mix' +
        (n > MAX_SEG ? ' (the wheel shows ' + MAX_SEG + ' at a time)' : '')));
    } else {
      var t = (state.town ? TOWN_NAMES[state.town] : 'Any town') + ' + ' + VIBE_NAMES[state.vibe];
      count.appendChild(document.createTextNode('No picks match ' + t + ' yet. Try widening it:'));
      var b = document.createElement('button');
      b.type = 'button'; b.className = 'dn-widen'; b.textContent = state.town ? 'Any Town' : 'Any Vibe';
      b.addEventListener('click', function () { if (state.town) state.town = ''; else state.vibe = ''; state.townSet = true; commit(); });
      count.appendChild(b);
    }
    spinBtn.disabled = !n || busy;
  }

  function syncChips() {
    Array.prototype.forEach.call(document.querySelectorAll('[data-town]'), function (b) {
      b.setAttribute('aria-pressed', b.getAttribute('data-town') === state.town ? 'true' : 'false');
    });
    Array.prototype.forEach.call(document.querySelectorAll('[data-vibe]'), function (b) {
      b.setAttribute('aria-pressed', b.getAttribute('data-vibe') === state.vibe ? 'true' : 'false');
    });
  }

  function commit() {
    save(state);
    syncChips();
    label(preview());
    msg.textContent = '';
  }

  function choose(list) {
    var fresh = list.filter(function (r) { return state.recent.indexOf(r.id) < 0; });
    if (!fresh.length) fresh = list.filter(function (r) { return r.id !== state.recent[0]; });
    if (!fresh.length) fresh = list;
    return fresh[Math.floor(Math.random() * fresh.length)];
  }

  function show(r) {
    $('dn-kicker').textContent = state.vibe ? VIBE_NAMES[state.vibe] + ' Pick' : 'Tonight’s Pick';
    $('dn-name').textContent = r.name;
    $('dn-meta').textContent = r.townName + ' · ' + r.cuisine + ' · ' + r.price;
    $('dn-meta').setAttribute('aria-label', r.townName + ', ' + r.cuisine + ', price ' + (PRICE_WORDS[r.price] || r.price));
    $('dn-blurb').textContent = r.blurb;
    $('dn-addr').textContent = r.address;
    var tags = $('dn-tags');
    while (tags.firstChild) tags.removeChild(tags.firstChild);
    r.vibes.forEach(function (v) {
      var li = document.createElement('li');
      li.textContent = v === 'patio' ? 'Patio (Seasonal)' : VIBE_NAMES[v];
      tags.appendChild(li);
    });
    var menu = $('dn-menu'), site = $('dn-site'), acts = menu.parentNode;
    if (r.menu) { menu.href = r.menu; menu.textContent = 'View Menu'; site.hidden = false; site.href = r.site; acts.classList.remove('is-two'); }
    else { menu.href = r.site; menu.textContent = 'Website'; site.hidden = true; acts.classList.add('is-two'); }
    menu.setAttribute('aria-label', (r.menu ? 'View menu for ' : 'Website for ') + r.name + ' (opens in a new tab)');
    site.setAttribute('aria-label', 'Website for ' + r.name + ' (opens in a new tab)');
    $('dn-dir').href = r.maps;
    $('dn-dir').setAttribute('aria-label', 'Directions to ' + r.name + ' (opens in a new tab)');
    result.hidden = false;
    result.classList.remove('is-new');
    void result.offsetWidth;
    result.classList.add('is-new');
    msg.textContent = 'The wheel landed on ' + r.name + ' in ' + r.townName + '.';
  }

  function inView(node) {
    var b = node.getBoundingClientRect();
    return b.top >= 0 && b.bottom <= (window.innerHeight || document.documentElement.clientHeight);
  }


  function rotorEl() {
    var r = $('dn-rotor');
    if (r) return r;
    r = document.createElement('div');
    r.className = 'dn-wheel__rotor';
    r.id = 'dn-rotor';
    svg.parentNode.insertBefore(r, svg);
    r.appendChild(svg);
    return r;
  }

  function spin() {
    if (busy) return;
    var list = matches();
    if (!list.length) { label(list); return; }
    var winner = choose(list);
    var others = shuffle(list.filter(function (r) { return r.id !== winner.id; })).slice(0, MAX_SEG - 1);
    var wheel = shuffle(others.concat([winner]));
    draw(wheel);
    var n = wheel.length, idx = wheel.indexOf(winner), step = 360 / n;
    var jitter = n > 1 ? (Math.random() - 0.5) * step * 0.6 : 0;
    var target = (360 - (idx * step + step / 2 + jitter)) % 360;
    if (target < 0) target += 360;
    var cur = ((rot % 360) + 360) % 360;
    var delta = (target - cur + 360) % 360;
    // CSS rotate on an <svg> is often interpolated as a matrix, which cannot
    // represent full revolutions — the wheel only crawled to the leftover
    // (often one slice). Rotate an HTML wrapper and accumulate turns.
    var reduce = prefersReduce();
    var from = rot;
    // 4–6 full turns normally; 2 turns in 1.8s when Reduce Motion is on (still a visible spin).
    var turns = reduce ? 2 : 4 + Math.floor(Math.random() * 3);
    rot = from + turns * 360 + delta;
    var duration = reduce ? 1800 : 4200; // 1.8 s short spin, or 4.2 s ease-out
    busy = true;
    spinBtn.disabled = true; againBtn.disabled = true;
    $('dn-wheel-wrap').setAttribute('aria-busy', 'true');
    msg.textContent = 'Spinning…';
    var wrap = $('dn-wheel-wrap');
    if (!inView(wrap) && wrap.scrollIntoView) wrap.scrollIntoView({ behavior: reduce ? 'auto' : 'smooth', block: 'center' });
    var done = false;
    function finish() {
      if (done) return; done = true;
      busy = false;
      $('dn-wheel-wrap').removeAttribute('aria-busy');
      Array.prototype.forEach.call(svg.querySelectorAll('.dn-seg'), function (g) {
        if (g.getAttribute('data-id') === winner.id) g.setAttribute('class', g.getAttribute('class') + ' is-win');
      });
      state.recent = [winner.id].concat(state.recent.filter(function (id) { return id !== winner.id; })).slice(0, RECENT);
      save(state);
      show(winner);
      spinBtn.disabled = false; againBtn.disabled = false;
      if (result.scrollIntoView && !inView(result)) result.scrollIntoView({ behavior: reduce ? 'auto' : 'smooth', block: 'nearest' });
      try { result.focus({ preventScroll: true }); } catch (e) { result.focus(); }
    }
    var rotor = rotorEl();
    var ease = 'transform ' + (duration / 1000) + 's cubic-bezier(0.17, 0.67, 0.12, 0.99)';
    rotor.classList.remove('is-spinning');
    // 'important' is required to beat styles.css `transition: none !important` under Reduce Motion.
    rotor.style.setProperty('transition', 'none', 'important');
    rotor.style.transform = 'rotate(' + from.toFixed(2) + 'deg)';
    void rotor.offsetWidth;
    rotor.style.setProperty('transition', ease, 'important');
    rotor.classList.add('is-spinning');
    rotor.style.transform = 'rotate(' + rot.toFixed(2) + 'deg)';
    rotor.addEventListener('transitionend', function te(ev) { if (ev.propertyName === 'transform') { rotor.removeEventListener('transitionend', te); finish(); } });
    setTimeout(finish, duration + 400);
  }

  Array.prototype.forEach.call(document.querySelectorAll('[data-town]'), function (b) {
    b.addEventListener('click', function () { if (busy) return; state.town = b.getAttribute('data-town'); state.townSet = true; commit(); });
  });
  Array.prototype.forEach.call(document.querySelectorAll('[data-vibe]'), function (b) {
    b.addEventListener('click', function () {
      if (busy) return;
      var v = b.getAttribute('data-vibe');
      state.vibe = state.vibe === v ? '' : v;
      commit();
    });
  });
  spinBtn.addEventListener('click', spin);
  againBtn.addEventListener('click', spin);
  commit();
})();

/* Suggest a Restaurant: inline disclosure form (aria-expanded; Esc or Cancel closes). ES5. */
(function () {
  'use strict';
  var toggle = document.getElementById('dn-sg-toggle');
  var panel = document.getElementById('dn-sg-panel');
  var form = document.getElementById('dn-sg-form');
  if (!toggle || !panel || !form) return;
  var msg = document.getElementById('dn-sg-msg');
  var cancel = document.getElementById('dn-sg-cancel');
  var thanks = null;
  var sending = false;
  function stamp() { if (form.started) form.started.value = String(Date.now()); }
  function setMsg(text, ok) { msg.textContent = text || ''; msg.className = 'dn-sg__msg' + (text ? (ok ? ' is-ok' : ' is-error') : ''); }
  function clearThanks() { if (thanks && thanks.parentNode) thanks.parentNode.removeChild(thanks); thanks = null; }
  function open() {
    clearThanks();
    panel.hidden = false;
    panel.classList.remove('is-anim'); void panel.offsetWidth; panel.classList.add('is-anim');
    toggle.setAttribute('aria-expanded', 'true');
    stamp();
    var first = document.getElementById('dn-sg-name');
    try { first.focus({ preventScroll: true }); } catch (e) { first.focus(); }
    if (panel.scrollIntoView) {
      var r = panel.getBoundingClientRect();
      if (r.top < 0 || r.top > (window.innerHeight || 600) * 0.6) panel.scrollIntoView({ behavior: 'smooth', block: 'start' });
    }
  }
  function close(focusBack) {
    panel.hidden = true;
    toggle.setAttribute('aria-expanded', 'false');
    if (focusBack) toggle.focus();
  }
  toggle.addEventListener('click', function () { if (panel.hidden) open(); else close(false); });
  cancel.addEventListener('click', function () { setMsg(''); close(true); });
  panel.addEventListener('keydown', function (e) { if (e.key === 'Escape' || e.key === 'Esc') { e.preventDefault(); close(true); } });

  var BAD = /(^|[^a-z])(fuck\w*|shit\w*|bitch\w*|cunt|dick|pussy|porn\w*|nude\w*|naked|xxx|sexy|onlyfans|strip club|trump|biden|maga|democrats?|republicans?)([^a-z]|$)/i;
  function invalid(el, text) { el.setAttribute('aria-invalid', 'true'); setMsg(text, false); try { el.focus(); } catch (e) {} return false; }
  function validate() {
    Array.prototype.forEach.call(form.querySelectorAll('[aria-invalid]'), function (el) { if (el.name !== 'legal_agree') el.removeAttribute('aria-invalid'); });
    var name = form.restaurant.value.replace(/\s+/g, ' ').trim();
    if (name.length < 2) return invalid(form.restaurant, 'Please enter the restaurant name.');
    if (!form.town.value) return invalid(form.town, 'Please choose a town: Batavia, Geneva or St. Charles.');
    var link = form.link.value.trim();
    if (link && !/^(https?:\/\/)?[^\s.]+\.[^\s]{2,}$/i.test(link)) return invalid(form.link, 'Please enter a valid website or Google Maps link, or leave it blank.');
    var em = form.submitter_email.value.trim();
    if (em && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(em)) return invalid(form.submitter_email, 'Please enter a valid email, or leave it blank.');
    var all = [name, form.address.value, form.cuisine.value, form.why.value, form.submitter_name.value, link].join(' ');
    if (BAD.test(all)) return invalid(form.why, 'Please keep it family friendly and leave politics out, then try again.');
    return true;
  }
  form.addEventListener('submit', function (e) {
    e.preventDefault();
    if (sending) return;
    var agree = form.querySelector('.legal-agree__input');
    if (agree && !agree.checked) return; // legal-consent.js shows its own error
    if (!validate()) return;
    if (!window.fetch || !window.FormData) { form.submit(); return; }
    sending = true;
    var btn = form.querySelector('button[type="submit"]');
    btn.disabled = true; setMsg('Saving…', true);
    fetch(form.action, { method: 'POST', body: new FormData(form), headers: { Accept: 'application/json' }, credentials: 'same-origin' })
      .then(function (r) { return r.json().catch(function () { return { ok: false, message: 'Something went wrong. Please try again.' }; }); })
      .then(function (d) {
        if (d && d.ok) {
          form.reset(); setMsg('');
          close(false);
          thanks = document.createElement('p');
          thanks.className = 'dn-sg-thanks'; thanks.setAttribute('role', 'status'); thanks.setAttribute('tabindex', '-1');
          thanks.textContent = d.message || "Thanks! We'll check it out and add it to the wheel.";
          panel.parentNode.insertBefore(thanks, panel.nextSibling);
          try { thanks.focus({ preventScroll: true }); } catch (e) { thanks.focus(); }
        } else {
          setMsg((d && (d.message || d.error)) || 'Your suggestion could not be saved. Please try again.', false);
        }
      })
      .catch(function () { setMsg('Network problem. Please try again.', false); })
      .then(function () { sending = false; btn.disabled = false; stamp(); });
  });
})();
