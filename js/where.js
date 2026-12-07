/* "Where in the Fox Valley?" daily photo game. One guess a day (localStorage),
   answer comes from /api/where.php only after the guess. */
(function () {
  'use strict';
  var cfgEl = document.getElementById('where-config');
  if (!cfgEl) return;
  var cfg;
  try { cfg = JSON.parse(cfgEl.textContent); } catch (e) { return; }

  var KEY = 'fvdd.where.v1';
  var $ = function (id) { return document.getElementById(id); };
  var msg = $('wg-msg');
  var busy = false;
  var map = null, guessMarker = null, answerMarker = null, line = null, guess = null;

  function load() {
    try {
      var s = JSON.parse(localStorage.getItem(KEY) || '{}');
      if (!s || typeof s !== 'object') s = {};
      if (!s.plays || typeof s.plays !== 'object') s.plays = {};
      return s;
    } catch (e) { return { plays: {} }; }
  }
  function save(s) { try { localStorage.setItem(KEY, JSON.stringify(s)); } catch (e) { /* private mode */ } }

  function dayNum(iso) { var p = iso.split('-'); return Date.UTC(+p[0], +p[1] - 1, +p[2]) / 86400000; }

  function stats(s) {
    var days = Object.keys(s.plays).filter(function (d) { return /^\d{4}-\d{2}-\d{2}$/.test(d); }).sort();
    var wins = 0, best = 0, run = 0, prev = null;
    days.forEach(function (d) {
      var p = s.plays[d];
      if (p.correct) {
        wins++;
        run = (prev !== null && dayNum(d) - dayNum(prev) === 1 && s.plays[prev].correct) ? run + 1 : 1;
        if (run > best) best = run;
      } else { run = 0; }
      prev = d;
    });
    // Current streak: consecutive wins ending today (or yesterday if today is not played yet).
    var cur = 0, t = dayNum(cfg.day);
    var start = s.plays[cfg.day] ? t : t - 1;
    for (var n = start; ; n--) {
      var iso = new Date(n * 86400000).toISOString().slice(0, 10);
      var p = s.plays[iso];
      if (p && p.correct) cur++; else break;
    }
    return { played: days.length, pct: days.length ? Math.round(100 * wins / days.length) : 0, streak: cur, best: Math.max(best, cur) };
  }

  function renderStats() {
    var st = stats(load());
    ['played', 'pct', 'streak', 'best'].forEach(function (k) {
      var el = document.querySelector('[data-stat="' + k + '"]');
      if (el) el.textContent = String(st[k]);
    });
    return st;
  }

  function setMsg(text, err) {
    msg.textContent = text || '';
    msg.classList.toggle('is-error', !!err);
  }

  /* ---------- tabs ---------- */
  var tabs = [$('wg-tab-choice'), $('wg-tab-map')];
  function selectTab(i, focus) {
    tabs.forEach(function (t, j) {
      var on = i === j;
      t.setAttribute('aria-selected', on ? 'true' : 'false');
      t.tabIndex = on ? 0 : -1;
      $(t.getAttribute('aria-controls')).hidden = !on;
    });
    if (focus) tabs[i].focus();
    if (i === 1) initMap();
  }
  tabs.forEach(function (t, i) {
    t.addEventListener('click', function () { selectTab(i); });
    t.addEventListener('keydown', function (e) {
      if (e.key === 'ArrowRight' || e.key === 'ArrowLeft') { e.preventDefault(); selectTab(i === 0 ? 1 : 0, true); }
    });
  });

  /* ---------- map ---------- */
  function pin(cls) {
    return window.L.divIcon({ className: '', html: '<span class="wg-pin ' + cls + '"></span>', iconSize: [18, 18], iconAnchor: [9, 9] });
  }
  function initMap() {
    if (map || !window.L) {
      if (map) setTimeout(function () { map.invalidateSize(); }, 30);
      else setMsg('The map is still loading. Try again in a moment.', true);
      return;
    }
    var L = window.L;
    var b = L.latLngBounds(cfg.bounds);
    map = L.map('wg-map', { zoomControl: true, scrollWheelZoom: false, maxBounds: b.pad(0.35), minZoom: 11, maxZoom: 18 });
    map.attributionControl.setPrefix('<a href="https://leafletjs.com/" target="_blank" rel="noopener noreferrer">Leaflet</a>');
    L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
      maxZoom: 19,
      attribution: '&copy; <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener noreferrer">OpenStreetMap</a> contributors'
    }).addTo(map);
    map.fitBounds(b);
    if (window.FVDDMapCtrlZoom) FVDDMapCtrlZoom(map, map.getContainer());
    var done = load().plays[cfg.day];
    if (done) { drawResultOnMap(done); return; }
    map.on('click', function (e) {
      if (load().plays[cfg.day] || busy) return;
      guess = e.latlng;
      if (guessMarker) guessMarker.setLatLng(guess);
      else guessMarker = L.marker(guess, { icon: pin('wg-pin--guess'), keyboard: false, title: 'Your guess' }).addTo(map);
      $('wg-lock').disabled = false;
      setMsg('Pin dropped. Lock it in when you are ready, or tap somewhere else.');
    });
    setTimeout(function () { map.invalidateSize(); }, 50);
  }

  function drawResultOnMap(play) {
    if (!map || !play || !play.answer) return;
    var L = window.L;
    var a = [play.answer.lat, play.answer.lng];
    if (!answerMarker) answerMarker = L.marker(a, { icon: pin('wg-pin--answer'), keyboard: false, title: play.answer.name }).addTo(map).bindTooltip(play.answer.name);
    if (play.guess) {
      var g = [play.guess.lat, play.guess.lng];
      if (!guessMarker) guessMarker = L.marker(g, { icon: pin('wg-pin--guess'), keyboard: false, title: 'Your guess' }).addTo(map);
      else guessMarker.setLatLng(g);
      if (!line) line = L.polyline([g, a], { color: '#0B3D5C', weight: 3, dashArray: '6 6' }).addTo(map);
      map.fitBounds(L.latLngBounds([g, a]).pad(0.5), { maxZoom: 16 });
    } else {
      map.setView(a, 15);
    }
  }

  /* ---------- guessing ---------- */
  var opts = Array.prototype.slice.call(document.querySelectorAll('.wg-opt'));
  opts.forEach(function (b) {
    b.addEventListener('click', function () {
      submit({ mode: 'choice', choice: parseInt(b.getAttribute('data-choice'), 10) });
    });
  });
  $('wg-lock').addEventListener('click', function () {
    if (!guess) { setMsg('Tap the map to drop a pin first.', true); return; }
    submit({ mode: 'map', lat: guess.lat, lng: guess.lng });
  });

  function lockUI() {
    opts.forEach(function (b) { b.disabled = true; });
    var lock = $('wg-lock'); lock.disabled = true; lock.hidden = true;
  }

  function submit(body) {
    if (busy || load().plays[cfg.day]) return;
    busy = true;
    setMsg('Checking your guess…');
    body.day = cfg.day;
    fetch(cfg.api, {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
      body: JSON.stringify(body)
    }).then(function (r) {
      return r.json().catch(function () { return { ok: false }; }).then(function (j) { j.status = r.status; return j; });
    }).then(function (j) {
      busy = false;
      if (!j || !j.ok) { setMsg((j && j.error) || 'We could not check that guess. Please try again.', true); return; }
      var s = load();
      s.plays[cfg.day] = {
        n: j.n, mode: j.mode, correct: !!j.correct, miles: j.miles, choice: j.choice, guess: j.guess,
        answer: j.answer, stats: j.stats, at: new Date().toISOString()
      };
      save(s);
      show(s.plays[cfg.day], true);
    }).catch(function () {
      busy = false;
      setMsg('We could not reach the game server. Check your connection and try again.', true);
    });
  }

  function miles(m) { return (m < 10 ? m.toFixed(1) : Math.round(m)) + (m === 1 ? ' mile' : ' miles'); }

  function shareText(play, st) {
    var lines = ['Where in the Fox Valley? #' + play.n];
    if (play.mode === 'map') {
      lines.push('🗺️ Map guess: ' + (play.correct ? '✅' : '❌') + ' ' + miles(play.miles) + ' away');
    } else {
      lines.push('🔘 Multiple choice: ' + (play.correct ? '✅' : '❌'));
    }
    lines.push('🔥 Streak: ' + st.streak + ' · 🏆 Best: ' + st.best);
    lines.push(cfg.share);
    return lines.join('\n');
  }

  function copy(text) {
    if (navigator.clipboard && window.isSecureContext) {
      return navigator.clipboard.writeText(text);
    }
    return new Promise(function (res, rej) {
      var ta = document.createElement('textarea');
      ta.value = text; ta.setAttribute('readonly', ''); ta.style.position = 'fixed'; ta.style.top = '-1000px';
      document.body.appendChild(ta); ta.select(); ta.setSelectionRange(0, text.length);
      var ok = false;
      try { ok = document.execCommand('copy'); } catch (e) { ok = false; }
      document.body.removeChild(ta);
      if (ok) res(); else rej(new Error('copy failed'));
    });
  }

  function show(play, fresh) {
    lockUI();
    var st = renderStats();
    var a = play.answer || {};
    var res = $('wg-result');
    res.hidden = false;
    res.classList.toggle('is-miss', !play.correct);
    var verdict = play.correct ? '✅ You got it!' : '❌ Not this time.';
    if (play.mode === 'map' && typeof play.miles === 'number') verdict += ' Your pin was ' + miles(play.miles) + ' away.';
    $('wg-verdict').textContent = verdict;
    $('wg-answer').textContent = a.name || '';
    $('wg-detail').textContent = (a.city ? a.city : '') + (play.correct ? ' · Streak: ' + st.streak : ' · Your streak starts over tomorrow.');
    var fact = $('wg-fact');
    fact.textContent = a.fact ? a.fact + ' ' : '';
    if (a.fact_source) {
      var src = document.createElement('a');
      src.href = a.fact_source; src.target = '_blank'; src.rel = 'noopener noreferrer'; src.textContent = 'Source';
      fact.appendChild(src);
    }
    var crowd = $('wg-crowd');
    if (play.stats && play.stats.plays > 0 && play.stats.pct !== null) {
      crowd.textContent = play.stats.pct + '% of ' + play.stats.plays + (play.stats.plays === 1 ? ' player' : ' players') + ' got it today.';
    } else { crowd.textContent = ''; }

    // Choice buttons: mark the right one and the wrong pick.
    opts.forEach(function (b, i) {
      b.classList.toggle('is-right', i === a.index);
      b.classList.toggle('is-wrong', play.mode === 'choice' && i === play.choice && i !== a.index);
    });

    // Reveal the full photo with credit. If the large file 404s, fall back to
    // the 640px version and then to the crop already on the page.
    var ph = a.photo;
    if (ph && ph.src1200) {
      var img = $('wg-img');
      var cropSrc = img.getAttribute('src') || img.src || '';
      var src1200 = '/' + ph.src1200.replace(/^\/+/, '');
      var src640 = ph.src640 ? '/' + String(ph.src640).replace(/^\/+/, '') : '';
      img.onerror = function () {
        if (src640 && this.getAttribute('data-fb') !== '640' && this.getAttribute('data-fb') !== 'crop' && this.src.indexOf(src640) === -1) {
          this.setAttribute('data-fb', '640');
          this.removeAttribute('srcset');
          this.src = src640;
          return;
        }
        this.onerror = null;
        this.removeAttribute('srcset');
        if (cropSrc) {
          this.setAttribute('data-fb', 'crop');
          this.src = cropSrc;
        }
      };
      img.src = src1200;
      img.srcset = (src640 ? src640 + ' 640w, ' : '') + src1200 + ' 1200w';
      img.sizes = '(max-width: 900px) 92vw, 560px';
      img.width = ph.w; img.height = ph.h;
      img.alt = (a.name || 'Answer') + ', ' + (a.city || '');
      $('wg-photo').classList.add('is-full');
      var cap = $('wg-cap');
      cap.textContent = 'Full photo: ';
      var by = document.createElement('a');
      by.href = ph.page; by.target = '_blank'; by.rel = 'noopener noreferrer'; by.textContent = ph.author + ' / Wikimedia Commons';
      cap.appendChild(by);
      cap.appendChild(document.createTextNode(' · '));
      if (ph.license_url) {
        var lic = document.createElement('a');
        lic.href = ph.license_url; lic.target = '_blank'; lic.rel = 'noopener noreferrer'; lic.textContent = ph.license;
        cap.appendChild(lic);
      } else { cap.appendChild(document.createTextNode(ph.license || 'Public domain')); }
    }

    if (play.mode === 'map') { selectTab(1); drawResultOnMap(play); }
    setMsg(fresh ? '' : 'You already played today. Come back tomorrow for a new photo.');

    var share = $('wg-share');
    share.onclick = function () {
      copy(shareText(play, renderStats())).then(function () {
        share.textContent = 'Copied!';
        setMsg('Result copied. Paste it anywhere. No spoilers included.');
        setTimeout(function () { share.textContent = 'Copy My Result'; }, 2500);
      }, function () { setMsg('Could not copy automatically. Your result: ' + shareText(play, renderStats()).replace(/\n/g, ' · '), true); });
    };
    if (fresh) res.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
  }

  renderStats();
  var existing = load().plays[cfg.day];
  if (existing && existing.answer) show(existing, false);
})();
